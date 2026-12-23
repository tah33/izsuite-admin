<?php

namespace App\Services\Api\Loyalty;

use App\Enums\SalesDocumentStatus;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Repositories\User\LoyaltySaleRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use App\Support\FeatureCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Doc 21 Phase H3c: referrals qualified and rewarded (21.28). A pending one
 * is due once its purchase is paid in full and its programme's days to wait
 * have passed - each business in its own today, while Loyalty is on. Then it
 * is ruled out - its referrer blocked, its purchase credited in full, or
 * come to less than its programme asks for - or both sides are given their
 * rewards, once, and told by e-mail. One that looks like a customer
 * referring themself, or whose reward cannot be given, qualifies but is
 * held, saying why, for the business to approve or rule out
 * (LoyaltyReferralReview). Once rewarded it stays so: the days to wait are
 * for a purchase to be brought back in.
 */
class LoyaltyReferralSettlement
{
    /** The most referrals one run settles, per programme. */
    private const PER_RUN = 500;

    public function __construct(
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltySaleRepository $sales,
        protected SalesDocumentRepository $documents,
        protected LoyaltySaleValue $value,
        protected LoyaltyReferralFlags $flags,
        protected LoyaltyReferralGiving $giving,
        protected LoyaltyReferralNotices $notices,
        protected BusinessCalendar $calendar,
    ) {}

    /** The scheduler's: every referral now due, settled. Returns how many were. */
    public function settleDue(): int
    {
        $settled = 0;

        foreach ($this->referrals->programmesWaiting() as $programme) {
            if (! $this->loyaltyOn($programme->workspace)) {
                continue;
            }

            $lastDay = CarbonImmutable::parse($this->today($programme->workspace))->subDays($programme->waiting_days)->toDateString();

            foreach ($this->referrals->dueUnder($programme, $lastDay, self::PER_RUN) as $id) {
                // One that fails is reported, and tried again by the next run: the rest are settled.
                try {
                    $settled += $this->settle($id) ? 1 : 0;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $settled;
    }

    /** Referral $id settled, if it is due: ruled out, held or rewarded. Whether it was. */
    public function settle(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $referral  = $this->referrals->lockedWithSale($id);
            $workspace = $referral?->programme->workspace;

            if ($referral?->status !== LoyaltyReferral::PENDING || ! $this->loyaltyOn($workspace)) {
                return false;
            }

            $today = $this->today($workspace);

            if ($referral->dueOn() === null || $referral->dueOn() > $today) {
                return false;
            }

            if ($failing = $this->failing($workspace, $referral)) {
                $this->ruleOut($referral, $failing, LoyaltyReferral::SOURCE_SCHEDULER);

                return true;
            }

            // One thing in the way of both sides is said once.
            $held = array_values(array_unique([
                ...$this->flags->of($referral),
                ...array_filter(array_map(fn (string $side) => $this->giving->obstacle($workspace, $referral, $side, $today), LoyaltyReferralProgramme::SIDES)),
            ]));

            if ($held !== []) {
                $this->referrals->update($referral, ['status' => LoyaltyReferral::QUALIFIED, 'qualified_at' => now(), 'review' => $held]);
                ActivityLogService::record('updated', "Held referral {$referral->code} of {$referral->nameOf('referred')} for review: ".implode(' ', $held), $referral, ['source' => LoyaltyReferral::SOURCE_SCHEDULER]);
                $this->notices->held($workspace, $referral);

                return true;
            }

            $this->reward($workspace, $referral, $today, LoyaltyReferral::SOURCE_SCHEDULER);

            return true;
        });
    }

    /**
     * Why $referral, paid for, does not qualify - null when it does: its
     * referrer is blocked, or is its customer, merged into one contact since;
     * or its purchase stands no more, was credited in full, or comes to
     * nothing, or to less than its programme asks for - its items after their
     * discounts, before tax, less what was credited; delivery is not counted.
     */
    public function failing(Workspace $workspace, LoyaltyReferral $referral): ?string
    {
        $invoice  = $referral->invoice;
        $referrer = $this->giving->contactOf($referral, 'referrer');

        if ($referral->referralCode?->isBlocked()) {
            return 'Its referrer is blocked.';
        }

        if ($referrer !== null && $referrer->id === $this->giving->contactOf($referral, 'referred')?->id) {
            return 'Its referrer and its customer are one contact now.';
        }

        if ($invoice?->status !== SalesDocumentStatus::Issued) {
            return 'Its purchase stands no more.';
        }

        $credited = (string) $invoice->credited_amount;
        $worth    = $this->worthOf($invoice);
        $least    = $referral->programme->minimum_purchase;

        if (bccomp($credited, '0', 2) > 0 && (bccomp($credited, (string) $invoice->grand_total, 2) >= 0 || bccomp($worth, '0', 2) <= 0)) {
            return 'Its purchase was credited in full.';
        }

        if (bccomp($worth, '0', 2) <= 0) {
            return 'Its items come to nothing after their discounts.';
        }

        if ($least !== null && bccomp($worth, (string) $least, 2) < 0) {
            $format = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
            $money  = fn (string $amount) => $format->money($amount, (string) $workspace->base_currency);

            return "Its items come to {$money($worth)} before tax, less than the {$money((string) $least)} its programme asks for.";
        }

        return null;
    }

    /**
     * $referral - held in the caller's transaction, and qualifying - given its
     * rewards on $today through $source, by $user when they approved it: a
     * side that cannot be given its own is left out, saying why. Both are told
     * by e-mail once it is saved.
     */
    public function reward(Workspace $workspace, LoyaltyReferral $referral, string $today, string $source, ?User $user = null): void
    {
        $given = [];

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            if (! $this->giving->gives($referral, $side)) {
                continue;
            }

            $obstacle = $this->giving->obstacle($workspace, $referral, $side, $today);
            $given    = [...$given, ...($obstacle ? ["{$side}_note" => $obstacle] : $this->giving->give($workspace, $referral, $side, $today))];
        }

        $this->referrals->update($referral, [
            ...$given,
            'status'       => LoyaltyReferral::REWARDED,
            'qualified_at' => $referral->qualified_at ?? now(),
            'rewarded_at'  => now(),
            ...$this->reviewed($user),
        ]);

        ActivityLogService::record('updated', ($user ? 'Approved and rewarded' : 'Rewarded')." referral {$referral->code}: {$referral->nameOf('referred')}, referred by {$referral->nameOf('referrer')}", $referral, ['source' => $source], $user);

        $this->notices->rewarded($workspace, $referral);
    }

