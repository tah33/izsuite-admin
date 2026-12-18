<?php

namespace Tests\Feature;

use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G3a: loyalty points redeemed on Sales invoices (21.24, 21.33).
 * The customer's points are taken off what the invoice comes to at their
 * programme's rate - 100 Stars for 5.00 - as a part of its discount, before
 * tax: no fewer than the programme redeems at once, no more than the member
 * has, nor than its share of the sale. A draft holds them; issuing it spends
 * them, a Redeemed entry linked to it; voiding it, or crediting it, gives
 * them back. The sale earns on what is left.
 *
 * The base invoice: 2 chairs at 150.00 less 10%, 270.00 + VAT 40.50, and
 * delivery 25.00 - 295.00 before tax, 29 Stars at one per 10 spent.
 */
class LoyaltyPointRedeemTest extends TestCase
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

    public function test_points_are_taken_off_an_invoice_spent_as_it_is_issued_and_the_sale_earns_on_what_is_left(): void
    {
        $member = $this->member();

        // Worked out with the form: 200 Stars, 10.00 off.
        $this->postJson('/api/v1/sales/calculate', [...$this->invoice(), 'loyalty_points' => 200])->assertOk()
            ->assertJsonPath('data.points', ['points' => 200, 'amount' => '10.00'])->assertJsonPath('data.points_refused', null)
            ->assertJsonPath('data.discount_total', '10.00');

        // Phase G3b: asked with none yet, the customer's Stars available.
        $this->postJson('/api/v1/sales/calculate', [...$this->invoice(), 'loyalty_points' => null])->assertOk()
            ->assertJsonPath('data.points_available', ['available' => 1000, 'name' => 'Stars'])->assertJsonPath('data.points', null);

        // A draft holds them: nothing spent yet.
        $id = $this->draft('invoices', ['document_date' => '2026-11-20', 'loyalty_points' => 200]);
        $this->getJson("/api/v1/sales/invoices/{$id}")->assertOk()->assertJsonPath('data.points', ['points' => 200, 'amount' => '10.00']);
        $this->assertSame([1000, 0], $this->points($member));

        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertOk();

        // Spent: 800 left - and the sale earns on 285.00, not 295.00: 28 Stars, pending.
        $this->assertSame([800, 28], $this->points($member));
        $this->assertContains(['redeemed', -200, 0, 'Redeemed on invoice INV-00001'], $this->entries($member));
        $this->getJson(self::MEMBERS."/{$member}")->assertJsonPath('data.redeemed_points', 200);
    }

    public function test_points_are_refused_saying_why(): void
    {
        $member    = $this->member();
        $refused   = fn (int $points) => $this->postJson('/api/v1/sales/calculate', [...$this->invoice(), 'loyalty_points' => $points])->assertOk()->json('data.points_refused');

        $this->assertSame('At least 50 Stars are redeemed at once.', $refused(20));
        $this->assertSame('The customer has 1,000 Stars available.', $refused(5000));

        // At most half the sale: 147.50 of 295.00 - 2,950 Stars; the member's 1,000 are worth 50.00.
        $this->putJson(self::PROGRAMMES."/{$this->programmeOf($member)}", [...$this->programmeBody(), 'redeem_max_percent' => 10])->assertOk();
        $this->assertSame('Stars pay at most 10% of a sale - 590 Stars on this one.', $refused(1000));

        // Saved, refused at the field - and nothing saved.
        $this->postJson('/api/v1/sales/invoices', $this->invoice(['loyalty_points' => 1000]))->assertUnprocessable()
            ->assertJsonPath('errors.loyalty_points.0', 'Stars pay at most 10% of a sale - 590 Stars on this one.');

        // Another customer, a member of none.
        $other = $this->business->contacts()->create(['type' => 'customer', 'name' => 'Rafiq Stores', 'user_id' => $this->user->id]);
        $this->postJson('/api/v1/sales/calculate', [...$this->invoice(['contact_id' => $other->id]), 'loyalty_points' => 100])->assertOk()
            ->assertJsonPath('data.points_refused', 'This customer has no loyalty membership whose points are redeemed here.')->assertJsonPath('data.points_available', null);

        // Loyalty off.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->assertSame('Points are redeemed through the Loyalty app: turn it on in the Apps Center first.', $refused(100));
    }

    public function test_a_draft_holding_points_spent_meanwhile_is_not_issued_and_spends_nothing(): void
    {
        $member = $this->member();
        $id     = $this->draft('invoices', ['document_date' => '2026-11-20', 'loyalty_points' => 600]);

        // 600 of the 1,000 spent on another sale meanwhile.
        $this->issuedInvoice(['document_date' => '2026-11-20', 'loyalty_points' => 600]);
        $this->assertSame(400, $this->points($member)[0]);

        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertUnprocessable()
            ->assertJsonPath('errors.loyalty_points.0', 'The 600 points cannot be redeemed now: the customer has 400 available. Take them off the invoice to issue it.');
        $this->getJson("/api/v1/sales/invoices/{$id}")->assertJsonPath('data.status', 'draft');
        $this->assertSame(400, $this->points($member)[0]);

        // Taken off, it is issued.
        $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['document_date' => '2026-11-20', 'loyalty_points' => null]))->assertOk()->assertJsonPath('data.points', null);
        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertOk();
        $this->assertSame(400, $this->points($member)[0]);
    }

    public function test_voiding_or_crediting_the_invoice_gives_the_points_back(): void
    {
        $member = $this->member();
        $id     = $this->issuedInvoice(['document_date' => '2026-11-20', 'loyalty_points' => 200]);
        $this->assertSame(800, $this->points($member)[0]);

        // A credit note for one of the chairs - 155.25 of 325.75 - gives back 95 of the 200, rounded down.
        $total = $this->getJson("/api/v1/sales/invoices/{$id}")->json('data.grand_total');
        $note  = $this->issuedNote($id, [[$this->lineOf($id, 0), '1', '150.00']]);
        $credited = $this->getJson("/api/v1/sales/invoices/{$id}")->json('data.credited_amount');
        $back     = intdiv(200 * (int) round((float) $credited * 100), (int) round((float) $total * 100));
        $this->assertSame(800 + $back, $this->points($member)[0]);
        $this->assertContains(['redeemed', $back, 0, 'Given back: invoice INV-00001 credited'], $this->entries($member));

        // The credit note voided: taken again.
        $this->postJson("/api/v1/sales/credit-notes/{$note}/void", ['reason' => 'Kept after all'])->assertOk();
        $this->assertSame(800, $this->points($member)[0]);

        // The invoice voided: all 200 back - and its earning taken back.
        $this->postJson("/api/v1/sales/invoices/{$id}/void", ['reason' => 'Ordered twice'])->assertOk();
        $this->assertSame([1000, 0], $this->points($member));
        $this->assertContains(['redeemed', 200, 0, 'Given back: invoice INV-00001 voided'], $this->entries($member));
        $this->getJson(self::MEMBERS."/{$member}")->assertJsonPath('data.redeemed_points', 0);
    }

    /** Uddin Traders, a member of an active programme of Stars - one per 10 spent, 100 redeemed for 5.00, 50 at least, half a sale at most - with 1,000 available. */
    private function member(): int
    {
        $programme = $this->postJson(self::PROGRAMMES, $this->programmeBody())->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$programme}/activate")->assertOk();

        $member = $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
        $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => 1000, 'reason' => 'Welcome gift'])->assertSuccessful();

        return $member;
    }

    private function programmeBody(): array
    {
        return [
            'name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01',
            'redeem_points' => 100, 'redeem_value' => '5.00', 'redeem_minimum' => 50, 'redeem_max_percent' => 50,
        ];
    }

    /** $member's points: [available, pending]. */
    private function points(int $member): array
    {
        $data = $this->getJson(self::MEMBERS."/{$member}")->assertOk()->json('data');

        return [$data['available_points'], $data['pending_points']];
    }

    /** $member's entries, oldest first: [type, points, pending, reason]. */
    private function entries(int $member): array
    {
        return array_reverse(array_map(fn (array $entry) => [$entry['type'], $entry['points'], $entry['pending'], $entry['reason']],
            $this->getJson(self::MEMBERS."/{$member}/entries")->assertOk()->json('data')));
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
