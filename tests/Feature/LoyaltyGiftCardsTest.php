<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H1a: Loyalty's gift cards (21.27) - issued with a code given
 * this once, kept encrypted and found by its hash; listed by where they
 * stand today; made active, disabled, adjusted - each move of the balance
 * in its history - and deleted only if never active; their whole codes
 * shown to those who manage them alone; refused what does not fit.
 */
class LoyaltyGiftCardsTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const CARDS = '/api/v1/loyalty/gift-cards';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();
        // Its symbol, as a business's money is written in the log and in refusals.
        Currency::create(['name' => 'US Dollar', 'code' => 'USD', 'symbol' => '$', 'exchange_rate' => 1, 'is_active' => true]);

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_card_is_issued_with_its_code_given_this_once_then_listed_and_shown_without_it(): void
    {
        $asha = $this->customer('Asha Rahman');

        $issued = $this->issue(['value' => '50', 'expires_on' => '2027-11-19', 'contact_id' => $asha, 'notes' => '  For the raffle '])
            ->assertCreated()->assertJsonPath('message', 'Gift card issued.')
            ->assertJsonPath('data.number', 'GC-00001')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.initial_value', '50.00')
            ->assertJsonPath('data.balance', '50.00')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.saved_status', 'active')
            ->assertJsonPath('data.activated', true)
            ->assertJsonPath('data.issued_on', '2026-11-20')
            ->assertJsonPath('data.expires_on', '2027-11-19')
            ->assertJsonPath('data.customer', ['id' => $asha, 'name' => 'Asha Rahman'])
            ->assertJsonPath('data.notes', 'For the raffle')
            ->assertJsonPath('data.created_by', 'Nadia Karim');
        $code = $issued->json('data.code');
        $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{4}(-[2-9A-HJ-NP-Z]{4}){3}$/', $code);
        $issued->assertJsonPath('data.last4', substr($code, -4));
        $id = $issued->json('data.id');

        // Kept encrypted and found by its hash: never in a column as it is, nor written out with the card.
        $row = DB::table('loyalty_gift_cards')->find($id);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $row->code);
        $this->assertSame(hash('sha256', str_replace('-', '', $code)), $row->code_hash);
        $this->assertArrayNotHasKey('code', LoyaltyGiftCard::query()->find($id)->toArray());

        $this->getJson(self::CARDS."/{$id}")->assertOk()->assertJsonPath('data.number', 'GC-00001')->assertJsonPath('data.balance', '50.00')->assertJsonMissingPath('data.code');
        $list = $this->getJson(self::CARDS)->assertOk()->assertJsonPath('pagination.total', 1);
        $this->assertSame(['id', 'number', 'last4', 'currency', 'initial_value', 'balance', 'status', 'issued_on', 'expires_on', 'customer'], array_keys($list->json('data.0')));

        $this->getJson(self::CARDS."/{$id}/entries")->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.type', 'issued')->assertJsonPath('data.0.amount', '50.00')->assertJsonPath('data.0.balance_after', '50.00')
            ->assertJsonPath('data.0.occurred_on', '2026-11-20')->assertJsonPath('data.0.by', 'Nadia Karim');

        // Found by number, customer or last four - not by its whole code, which goes by POST to be checked.
        foreach (['00001', 'asha', strtolower(substr($code, -4))] as $search) {
            $this->getJson(self::CARDS.'?search='.urlencode($search))->assertOk()->assertJsonPath('pagination.total', 1);
        }
        $this->getJson(self::CARDS.'?search='.urlencode($code))->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson(self::CARDS.'?search=GC-00002')->assertOk()->assertJsonPath('pagination.total', 0);

        $this->assertSame(['Issued gift card GC-00001 for $50.00 to Asha Rahman'], $this->logged());
    }

    public function test_where_a_card_stands_today_and_the_list_found_by_it(): void
    {
        $active   = $this->issue()->json('data.id');
        $lastDay  = $this->issue(['expires_on' => '2026-11-20'])->assertJsonPath('data.status', 'active')->json('data.id');
        $inactive = $this->issue(['status' => 'inactive'])->json('data.id');
        $used     = $this->issue(['value' => 10])->json('data.id');
        $this->postJson(self::CARDS."/{$used}/adjust", ['amount' => -10, 'reason' => 'Spent at the fair'])->assertOk()
            ->assertJsonPath('data.status', 'used')->assertJsonPath('data.balance', '0.00');
        $expired = $this->issue(['expires_on' => '2026-11-25'])->json('data.id');
        DB::table('loyalty_gift_cards')->where('id', $expired)->update(['expires_on' => '2026-11-19']);
        $disabled = $this->issue()->json('data.id');
        $this->postJson(self::CARDS."/{$disabled}/disable")->assertOk()->assertJsonPath('data.status', 'disabled');

        $found = fn (string $state) => $this->getJson(self::CARDS."?status={$state}")->assertOk()->json('data.*.id');

        // Its last day today, it is active still.
        $this->assertSame([$lastDay, $active], $found('active'));
        $this->assertSame([$inactive], $found('inactive'));
        $this->assertSame([$used], $found('used'));
        $this->assertSame([$expired], $found('expired'));
        $this->assertSame([$disabled], $found('disabled'));
        $this->getJson(self::CARDS)->assertOk()->assertJsonPath('pagination.total', 6)->assertJsonPath('data.1.status', 'expired');
        $this->getJson(self::CARDS."/{$expired}")->assertOk()->assertJsonPath('data.status', 'expired')->assertJsonPath('data.saved_status', 'active');
    }

    public function test_a_card_is_made_active_disabled_and_adjusted_and_deleted_only_if_never_active(): void
    {
        $spare = $this->issue(['status' => 'inactive'])->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.activated', false)->json('data.id');
        $this->deleteJson(self::CARDS."/{$spare}")->assertOk()->assertJsonPath('message', 'Gift card deleted.');
        $this->assertDatabaseMissing('loyalty_gift_cards', ['id' => $spare]);
        $this->assertDatabaseCount('loyalty_gift_card_entries', 0);

        $card = $this->issue(['status' => 'inactive', 'value' => 50])->json('data.id');
        $this->postJson(self::CARDS."/{$card}/activate")->assertOk()->assertJsonPath('message', 'Gift card made active.')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.activated', true);
        $this->postJson(self::CARDS."/{$card}/activate")->assertUnprocessable()->assertJsonPath('errors.status.0', 'It is active already.');
        $this->deleteJson(self::CARDS."/{$card}")->assertUnprocessable()->assertJsonPath('errors.status.0', 'It has been active: it is kept, with its history. Disable it instead.');
        $this->postJson(self::CARDS."/{$card}/disable")->assertOk()->assertJsonPath('message', 'Gift card disabled.')->assertJsonPath('data.status', 'disabled');
        $this->postJson(self::CARDS."/{$card}/disable")->assertUnprocessable()->assertJsonPath('errors.status.0', 'It is disabled already.');
        $this->deleteJson(self::CARDS."/{$card}")->assertUnprocessable();
        $this->postJson(self::CARDS."/{$card}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        $this->postJson(self::CARDS."/{$card}/adjust", ['amount' => '5.50', 'reason' => ' Goodwill '])->assertOk()
            ->assertJsonPath('message', 'Gift card balance adjusted.')->assertJsonPath('data.balance', '55.50')->assertJsonPath('data.initial_value', '50.00');
        $this->postJson(self::CARDS."/{$card}/adjust", ['amount' => -60, 'reason' => 'Too much'])->assertUnprocessable()->assertJsonPath('errors.amount.0', 'It has $55.50 left: take off no more.');
        $this->postJson(self::CARDS."/{$card}/adjust", ['amount' => 0, 'reason' => 'Nothing'])->assertUnprocessable()->assertJsonPath('errors.amount.0', 'Give an amount to add - or, with a minus, to take off.');
        $this->postJson(self::CARDS."/{$card}/adjust", ['amount' => 9999999, 'reason' => 'Lots'])->assertUnprocessable()->assertJsonPath('errors.amount.0', 'A gift card holds at most $10,000,000.00.');
        $this->postJson(self::CARDS."/{$card}/adjust", ['amount' => -5.5])->assertUnprocessable()->assertJsonPath('errors.reason.0', 'Say why.');
        $this->postJson(self::CARDS."/{$card}/adjust", ['amount' => '-15.50', 'reason' => 'Cash given back, as the law asks'])->assertOk()->assertJsonPath('data.balance', '40.00');

        $this->getJson(self::CARDS."/{$card}/entries")->assertOk()->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('data.0.type', 'adjusted')->assertJsonPath('data.0.amount', '-15.50')->assertJsonPath('data.0.balance_after', '40.00')
            ->assertJsonPath('data.0.reason', 'Cash given back, as the law asks')
            ->assertJsonPath('data.1.amount', '5.50')->assertJsonPath('data.1.reason', 'Goodwill')
            ->assertJsonPath('data.2.type', 'issued');

        // A card whose last day has passed is made active only once that day is moved.
        $late = $this->issue(['status' => 'inactive'])->json('data.id');
        DB::table('loyalty_gift_cards')->where('id', $late)->update(['expires_on' => '2026-11-19']);
        $this->postJson(self::CARDS."/{$late}/activate")->assertUnprocessable()->assertJsonPath('errors.status.0', 'Its last day has passed: move it first.');
        $this->putJson(self::CARDS."/{$late}", ['expires_on' => '2026-12-31', 'contact_id' => null, 'notes' => null])->assertOk()
            ->assertJsonPath('message', 'Gift card saved.')->assertJsonPath('data.expires_on', '2026-12-31');
        $this->postJson(self::CARDS."/{$late}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame([
            'Issued gift card GC-00001 for $25.00, inactive', 'Deleted gift card GC-00001',
            'Issued gift card GC-00002 for $50.00, inactive', 'Made gift card GC-00002 active', 'Disabled gift card GC-00002', 'Made gift card GC-00002 active',
            'Adjusted gift card GC-00002 by +$5.50, to $55.50: Goodwill', 'Adjusted gift card GC-00002 by −$15.50, to $40.00: Cash given back, as the law asks',
            'Issued gift card GC-00003 for $25.00, inactive', 'Changed gift card GC-00003', 'Made gift card GC-00003 active',
        ], $this->logged());
    }

    public function test_a_whole_code_is_shown_to_those_who_manage_gift_cards_and_a_code_checks_its_balance(): void
    {
        $issued = $this->issue(['value' => 30]);
        [$id, $code] = [$issued->json('data.id'), $issued->json('data.code')];

        $this->postJson(self::CARDS."/{$id}/code")->assertOk()->assertJsonPath('data.code', $code);
        $this->postJson(self::CARDS.'/check', ['code' => ' '.strtolower(str_replace('-', ' ', $code)).' '])->assertOk()
            ->assertJsonPath('data.number', 'GC-00001')->assertJsonPath('data.balance', '30.00')->assertJsonPath('data.status', 'active')->assertJsonMissingPath('data.code');
        $this->postJson(self::CARDS.'/check', ['code' => 'ABCD-EFGH-JKLM-NPQR'])->assertUnprocessable()->assertJsonPath('errors.code.0', 'No gift card has this code.');
        $this->postJson(self::CARDS.'/check', ['code' => substr($code, -4)])->assertUnprocessable()->assertJsonPath('errors.code.0', 'No gift card has this code.');
        $this->postJson(self::CARDS.'/check', [])->assertUnprocessable()->assertJsonPath('errors.code.0', "Enter the gift card's code.");

        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->getJson(self::CARDS)->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::CARDS."/{$id}")->assertOk()->assertJsonMissingPath('data.code');
        $this->getJson(self::CARDS."/{$id}/entries")->assertOk();
        $this->postJson(self::CARDS.'/check', ['code' => $code])->assertOk();
        $this->postJson(self::CARDS."/{$id}/code")->assertForbidden();
        $this->issue()->assertForbidden();
        $this->putJson(self::CARDS."/{$id}", ['expires_on' => null, 'contact_id' => null, 'notes' => null])->assertForbidden();
        $this->postJson(self::CARDS."/{$id}/disable")->assertForbidden();
        $this->postJson(self::CARDS."/{$id}/activate")->assertForbidden();
        $this->postJson(self::CARDS."/{$id}/adjust", ['amount' => 1, 'reason' => 'Mine'])->assertForbidden();
        $this->deleteJson(self::CARDS."/{$id}")->assertForbidden();

        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.gift_cards.manage']));
        $this->postJson(self::CARDS."/{$id}/code")->assertOk()->assertJsonPath('data.code', $code);
        $this->issue()->assertCreated();

        Sanctum::actingAs($this->member(['sales.invoices.view']));
        $this->getJson(self::CARDS)->assertForbidden();

        $this->assertSame([
            'Issued gift card GC-00001 for $30.00', "Showed gift card GC-00001's code", "Checked gift card GC-00001's balance",
            "Checked gift card GC-00001's balance", "Showed gift card GC-00001's code", 'Issued gift card GC-00002 for $25.00',
        ], $this->logged());
    }

    public function test_what_a_card_is_refused(): void
    {
        $this->issue(['value' => null])->assertUnprocessable()->assertJsonPath('errors.value.0', 'Say what it is worth.');
        $this->issue(['value' => 0])->assertUnprocessable()->assertJsonPath('errors.value.0', 'It is worth more than nothing.');
        $this->issue(['value' => '10.505'])->assertUnprocessable()->assertJsonPath('errors.value.0', 'Its value has at most two decimal places.');
        $this->issue(['value' => 10000001])->assertUnprocessable()->assertJsonValidationErrors(['value']);
        $this->issue(['status' => 'disabled'])->assertUnprocessable()->assertJsonPath('errors.status.0', 'Issue it active, or inactive to make active later.');
        $this->issue(['expires_on' => '2026-11-19'])->assertUnprocessable()->assertJsonPath('errors.expires_on.0', 'Its last day cannot be one that has passed.');

        $supplier = $this->customer('Delta Supplies', ['role' => 'supplier']);
        $gone     = $this->customer('Old Friend', ['is_active' => false]);
        $theirs   = User::factory()->create()->workspaces()->create(['name' => 'Other Business'])->contacts()->create(['name' => 'Their Customer', 'contact_type' => 'individual'])->id;
        $this->issue(['contact_id' => $supplier])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Delta Supplies is a supplier: choose a customer.');
        $this->issue(['contact_id' => $gone])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Old Friend is deactivated: choose an active customer.');
        $this->issue(['contact_id' => $theirs])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', "Choose one of the business's customers.");
        $this->assertDatabaseCount('loyalty_gift_cards', 0);

        // Its own last day and customer are kept as they are, though the day has passed and they were deactivated since.
        $friend = $this->customer('Rina Das');
        $card   = $this->issue(['contact_id' => $friend, 'expires_on' => '2026-11-30'])->json('data.id');
        DB::table('loyalty_gift_cards')->where('id', $card)->update(['expires_on' => '2026-11-19']);
        Contact::query()->whereKey($friend)->update(['is_active' => false]);
        $this->putJson(self::CARDS."/{$card}", ['expires_on' => '2026-11-19', 'contact_id' => $friend, 'notes' => ' Kept '])->assertOk()
            ->assertJsonPath('data.status', 'expired')->assertJsonPath('data.notes', 'Kept')->assertJsonPath('data.customer.name', 'Rina Das');
        $this->putJson(self::CARDS."/{$card}", ['expires_on' => '2026-11-18', 'contact_id' => $friend, 'notes' => null])->assertUnprocessable()
            ->assertJsonPath('errors.expires_on.0', 'Its last day cannot be one that has passed.');
        $this->putJson(self::CARDS."/{$card}", ['notes' => 'Only this'])->assertUnprocessable()->assertJsonValidationErrors(['expires_on', 'contact_id']);

        // Another business's card is not this one's.
        $other = LoyaltyGiftCard::query()->forceCreate([
            'workspace_id' => User::factory()->create()->workspaces()->create(['name' => 'Third Business'])->id, 'number' => 'GC-00001', 'code' => 'ABCDEFGHJKLMNPQR',
            'code_hash' => LoyaltyGiftCard::hashOf('ABCDEFGHJKLMNPQR'), 'last4' => 'NPQR', 'currency' => 'USD', 'initial_value' => 10, 'balance' => 10, 'status' => 'active', 'issued_on' => '2026-11-20',
        ])->id;
        $this->getJson(self::CARDS."/{$other}")->assertNotFound();
        $this->postJson(self::CARDS.'/check', ['code' => 'ABCD-EFGH-JKLM-NPQR'])->assertUnprocessable()->assertJsonPath('errors.code.0', 'No gift card has this code.');
    }

    /** A card worth $25.00, active - with $more. */
    private function issue(array $more = []): TestResponse
    {
        return $this->postJson(self::CARDS, ['value' => 25, 'status' => 'active', ...$more]);
    }

    private function customer(string $name, array $more = []): int
    {
        return $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual', ...$more])->id;
    }

    /** What the Activity Log says of gift cards, in order. */
    private function logged(): array
    {
        return ActivityLog::query()->where('model_type', LoyaltyGiftCard::class)->orderBy('id')->pluck('description')->all();
    }

    /** A member of the business with a role of $permissions, at every location. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }
}
