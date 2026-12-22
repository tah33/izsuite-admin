<?php

namespace App\Services\Api\Loyalty;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltySaleRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase F2c (21.22, 21.23): loyalty points earned from sales. An
 * invoice issued - by Sales, the POS, the online store or Subscriptions -
 * gives each of its customer's memberships that earns from it its points,
 * pending: active, joined by the invoice's day, in a programme issuing
 * points that day, for its channel and location. A deposit invoice earns
 * nothing: the invoice it is taken off earns its whole value. The points
 * are worked out once, as the programme is when the invoice is issued.
 *
 * Its credit notes take back the share of its points that their value is
 * of its value - all of them, credited in full - and a credit note voided
 * gives its share back; voiding the invoice takes back all of them. What is
 * taken back leaves what still waits first, then what the sale made
 * available that is not used or expired - never more, so no balance goes
 * below none; what was used stays used.
 *
 * Once the invoice is paid in full and its days to return have passed, what
 * waits is made available, to expire as the programme's points do. While
 * Loyalty is off, no sale earns and nothing that waits is made available:
 * the hourly sweep sees to it once it is on again. A sale credited, voided
 * or rewritten smaller meanwhile still takes its points back - no one would
 * come back to it (Phase J5b).
 *
 * Phase F3a: a member's tier, while active, multiplies a sale's points -
 * all but a first purchase's - rounded down; each sale's pending points
 * keep what it was worth, in the base currency; and once its points are
 * made available, its member moves up to a tier it now qualifies for.
 */
class LoyaltySales
{
    /** The most sales one run settles, per programme. */
    private const PER_RUN = 500;

    public function __construct(
        protected LoyaltySaleRepository $sales,
        protected LoyaltyMembershipRepository $memberships,
        protected SalesDocumentRepository $documents,
        protected LoyaltySaleValue $value,
        protected LoyaltyLedger $ledger,
        protected BusinessCalendar $calendar,
        protected LoyaltyTierReview $tierReview,
    ) {}

    /** Invoice $invoice issued - inside the transaction issuing it: the points it gives, pending; then followed. */
    public function issued(SalesDocument $invoice): void
    {
        if (! $this->isInvoice($invoice) || $invoice->is_deposit || $invoice->contact_id === null) {
            return;
        }

        $memberships = $this->sales->openMembershipsOf($invoice->workspace_id, $invoice->contact_id);

        if ($memberships->isEmpty() || ! $this->loyaltyOn($workspace = $this->sales->workspaceOf($invoice))) {
            return;
        }

        $day    = $this->today($workspace);
        $family = $this->sales->familyOf($invoice);
        $lines  = $this->sales->linesOf($invoice);

        foreach ($memberships as $membership) {
            $current = $this->memberships->locked($membership);

            // One sale gives its points once.
            if (! $this->earnsFrom($current, $invoice, $family) || $this->sales->heldFrom($current, $invoice->id)['entries'] > 0) {
                continue;
            }

            $sale = $this->pointsFor($current, $invoice, $family, $lines);

            if ($sale['points'] > 0) {
                $this->ledger->post($current, $day, ['type' => LoyaltyPointEntry::PENDING, 'pending' => $sale['points'], 'value' => $sale['spent'], 'sales_document_id' => $invoice->id, 'source' => LoyaltyPointEntry::SOURCE_API]);
            }
        }

        $this->follow($invoice);
    }

    /** Invoice $invoice changed - paid, credited, voided - inside the transaction changing it: each membership's points from it brought in line. */
    public function follow(SalesDocument $invoice): void
    {
        if (! $this->isInvoice($invoice)) {
            return;
        }

        $memberships = $this->sales->earningFrom($invoice->id);

        if ($memberships->isEmpty()) {
            return;
        }

        $workspace = $this->sales->workspaceOf($invoice);
        $day       = $this->today($workspace);
        $on        = $this->loyaltyOn($workspace);

        foreach ($memberships as $membership) {
            $this->settle($workspace, $this->memberships->locked($membership), $invoice, $day, LoyaltyPointEntry::SOURCE_API, $on);
        }
    }

    /**
     * Online order invoice $invoice rewritten with its order, nothing settling
     * it yet - inside the transaction editing it: the points it gives worked
     * out again, as it is now, and what waits changed by the difference -
     * fewer only, while Loyalty is off.
     */
    public function rewritten(SalesDocument $invoice): void
    {
        $memberships = $this->sales->earningFrom($invoice->id);

        if ($memberships->isEmpty()) {
            return;
        }

        $workspace = $this->sales->workspaceOf($invoice);
        $day       = $this->today($workspace);
        $on        = $this->loyaltyOn($workspace);
        $family    = $this->sales->familyOf($invoice);
        $lines     = $this->sales->linesOf($invoice);

        foreach ($memberships as $membership) {
            $current = $this->memberships->locked($membership);

            if ($current === null || $current->isClosed()) {
                continue;
            }

            $sale   = $this->sales->heldFrom($current, $invoice->id);
            $now    = $this->pointsFor($current, $invoice, $family, $lines);
            $change = max($now['points'] - $sale['given'], -$sale['waiting']);

            // Where it no longer earns - suspended, the programme paused, Loyalty off - fewer points only, never more.
            if ($change > 0 && (! $on || ! $this->earnsFrom($current, $invoice, $family))) {
                continue;
            }

            if ($change !== 0) {
                $this->ledger->post($current, $day, ['type' => LoyaltyPointEntry::PENDING, 'pending' => $change, 'value' => bcsub($now['spent'], $sale['worth'], 2), 'sales_document_id' => $invoice->id, 'reason' => 'Its order was changed', 'source' => LoyaltyPointEntry::SOURCE_API]);
            }
        }

        $this->follow($invoice);
    }

