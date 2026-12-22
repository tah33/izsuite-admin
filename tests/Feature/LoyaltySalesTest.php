<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Loyalty\LoyaltySales;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase F2c: loyalty points earned from sales (21.22, 21.23). An
 * issued invoice gives its customer's memberships their points, pending -
 * worked out once, by each programme's rate, rules and exclusions - made
 * available once it is paid in full and its days to return have passed.
 * Credit notes take back their share, a voided one gives it back, and
 * voiding the invoice takes back all, never what was already used. Only
 * an active member, joined by the invoice's day, earns - in a programme
 * issuing points then, for the invoice's channel - and nothing moves while
 * Loyalty is off.
 *
 * The base invoice: 2 chairs at 150.00 less 10%, 270.00 + VAT 40.50, and
 * delivery 25.00 - worth 295.00 before tax, 29 Stars at one per 10 spent.
 */
class LoyaltySalesTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private const MEMBERS = '/api/v1/loyalty/members';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);

        $this->setUpSales();
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    /** An active programme of Stars, a point for every 10 spent, from 1 Nov 2026 - with $more. */
    private function programme(array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    /** Uddin Traders - the invoices' customer - a member of $programme. */
    private function join(int $programme): int
    {
        return $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
    }

    /** The base invoice, dated today - 20 Nov 2026 - and issued. */
    private function sale(array $fields = []): int
    {
        return $this->issuedInvoice(['document_date' => '2026-11-20', ...$fields]);
    }

    /** $member's points: [available, pending]. */
    private function points(int $member): array
    {
        $data = $this->getJson(self::MEMBERS."/{$member}")->assertOk()->json('data');

        return [$data['available_points'], $data['pending_points']];
    }

    /** $member's entries, oldest first: [type, points, pending, reason, the sale's number]. */
    private function entries(int $member): array
    {
        return array_reverse(array_map(fn (array $entry) => [$entry['type'], $entry['points'], $entry['pending'], $entry['reason'], $entry['sale']['number'] ?? null],
            $this->getJson(self::MEMBERS."/{$member}/entries")->assertOk()->json('data')));
    }

    private function settle(int $sales): void
    {
        $this->artisan('loyalty:settle-sale-points')->expectsOutput("Settled the loyalty points of {$sales} ".($sales === 1 ? 'sale' : 'sales').'.')->assertSuccessful();
    }

    public function test_an_issued_invoice_gives_points_pending_made_available_once_paid_in_full_and_its_days_to_return_passed(): void
    {
        $member  = $this->join($this->programme(['return_days' => 7, 'expiry_months' => 12]));
        $invoice = $this->sale();

        $this->assertSame([['pending', 0, 29, null, 'INV-00001']], $this->entries($member));
        $this->assertSame([0, 29], $this->points($member));

        // Paid in part, then in full: waiting still, its seven days to return not passed.
        $cash = $this->account();
        $this->pay($invoice, $cash, '100.00', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame([0, 29], $this->points($member));
        $this->pay($invoice, $cash, '235.50', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame([0, 29], $this->points($member));
        $this->settle(0);

        // The sixth day, then the seventh - in Dhaka's today: available, expiring twelve months on; once.
        $this->travelTo(Carbon::parse('2026-11-26 06:00:00', 'UTC'));
        $this->settle(0);
        $this->travelTo(Carbon::parse('2026-11-26 18:00:00', 'UTC'));
        $this->settle(1);
        $this->settle(0);

        $this->assertSame([29, 0], $this->points($member));
        $this->assertSame([['pending', 0, 29, null, 'INV-00001'], ['activated', 29, -29, null, 'INV-00001']], $this->entries($member));
        $this->assertSame('2027-11-27', LoyaltyPointEntry::query()->where('type', 'activated')->sole()->expires_on->toDateString());

        // With no days to return, paid at once - a sale for nothing more paid in full as issued - available at once.
        $this->putJson(self::PROGRAMMES."/{$this->programmeOf($member)}", ['starts_on' => '2026-11-01', 'return_days' => null])->assertOk();
        $paid = $this->sale();
        $this->pay($paid, $cash, '335.50', ['payment_date' => '2026-11-26'])->assertCreated();
        $this->assertSame([58, 0], $this->points($member));
    }

    public function test_what_a_sale_earns_follows_each_programmes_rate_rules_and_exclusions_worked_out_once(): void
    {
        $furniture = $this->postJson('/api/v1/item-categories', ['name' => 'Furniture'])->assertCreated()->json('data.id');
        $ergo      = $this->postJson('/api/v1/item-brands', ['name' => 'Ergo'])->assertCreated()->json('data.id');
        $this->chair->forceFill(['category_id' => $furniture, 'brand_id' => $ergo])->save();

        // Before tax and discounts: 295.00, 29 Stars.
        $plain = $this->join($this->programme(['name' => 'Plain Club']));
        // With tax, before discounts - 300.00 + VAT 45.00 + 25.00 = 370.00, 37 - and for each chair 5, 2 and 1, two items 20, the first purchase 50.
        $gross = $this->join($this->programme(['name' => 'Gross Club', 'exclude_tax' => false, 'exclude_discounts' => false, 'rules' => [
            ['kind' => 'item', 'item_id' => $this->chair->id, 'points' => 5], ['kind' => 'category', 'item_category_id' => $furniture, 'points' => 2],
            ['kind' => 'brand', 'item_brand_id' => $ergo, 'points' => 1], ['kind' => 'quantity', 'min_quantity' => 2, 'points' => 20], ['kind' => 'first_purchase', 'points' => 50],
        ]]));
        // Furniture left out - its chairs earn nothing, by its item rule neither: the delivery alone, 2.
        $desks = $this->join($this->programme(['name' => 'Desk Club', 'rules' => [['kind' => 'item', 'item_id' => $this->chair->id, 'points' => 5]], 'exclusions' => [['item_category_id' => $furniture]]]));

        $first = $this->sale();
        $this->assertSame([[0, 29], [0, 123], [0, 2]], [$this->points($plain), $this->points($gross), $this->points($desks)]);

        // The next: no first purchase.
        $this->sale();
        $this->assertSame([[0, 58], [0, 196], [0, 4]], [$this->points($plain), $this->points($gross), $this->points($desks)]);

        // An online order's invoice rewritten with its order - its delivery gone: what waits changed by the difference, the first purchase kept.
        $invoice = SalesDocument::query()->findOrFail($first);
        SalesDocumentLine::query()->where('sales_document_id', $first)->whereNull('item_id')->delete();
        app(LoyaltySales::class)->rewritten($invoice);

        $this->assertSame([[0, 56], [0, 193], [0, 2]], [$this->points($plain), $this->points($gross), $this->points($desks)]);
        $this->assertSame(['pending', 0, -3, 'Its order was changed', 'INV-00001'], array_slice($this->entries($gross), -1)[0]);

        // The programme changed after: the sales' points stay as they were worked out.
        $this->putJson(self::PROGRAMMES."/{$this->programmeOf($plain)}", ['starts_on' => '2026-11-01', 'earn_points' => 5, 'earn_per' => 10])->assertOk();
        $this->pay($first, $this->account(), '100.00', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame([0, 56], $this->points($plain));
    }

    public function test_credit_notes_take_back_their_share_a_voided_one_gives_it_back_and_voiding_takes_back_all_never_what_was_used(): void
    {
        $member  = $this->join($this->programme(['expiry_months' => 12]));
        $invoice = $this->sale();
        $chairs  = $this->lineOf($invoice, 0);

        // One chair back, 135.00 of 295.00: 13 of its 29 taken back, from what waits.
        $note = $this->issuedNote($invoice, [[$chairs, '1', '150.00']]);
        $this->assertSame([0, 16], $this->points($member));
        $this->assertSame(['reversed', 0, -13, 'Its sale was credited', 'INV-00001'], $this->entries($member)[1]);

        // The credit note voided: given back.
        $this->postJson("/api/v1/sales/credit-notes/{$note}/void")->assertOk();
        $this->assertSame([0, 29], $this->points($member));
        $this->assertSame(['reversed', 0, 13, 'A credit note of its sale was voided', 'INV-00001'], $this->entries($member)[2]);

        // Paid in full, with no days to return: available. Then 20 used.
        $this->pay($invoice, $this->account(), '335.50', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame([29, 0], $this->points($member));
        $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => -20, 'reason' => 'Spent in store'])->assertOk();

        // Credited in full: the 9 still there taken back, the 20 used kept.
        $this->issuedNote($invoice, [[$chairs, '2', '150.00'], [$this->lineOf($invoice, 1), '1', '25.00']]);
        $this->assertSame([0, 0], $this->points($member));
        $this->assertSame(['reversed', -9, 0, 'Its sale was credited; 20 already used or expired, so kept', 'INV-00001'], array_slice($this->entries($member), -1)[0]);

        // Voided before it is paid: all it gave taken back.
        $void = $this->sale();
        $this->assertSame([0, 29], $this->points($member));
        $this->postJson("/api/v1/sales/invoices/{$void}/void", ['reason' => 'Ordered twice'])->assertOk();
        $this->assertSame([0, 0], $this->points($member));
        $this->assertSame(['reversed', 0, -29, 'Its sale was voided', 'INV-00002'], array_slice($this->entries($member), -1)[0]);
    }

    public function test_only_an_active_member_joined_by_its_day_earns_in_a_programme_issuing_points_and_nothing_moves_while_loyalty_is_off(): void
    {
        $club   = $this->programme();
        $member = $this->join($club);

        // A customer not a member; dated before the member joined.
        $stranger = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Rahim Uddin']);
        $this->sale(['contact_id' => $stranger->id]);
        $this->sale(['document_date' => '2026-11-19']);
        $this->assertSame(0, LoyaltyPointEntry::query()->count());

        // Suspended; the programme paused.
        $this->postJson(self::MEMBERS."/{$member}/suspend", ['reason' => 'Card misused'])->assertOk();
        $this->sale();
        $this->postJson(self::MEMBERS."/{$member}/reactivate")->assertOk();
        $this->postJson(self::PROGRAMMES."/{$club}/pause")->assertOk();
        $this->sale();
        $this->postJson(self::PROGRAMMES."/{$club}/resume")->assertOk();
        $this->assertSame(0, LoyaltyPointEntry::query()->count());

        // Loyalty off: a sale earns nothing, and one paid in full waits; on again, the sweep makes it available.
        $waiting = $this->sale();
        $this->assertSame([0, 29], $this->points($member));
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->sale();
        $this->pay($waiting, $this->account(), '335.50', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->settle(0);
        $this->assertSame(1, LoyaltyPointEntry::query()->count());

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->settle(1);
        $this->assertSame([29, 0], $this->points($member));

        // Off again (Doc 21 Phase J5b): a chair of it credited takes its share back all the same, that credit voided gives it back to wait, and the invoice voided takes them all.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $note = $this->issuedNote($waiting, [[$this->lineOf($waiting, 0), '1', '150.00']]);
        $this->assertSame([16, 0], $this->points($member));
        $this->postJson("/api/v1/sales/credit-notes/{$note}/void", ['reason' => 'Raised in error'])->assertOk();
        $this->assertSame([16, 13], $this->points($member));
        $this->settle(0);
        $this->issuedNote($waiting, [[$this->lineOf($waiting, 0), '2', '150.00'], [$this->lineOf($waiting, 1), '1', '25.00']]);
        $this->assertSame([0, 0], $this->points($member));

        // On again, nothing is left to do: none given twice, none taken twice.
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->settle(0);
        $this->assertSame([0, 0], $this->points($member));
    }

    public function test_a_point_of_sale_sale_paid_at_the_till_earns_in_a_programme_for_the_point_of_sale_at_once(): void
    {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        Application::create(['app_key' => 'pos', 'name' => 'Point of Sale', 'family_key' => 'pos', 'edition' => 'full', 'category_id' => Application::where('app_key', 'loyalty')->value('category_id'), 'sort_order' => 30, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Shop Till', 'currency' => 'USD']);
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();

        $cash  = (int) $this->getJson('/api/v1/pos/registers/options')->assertOk()->json('data.payment_methods.0.id');
        $walk  = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Walk-in Customer']);
        $this->business->posSetting()->firstOrFail()->update(['walk_in_contact_id' => $walk->id]);
        $register = $this->postJson('/api/v1/pos/registers', ['name' => 'Front Counter', 'code' => 'R1', 'location_id' => $dhaka->id, 'currency' => 'USD', 'payment_method_ids' => [$cash], 'cashier_ids' => [$this->user->id]])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => $register, 'opening_float' => '50'])->assertCreated();
        $mug = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);

        // A point for each 1 spent, at the Point of Sale only.
        $member = $this->join($this->programme(['channels' => ['pos'], 'earn_per' => 1]));

        $this->postJson('/api/v1/pos/orders', ['contact_id' => $this->customer->id, 'lines' => [['item_id' => $mug->id, 'quantity' => '3']], 'total' => '24.00', 'payments' => [['method_id' => $cash, 'amount' => '24.00']]])->assertCreated();
        $this->assertSame([24, 0], $this->points($member));
        $this->assertSame([['pending', 0, 24, null, 'R1-00001'], ['activated', 24, -24, null, 'R1-00001']], $this->entries($member));

        // A Sales invoice at the shop: not its channel.
        $this->sale(['location_id' => $dhaka->id, 'lines' => [['name' => 'Delivery', 'quantity' => '1', 'unit_price' => '25.00']]]);
        $this->assertSame([24, 0], $this->points($member));
    }

    /** Doc 21 Phase F2d: what its page reads. */
    public function test_a_sales_points_are_read_by_membership_with_what_waits_the_day_it_is_due_and_what_was_taken_back(): void
    {
        $member  = $this->join($this->programme(['return_days' => 7]));
        $invoice = $this->sale();
        $show    = fn () => $this->getJson("/api/v1/loyalty/sales/{$invoice}")->assertOk()->json('data');
        $row     = fn (int $earned, int $pending, int $back, ?string $due) => [[
            'membership_id' => $member, 'number' => 'LM-00001', 'programme' => 'Rewards Club', 'points_name' => 'Stars',
            'earned'        => $earned, 'pending' => $pending, 'taken_back' => $back, 'due_on' => $due,
        ]];

        // Waiting for the payment in full.
        $this->assertSame($row(29, 29, 0, null), $show());

        // A chair credited and the rest paid: due on the seventh day.
        $this->issuedNote($invoice, [[$this->lineOf($invoice, 0), '1', '150.00']]);
        $this->pay($invoice, $this->account(), '180.25', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame($row(16, 16, 13, '2026-11-27'), $show());

        // Made available.
        $this->travelTo(Carbon::parse('2026-11-26 18:00:00', 'UTC'));
        $this->settle(1);
        $this->assertSame($row(16, 0, 13, null), $show());

        // A sale that earned none; a quotation, and an invoice not there.
        $stranger = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Rahim Uddin']);
        $this->getJson('/api/v1/loyalty/sales/'.$this->sale(['contact_id' => $stranger->id]))->assertOk()->assertExactJson(['data' => []]);
        $this->getJson('/api/v1/loyalty/sales/'.$this->draft('quotations'))->assertNotFound();
        $this->getJson('/api/v1/loyalty/sales/999999')->assertNotFound();
    }

    /** Doc 21 Phase F2d: a sale's points seen where their programme is, as the members' list. */
    public function test_a_sales_points_are_seen_by_those_at_their_programmes_locations(): void
    {
        $dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka Shop', 'code' => 'DHK']);
        $chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong Shop', 'code' => 'CTG']);
        $this->join($this->programme(['name' => 'Dhaka Club', 'all_locations' => false, 'location_ids' => [$dhaka->id]]));
        $this->join($this->programme(['name' => 'Everywhere Club']));
        $invoice = $this->sale(['location_id' => $dhaka->id]);
        $seen    = fn () => array_column($this->getJson("/api/v1/loyalty/sales/{$invoice}")->assertOk()->json('data'), 'programme');

        $this->assertSame(['Dhaka Club', 'Everywhere Club'], $seen());

        // At Chittagong alone: Dhaka Club's not seen; at Dhaka, both.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view'], [$chittagong->id]));
        $this->assertSame(['Everywhere Club'], $seen());

        Sanctum::actingAs($this->member(['loyalty.loyalty.view'], [$dhaka->id]));
        $this->assertSame(['Dhaka Club', 'Everywhere Club'], $seen());
    }

    /** A member of the business with a role of $permissions, at $locations - every one for null. */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    private function programmeOf(int $member): int
    {
        return (int) $this->getJson(self::MEMBERS."/{$member}")->assertOk()->json('data.programme.id');
    }

    /** A credit note of invoice $id - lines are [invoice line id, quantity, price] - saved and issued: its id. */
    private function issuedNote(int $id, array $lines): int
    {
        $note = $this->postJson("/api/v1/sales/invoices/{$id}/credit-notes", [
            'document_date' => '2026-11-20',
            'reason'        => 'Returned',
            'lines'         => array_map(fn (array $line) => ['source_line_id' => $line[0], 'quantity' => $line[1], 'unit_price' => $line[2]], $lines),
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/sales/credit-notes/{$note}/issue")->assertOk();

        return $note;
    }
}