    /** $referral ruled out for $reason through $source - by $user, when they did - inside the caller's transaction: final, and counted no more. */
    public function ruleOut(LoyaltyReferral $referral, string $reason, string $source, ?User $user = null): void
    {
        $this->referrals->update($referral, ['status' => LoyaltyReferral::DISQUALIFIED, 'reason' => mb_substr($reason, 0, LoyaltyReferral::MAX_REASON), ...$this->reviewed($user)]);

        ActivityLogService::record('updated', "Ruled out referral {$referral->code} of {$referral->nameOf('referred')}: {$reason}", $referral, ['source' => $source], $user);
    }

    /** What $invoice's items come to in the base currency, less its credit notes: after their discounts, before tax. */
    private function worthOf(SalesDocument $invoice): string
    {
        $family = $this->sales->familyOf($invoice);
        $worth  = $this->value->net($invoice, $this->sales->linesOf($invoice), $family);

        foreach ($this->documents->issuedCreditNotesOf($invoice) as $note) {
            $worth = bcsub($worth, $this->value->net($note, $this->sales->linesOf($note), $family), 10);
        }

        return Decimal::round(bcmul($worth, Decimal::of((string) $invoice->exchange_rate), 10));
    }

    /** Who reviewed it, and when - nothing, when no one did. */
    private function reviewed(?User $user): array
    {
        return $user ? ['reviewed_by' => $user->id, 'reviewed_at' => now()] : [];
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }

    /** Whether Loyalty is on, and its referrals: until they are, those due wait. */
    private function loyaltyOn(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('loyalty') && Features::enabled(FeatureCatalog::REFERRALS, $workspace);
    }
}