    /**
     * The scheduler's: the points waiting on sales now settled - paid in full,
     * their days to return passed, in each business's today, or voided -
     * made available, or taken back. Returns how many sales' points moved.
     */
    public function settleDue(): int
    {
        $settled = 0;

        foreach ($this->sales->programmesWaiting() as $programme) {
            if (! $this->loyaltyOn($programme->workspace)) {
                continue;
            }

            $day     = $this->today($programme->workspace);
            $lastDay = CarbonImmutable::parse($day)->subDays((int) $programme->return_days)->toDateString();

            foreach ($this->sales->settledSales($programme, $lastDay, self::PER_RUN) as $sale) {
                $settled += DB::transaction(function () use ($programme, $sale, $day) {
                    $membership = $this->sales->membership((int) $sale->membership_id);
                    $invoice    = $this->sales->invoice((int) $sale->sales_document_id);

                    return $membership && $invoice && $this->settle($programme->workspace, $this->memberships->locked($membership), $invoice, $day, LoyaltyPointEntry::SOURCE_SCHEDULER) ? 1 : 0;
                });
            }
        }

        return $settled;
    }

    /**
     * $membership's points from $invoice brought in line - taken back as it is
     * credited or voided, given back as a credit note is voided - and what
     * waits made available once due - while Loyalty is $on - its member then
     * moved up to a tier it qualifies for. Whether any moved.
     */
    private function settle(Workspace $workspace, ?LoyaltyMembership $membership, SalesDocument $invoice, string $day, string $source, bool $on = true): bool
    {
        if ($membership === null || $membership->isClosed()) {
            return false;
        }

        $sale  = $this->sales->heldFrom($membership, $invoice->id);
        $owed  = $this->owed($membership->programme, $invoice, $sale['given']);
        $moved = false;

        if ($owed < $sale['held']) {
            $moved = $this->takeBack($membership, $invoice, $sale['waiting'], $sale['held'] - $owed, $day, $source);
        } elseif ($owed > $sale['held']) {
            $this->ledger->post($membership, $day, ['type' => LoyaltyPointEntry::REVERSED, 'pending' => $owed - $sale['held'], 'sales_document_id' => $invoice->id, 'reason' => 'A credit note of its sale was voided', 'source' => $source]);
            $moved = true;
        }

        $waiting = $moved ? $this->sales->heldFrom($membership, $invoice->id)['waiting'] : $sale['waiting'];

        if ($on && $waiting > 0 && $this->due($membership->programme, $invoice, $day)) {
            $this->ledger->post($membership, $day, [
                'type'              => LoyaltyPointEntry::ACTIVATED,
                'points'            => $waiting,
                'pending'           => -$waiting,
                'expires_on'        => $this->ledger->expiryFrom($day, $membership->programme->expiry_months),
                'sales_document_id' => $invoice->id,
                'source'            => $source,
            ]);
            $moved = true;

            $this->tierReview->upgradeNow($workspace, $membership, $day);
        }

        return $moved;
    }

    /** What $invoice's points come to now, of the $given it gave: none once voided or credited in full; else less its credit notes' share. */
    private function owed(LoyaltyProgramme $programme, SalesDocument $invoice, int $given): int
    {
        if ($given <= 0 || $invoice->status !== SalesDocumentStatus::Issued) {
            return 0;
        }

        $notes = $this->documents->issuedCreditNotesOf($invoice);

        if ($notes->isEmpty()) {
            return $given;
        }

        if (bccomp(Decimal::of($invoice->credited_amount), Decimal::of($invoice->grand_total), 2) >= 0) {
            return 0;
        }

        $programme = $this->sales->withEarning($programme);
        $family    = $this->sales->familyOf($invoice);
        $sold      = $this->value->of($programme, $invoice, $this->sales->linesOf($invoice), $family);
        $value     = '0';
        $units     = 0;

        foreach ($notes as $note) {
            $credited = $this->value->of($programme, $note, $this->sales->linesOf($note), $family);
            $value    = bcadd($value, $credited['value'], 10);
            $units   += $credited['units'];
        }

        // The share credited: by value - or, the sale worth nothing, by the units of its items.
        $share = match (true) {
            bccomp($sold['value'], '0', 10) > 0 => bcdiv($value, $sold['value'], 10),
            $sold['units'] > 0                  => bcdiv((string) $units, (string) $sold['units'], 10),
            default                             => '0',
        };

        return bccomp($share, '1', 10) >= 0 ? 0 : $given - (int) Decimal::round(bcmul((string) $given, $share, 10), 0);
    }

