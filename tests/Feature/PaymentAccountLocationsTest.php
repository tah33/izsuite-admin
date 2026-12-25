<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\AccountTransaction;
use App\Models\User\Location;
use App\Models\User\PaymentAccount;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Locations in transactions (Doc 12 section 21): a payment account belongs to
 * one location, to several or to the whole business, with one default of each
 * kind wherever it is used; someone who may use one of its locations uses it,
 * and changes only where they may; and a transfer, and an advance without an
 * order, are made at one location, as each account's history shows.
 */
class PaymentAccountLocationsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $port;

    private Location $sylhet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));

        $this->offerSalesLite();
        $full = Application::create(['app_key' => 'sales', 'name' => 'Sales', 'family_key' => 'sales', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'is_active' => true, 'status' => 'available']);
        $full->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        app(SetUpNewWorkspace::class)->addRoles($this->business, $this->user, 'api');
        $this->setUpSales();
        $this->postJson('/api/v1/apps/sales/activate')->assertOk();

        $this->dhaka  = $this->place('Dhaka', primary: true);
        $this->port   = $this->place('Port Depot');
        $this->sylhet = $this->place('Sylhet');
    }

    private function place(string $name, bool $primary = false, bool $active = true): Location
    {
        return $this->business->locations()->create(['user_id' => $this->user->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'is_primary' => $primary, 'is_active' => $active]);
    }

    /** Signs in someone with every permission, at $places alone - the header that picks the business. */
    private function administratorOf(Location ...$places): array
    {
        $user   = User::factory()->create();
        $member = $this->business->members()->create([
            'user_id'         => $user->id, 'name' => $user->name, 'role_id' => $this->business->roles()->where('template', 'administrator')->value('id'),
            'location_access' => WorkspaceMember::SELECTED_LOCATIONS, 'default_location_id' => $places[0]->id,
        ]);
        $member->locations()->sync(array_map(fn (Location $place) => $place->id, $places));
        Sanctum::actingAs($user);

        return $this->pick($this->business);
    }

    private function at(string $name, Location ...$places): PaymentAccount
    {
        return $this->account(['name' => $name, 'location_ids' => array_map(fn (Location $place) => $place->id, $places)]);
    }

    /** $account's fields as the form sends them, with $fields changed. */
    private function save(PaymentAccount $account, array $fields, array $headers = []): TestResponse
    {
        return $this->putJson("/api/v1/payment-accounts/{$account->id}", ['type' => 'cash', 'name' => $account->name, 'currency' => 'USD', ...$fields], $headers);
    }

    private function names(TestResponse $response): array
    {
        return array_column($response->json('data.locations'), 'name');
    }

    /** Where $account's rows are, the newest first: null for one at no location. */
    private function rowsAt(PaymentAccount $account): array
    {
        return AccountTransaction::where('payment_account_id', $account->id)->orderByDesc('id')->pluck('location_id')->all();
    }

    public function test_an_account_belongs_to_several_locations_to_one_or_to_the_whole_business(): void
    {
        $response = $this->postJson('/api/v1/payment-accounts', ['type' => 'cash', 'name' => 'Two Shops', 'currency' => 'USD', 'location_ids' => [$this->sylhet->id, $this->dhaka->id]])->assertCreated()
            ->assertJsonPath('data.locations', [['id' => $this->dhaka->id, 'name' => 'Dhaka'], ['id' => $this->sylhet->id, 'name' => 'Sylhet']]);
        $account  = PaymentAccount::findOrFail($response->json('data.id'));

        // Left out, they stay; a change of them alone is a change someone else is told of.
        $this->travel(1)->minutes();
        $this->assertSame(['Dhaka', 'Sylhet'], $this->names($same = $this->save($account, [])->assertOk()));
        $this->assertSame($response->json('data.version'), $same->json('data.version'));
        $moved = $this->save($account, ['location_ids' => [$this->port->id]])->assertOk();
        $this->assertSame(['Port Depot'], $this->names($moved));
        $this->assertNotSame($response->json('data.version'), $moved->json('data.version'));

        $entry = ActivityLog::where('description', 'Updated payment account "Two Shops"')->latest('id')->first()->properties;
        // Equal, not the same: MySQL returns a JSON column's keys in an order of its own.
        $this->assertEquals([['setting' => 'locations', 'from' => 'Dhaka, Sylhet', 'to' => 'Port Depot']], $entry['changes']);
        $this->assertSame($this->port->id, $entry['location_id']);

        // One it is at may close; one it is not at has to be open.
        $this->port->update(['is_active' => false]);
        $this->save($account, ['location_ids' => [$this->port->id, $this->dhaka->id]])->assertOk();
        $closed = $this->place('Khulna', active: false);
        $this->save($account, ['location_ids' => [$closed->id]])->assertJsonValidationErrors(['location_ids' => 'Khulna is inactive. Choose an active location.']);
        $this->save($account, ['location_ids' => [$this->dhaka->id, $this->dhaka->id]])->assertJsonValidationErrors('location_ids.0');
        $this->save($account, ['location_ids' => 'all'])->assertJsonValidationErrors('location_ids');

        $this->save($account, ['location_ids' => []])->assertOk()->assertJsonPath('data.locations', []);
        $this->assertArrayNotHasKey('location_id', ActivityLog::where('description', 'Updated payment account "Two Shops"')->latest('id')->first()->properties);
    }

    public function test_an_account_is_the_default_at_each_of_its_locations_in_place_of_any_other_there(): void
    {
        $whole    = $this->at('Bank');
        $both     = $this->at('Dhaka and Port', $this->dhaka, $this->port);
        $dhaka    = $this->at('Dhaka Till', $this->dhaka);
        $sylhet   = $this->at('Sylhet Till', $this->sylhet);
        $default  = fn (PaymentAccount $account) => $this->postJson("/api/v1/payment-accounts/{$account->id}/default", ['for' => 'receiving'])->assertOk();
        $defaults = fn () => $this->business->paymentAccounts()->where('default_receiving', true)->orderBy('name')->pluck('name')->all();

        array_map($default, [$whole, $both, $sylhet]);
        $this->assertSame(['Bank', 'Dhaka and Port', 'Sylhet Till'], $defaults());

        // Dhaka's becomes the till: the account of both shops is no default any more, the others stay.
        $default($dhaka);
        $this->assertSame(['Bank', 'Dhaka Till', 'Sylhet Till'], $defaults());

        // Taken to Sylhet too, where another is the default, it stops being one; taken where none is, it stays.
        $this->save($dhaka, ['location_ids' => [$this->dhaka->id, $this->port->id]])->assertJsonPath('data.default_receiving', true);
        $this->save($dhaka, ['location_ids' => [$this->dhaka->id, $this->sylhet->id]])->assertJsonPath('data.default_receiving', false);
        $this->assertSame(['Bank', 'Sylhet Till'], $defaults());

        // Switched off, it hands over to one that shares a location with it - never to the whole business's.
        $default($both);
        $this->postJson("/api/v1/payment-accounts/{$both->id}/deactivate", ['replacement_receiving_id' => $whole->id])->assertJsonValidationErrors('replacement_receiving_id');
        $this->postJson("/api/v1/payment-accounts/{$both->id}/deactivate", ['replacement_receiving_id' => $dhaka->id])->assertOk();
        // The till is at Sylhet as well by now, so it takes over there too.
        $this->assertSame(['Bank', 'Dhaka Till'], $defaults());
    }

    public function test_someone_who_may_use_one_of_its_locations_uses_it_and_changes_only_theirs(): void
    {
        $both = $this->at('Dhaka and Port', $this->dhaka, $this->port);
        $port = $this->at('Port Till', $this->port);
        $pick = $this->administratorOf($this->dhaka, $this->sylhet);

        $this->assertSame(['Dhaka and Port'], array_column($this->getJson('/api/v1/payment-accounts', $pick)->assertOk()->json('data'), 'name'));
        $this->getJson("/api/v1/payment-accounts/{$both->id}", $pick)->assertOk();
        $this->getJson("/api/v1/payment-accounts/{$port->id}", $pick)->assertForbidden();

        // They take it off their own location and put it at another of theirs; the Port's stays, whatever they send.
        $this->assertSame(['Port Depot', 'Sylhet'], $this->names($this->save($both, ['location_ids' => [$this->sylhet->id]], $pick)->assertOk()));
        $this->save($both, ['location_ids' => []], $pick)->assertJsonValidationErrors(['location_ids' => 'This account is also at a location you do not have access to, so you cannot give it to the whole business.']);
        $khulna = $this->place('Khulna');
        $this->save($both, ['location_ids' => [$this->sylhet->id, $khulna->id]], $pick)->assertJsonValidationErrors(['location_ids' => 'You do not have access to Khulna. Choose one of your locations.']);

        // Nor do they add one at a location that is not theirs.
        $this->postJson('/api/v1/payment-accounts', ['type' => 'cash', 'name' => 'Khulna Till', 'currency' => 'USD', 'location_ids' => [$khulna->id]], $pick)->assertJsonValidationErrors('location_ids');
    }

    public function test_a_transfer_is_made_at_one_location_and_shows_at_each_accounts_own(): void
    {
        $bank     = $this->at('Bank');
        $savings  = $this->at('Savings');
        $dhaka    = $this->at('Dhaka Till', $this->dhaka);
        $port     = $this->at('Port Till', $this->port);
        $transfer = fn (PaymentAccount $from, PaymentAccount $to, array $fields = [], array $headers = []) => $this->postJson('/api/v1/account-transfers', [
            'from_account_id' => $from->id, 'to_account_id' => $to->id, 'transfer_date' => '2026-10-28', 'amount' => '10', 'reference' => 'DEP-1', 'complete' => true, ...$fields,
        ], $headers);

        // Chosen, that is where it is; the whole business's accounts show it there too.
        $transfer($bank, $savings, ['location_id' => $this->sylhet->id])->assertCreated()->assertJsonPath('data.location', ['id' => $this->sylhet->id, 'name' => 'Sylhet']);
        $this->assertSame([[$this->sylhet->id], [$this->sylhet->id]], [$this->rowsAt($bank), $this->rowsAt($savings)]);

        // Not chosen: its accounts' own, else the user's - the Primary, with none of their own.
        $transfer($bank, $port)->assertJsonPath('data.location.name', 'Port Depot');
        $transfer($bank, $savings)->assertJsonPath('data.location.name', 'Dhaka');

        // Between two shops each till shows it at its own, whoever made it.
        $transfer($dhaka, $port)->assertJsonPath('data.location.name', 'Dhaka');
        $this->assertSame([$this->dhaka->id, $this->port->id], [$this->rowsAt($dhaka)[0], $this->rowsAt($port)[0]]);

        // An account of two other shops shows it at neither: it was made at a third.
        $two = $this->at('Port and Sylhet', $this->port, $this->sylhet);
        $transfer($dhaka, $two)->assertJsonPath('data.location.name', 'Dhaka');
        $this->assertSame([null], $this->rowsAt($two));

        // Changed as a draft, it moves with its rows; left out, it stays.
        $draft = $transfer($bank, $savings, ['location_id' => $this->port->id, 'complete' => false])->json('data.id');
        $save  = fn (array $fields) => $this->putJson("/api/v1/account-transfers/{$draft}", ['from_account_id' => $bank->id, 'to_account_id' => $savings->id, 'transfer_date' => '2026-10-28', 'amount' => '20', 'reference' => 'DEP-1', ...$fields]);
        $save([])->assertOk()->assertJsonPath('data.location.name', 'Port Depot');
        $save(['location_id' => $this->sylhet->id])->assertOk()->assertJsonPath('data.location.name', 'Sylhet');
        $this->assertSame($this->sylhet->id, $this->rowsAt($bank)[0]);

        $transfer($bank, $savings, ['location_id' => $this->place('Khulna', active: false)->id])->assertJsonValidationErrors(['location_id' => 'Khulna is inactive. Choose an active location.']);
        $transfer($bank, $savings, ['location_id' => 99999])->assertJsonValidationErrors(['location_id' => 'Choose one of your locations.']);

        // At their own locations alone, and starting at their own default.
        $pick = $this->administratorOf($this->port);
        $transfer($bank, $savings, [], $pick)->assertCreated()->assertJsonPath('data.location.name', 'Port Depot');
        $transfer($bank, $savings, ['location_id' => $this->sylhet->id], $pick)->assertJsonValidationErrors(['location_id' => 'You do not have access to Sylhet. Choose one of your locations.']);
        $this->getJson("/api/v1/account-transfers/{$draft}", $pick)->assertForbidden();
    }

    public function test_an_advance_without_an_order_is_taken_at_one_location(): void
    {
        $bank    = $this->at('Bank');
        $port    = $this->at('Port Till', $this->port);
        $advance = fn (PaymentAccount $account, array $fields = [], array $headers = []) => $this->postJson('/api/v1/sales/advances', [
            'contact_id' => $this->customer->id, 'payment_date' => '2026-10-28', 'payment_account_id' => $account->id, 'currency' => 'USD', 'amount' => '100.00', 'method' => 'cash', ...$fields,
        ], $headers);

        $advance($bank, ['location_id' => $this->sylhet->id])->assertCreated()->assertJsonPath('data.location', 'Sylhet');
        $this->assertSame([$this->sylhet->id], $this->rowsAt($bank));
        $advance($port)->assertCreated()->assertJsonPath('data.location', 'Port Depot');
        $advance($bank)->assertCreated()->assertJsonPath('data.location', 'Dhaka');

        // From an order, at the order's, whatever is sent.
        $order = $this->draft('orders', ['location_id' => $this->port->id]);
        $this->postJson("/api/v1/sales/orders/{$order}/confirm")->assertOk();
        $advance($bank, ['sales_order_id' => $order, 'location_id' => $this->sylhet->id])->assertCreated()->assertJsonPath('data.location', 'Port Depot');

        $pick = $this->administratorOf($this->port);
        $advance($bank, [], $pick)->assertCreated()->assertJsonPath('data.location', 'Port Depot');
        $advance($bank, ['location_id' => $this->dhaka->id], $pick)->assertJsonValidationErrors(['location_id' => 'You do not have access to Dhaka. Choose one of your locations.']);
        // Of the five, the three at the Port are theirs to see.
        $this->getJson('/api/v1/sales/advances', $pick)->assertOk()->assertJsonCount(3, 'data');
    }
}