    /** $owed of $membership's points from $invoice taken back: what waits first, then what it made available still there. Whether any were. */
    private function takeBack(LoyaltyMembership $membership, SalesDocument $invoice, int $waiting, int $owed, string $day, string $source): bool
    {
        $pending = min($owed, $waiting);
        $left    = $owed - $pending;
        $takes   = [];

        foreach ($left > 0 ? $this->sales->lotsOf($membership, $invoice->id) : [] as $lot) {
            if ($left === 0) {
                break;
            }

            $takes[] = [min($left, $lot->remaining), $lot];
            $left   -= min($left, $lot->remaining);
        }

        // Nothing still there to take: what was used stays used.
        if ($pending === 0 && $takes === []) {
            return false;
        }

        $reason = ($invoice->status === SalesDocumentStatus::Issued ? 'Its sale was credited' : 'Its sale was voided').($left > 0 ? "; {$left} already used or expired, so kept" : '');
        [$points, $lot] = array_shift($takes) ?? [0, null];

        $this->ledger->post($membership, $day, ['type' => LoyaltyPointEntry::REVERSED, 'pending' => -$pending, 'points' => -$points, 'sales_document_id' => $invoice->id, 'reason' => $reason, 'source' => $source], $lot);

        foreach ($takes as [$points, $lot]) {
            $this->ledger->post($membership, $day, ['type' => LoyaltyPointEntry::REVERSED, 'points' => -$points, 'sales_document_id' => $invoice->id, 'reason' => $reason, 'source' => $source], $lot);
        }

        return true;
    }

    /** Whether $membership earns from $invoice, made by $family's app: active, joined by its day, its programme issuing points that day, for its channel and location. */
    private function earnsFrom(?LoyaltyMembership $membership, SalesDocument $invoice, string $family): bool
    {
        if ($membership?->status !== LoyaltyMembership::ACTIVE) {
            return false;
        }

        $day       = substr((string) $invoice->document_date, 0, 10);
        $programme = $this->sales->withEarning($membership->programme);
        $channel   = array_search($family, LoyaltyProgramme::CHANNEL_APPS, true);

        return $membership->joined_on->toDateString() <= $day
            && $programme->issuesOn($day)
            && $channel !== false && in_array($channel, $programme->channels ?? [], true)
            && ($programme->all_locations || ($invoice->location_id !== null && $programme->locations->contains('id', $invoice->location_id)));
    }

    /**
     * The points $invoice's $lines give $membership, as its programme is now:
     * for what they are worth and its rules, times its tier's multiplier -
     * and a first purchase, its first sale; and what they are worth, in the
     * base currency.
     *
     * @return array{points: int, spent: string}
     */
    private function pointsFor(LoyaltyMembership $membership, SalesDocument $invoice, string $family, Collection $lines): array
    {
        $programme = $this->sales->withEarning($membership->programme);
        $sale      = $this->value->of($programme, $invoice, $lines, $family);
        $points    = $this->multiplied($membership, $sale['points']);
        $first     = $programme->ruleOf(LoyaltyEarningRule::FIRST_PURCHASE);
        $counts    = bccomp($sale['value'], '0', 10) > 0 || $sale['units'] > 0;

        if ($first && $counts) {
            $firstSale = $this->sales->firstSaleOf($membership);
            $points   += $firstSale === null || $firstSale === $invoice->id ? $first->points : 0;
        }

        return ['points' => $points, 'spent' => $sale['spent']];
    }

    /** $points times $membership's tier's multiplier - an active tier's - rounded down. */
    private function multiplied(LoyaltyMembership $membership, int $points): int
    {
        $tier = $membership->tier;

        if ($points <= 0 || $tier === null || ! $tier->isActive() || bccomp(Decimal::of($tier->multiplier), '1', 2) <= 0) {
            return $points;
        }

        return (int) bcmul((string) $points, Decimal::of($tier->multiplier), 0);
    }

    /** Whether $invoice's points are due to be available on $day: issued, paid in full, its days to return passed. */
    private function due(LoyaltyProgramme $programme, SalesDocument $invoice, string $day): bool
    {
        return $invoice->status === SalesDocumentStatus::Issued && $invoice->payment_status === 'paid'
            && CarbonImmutable::parse(substr((string) $invoice->document_date, 0, 10))->addDays((int) $programme->return_days)->toDateString() <= $day;
    }

    private function isInvoice(SalesDocument $document): bool
    {
        return $document->type === DocumentType::Invoice;
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }

    /** Whether Loyalty is on for $workspace: while it is off, no point moves. */
    private function loyaltyOn(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('loyalty');
    }
}
