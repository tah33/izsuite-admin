<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPortalLink;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\WorkspaceFileRepository;
use App\Services\Api\Sales\SalesSnapshots;
use App\Services\Files\FileStorage;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Database\Eloquent\Collection;

/**
 * The customer portal's page (Doc 20 Phase H1, section 20.28), worded for
 * the customer: the business as its documents show it; what they have left
 * to pay, and how much of it is overdue; their subscriptions - the running
 * ones first - each with what it bills, how and when; and their invoices,
 * the latest first, each opening its own secure link to see and pay it.
 * Never the business's notes, nor anything of another customer's. Phase
 * H2a: what it asks them of each - a new price to answer, a renewal to
 * confirm - as the business lets them.
 */
class CustomerPortalScreen
{
    /** How many invoices the page lists, the latest first. */
    public const INVOICES = 24;

    public function __construct(
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSchedule $schedule,
        protected SalesSnapshots $snapshots,
        protected WorkspaceFileRepository $files,
        protected FileStorage $fileStorage,
        protected BusinessCalendar $calendar,
        protected CustomerPortalAsks $asks,
        protected CustomerSubscriptionSettingRepository $settings,
    ) {}

    /** @param  Collection<int, CustomerSubscription>  $subscriptions  the customer's, as CustomerSubscriptionRepository::ofCustomer() gives them */
    public function of(CustomerPortalLink $link, Collection $subscriptions): array
    {
        $workspace = $link->workspace;
        $today     = $this->calendar->today($workspace)->toDateString();
        $ids       = $subscriptions->modelKeys();
        $business  = $this->snapshots->business($workspace, null);
        $invoices  = $ids ? $this->periods->invoicesOf($ids, self::INVOICES) : new Collection;
        $settings  = $this->settings->forWorkspace($workspace);

        return [
            'business'      => [
                'name'  => $business['name'],
                'logo'  => $this->logo($workspace, $business['logo_file_id']),
                'lines' => array_values(array_filter([...$business['address'] ?? [], $business['phone'], $business['email'], $business['website']])),
            ],
            'customer'      => $link->contact->name,
            'owing'         => $ids ? $this->owing($ids, $today) : [],
            'subscriptions' => $subscriptions->sortBy(fn (CustomerSubscription $subscription) => $subscription->hasEnded() ? 1 : 0)
                ->map(fn (CustomerSubscription $subscription) => $this->subscription($link, $subscription, $settings, $today))->values()->all(),
            'invoices'      => $invoices->map(fn (SalesDocument $invoice) => $this->invoice($workspace, $link, $invoice, $today))->all(),
            'more'          => $ids ? max(0, $this->periods->countInvoicesOf($ids) - $invoices->count()) : 0,
            'powered'       => $business['powered_by'],
        ];
    }

    /** @return list<array{left: string, overdue: ?string}> what is left to pay in each currency, and how much of it is overdue */
    private function owing(array $ids, string $today): array
    {
        $rules = new SalesDocumentRules;
        $sum   = fn (Collection $invoices) => $invoices->reduce(fn (string $total, SalesDocument $invoice) => bcadd($total, (string) $invoice->balance_due, 2), '0');

        return $this->periods->owingOf($ids)->groupBy('currency')->map(function (Collection $invoices, string $currency) use ($rules, $sum, $today) {
            $late = $invoices->filter(fn (SalesDocument $invoice) => $rules->overdue($invoice, $today));

            return ['left' => $this->money($currency, $sum($invoices)), 'overdue' => $late->isEmpty() ? null : $this->money($currency, $sum($late))];
        })->values()->all();
    }

    private function subscription(CustomerPortalLink $link, CustomerSubscription $subscription, CustomerSubscriptionSetting $settings, string $today): array
    {
        $workspace              = $link->workspace;
        [$status, $tone, $note] = $this->status($workspace, $subscription);
        $ended                  = $subscription->hasEnded();
        $lines                  = $subscription->lines->concat($subscription->addons);
        $byUse                  = $lines->contains(fn (CustomerSubscriptionLine $line) => $line->billing_model === CustomerPlan::METERED);

        return [
            'anchor'  => "subscription-{$subscription->id}",
            'number'  => $subscription->number,
            'plan'    => $subscription->plan?->name,
            'status'  => $status,
            'tone'    => $tone,
            'note'    => $note,
            'charges' => $ended ? null : $this->money($subscription->currency, $subscription->amount).', billed '
                .CustomerPlan::billedLabel($subscription->interval_count, $subscription->interval_unit, $subscription->timing)
                .($byUse ? ', plus what you use' : '').' - before tax',
            'lines'   => $ended ? [] : [
                ...$lines->map(fn (CustomerSubscriptionLine $line) => $this->line($line, $subscription->currency))->all(),
                ...(bccomp((string) $subscription->discount_amount, '0', 2) > 0 ? [[
                    'name'   => 'Discount',
                    'detail' => $subscription->discount_type === CustomerSubscription::PERCENT ? rtrim(rtrim((string) $subscription->discount_value, '0'), '.').'% off' : null,
                    'amount' => '-'.$this->money($subscription->currency, $subscription->discount_amount),
                ]] : []),
            ],
            'dates'   => $ended ? [] : $this->dates($workspace, $subscription, $today),
            // Phase H3: its confirmation, as a PDF.
            'pdf'     => route('portal.subscription', [$link->token, $subscription->id], false),
            // Phase H2a.
            'asks'    => $ended ? ['price' => null, 'renewal' => null, 'cancel' => null] : $this->asks->of($link, $subscription, $settings),
        ];
    }

    /** @return array{0: string, 1: string, 2: ?string} its status as the customer reads it, its tone, and what it means for them */
    private function status(Workspace $workspace, CustomerSubscription $subscription): array
    {
        $pause = $subscription->pause;

        return match (true) {
            $subscription->dunning === CustomerSubscription::SUSPENDED => ['Suspended', 'bad', 'Suspended while invoices are overdue - pay them below and it carries on.'],
            $subscription->dunning === CustomerSubscription::PAST_DUE  => ['Past due', 'bad', 'An invoice is overdue - pay it below to keep your subscription.'],
            $subscription->status === CustomerSubscription::TRIALING   => ['Trial', 'ok', 'Your trial ends on '.$this->day($workspace, $subscription->trial_end_date->toDateString()).'.'],
            $subscription->status === CustomerSubscription::PAUSED     => ['Paused', 'warn', ($pause ? 'Paused since '.$this->day($workspace, $pause->paused_on->toDateString()) : 'Paused')
                .($pause?->resumes_on ? ' - it resumes on '.$this->day($workspace, $pause->resumes_on->toDateString()).'.' : ' - until it is resumed.')],
            $subscription->status === CustomerSubscription::CANCELLATION_SCHEDULED => ['Ending', 'warn', 'It ends on '.$this->day($workspace, $subscription->cancels_on->toDateString()).'.'],
            $subscription->hasEnded() => [$subscription->status === CustomerSubscription::EXPIRED ? 'Expired' : 'Cancelled', 'muted', $subscription->ended_at
                ? 'It ended on '.$this->day($workspace, $subscription->ended_at->copy()->setTimezone($this->calendar->timezone($workspace))->toDateString()).'.' : null],
            default => ['Active', 'ok', null],
        };
    }

    /** @return list<array{0: string, 1: string}> when it bills: its period, next invoice and term */
    private function dates(Workspace $workspace, CustomerSubscription $subscription, string $today): array
    {
        $rows   = [];
        $paused = $subscription->status === CustomerSubscription::PAUSED;

        if (! $paused && $subscription->status !== CustomerSubscription::TRIALING) {
            [, $from, $to] = $this->schedule->periodAt($subscription, $today);
            $rows[]        = ['This period', $this->day($workspace, $from->toDateString()).' to '.$this->day($workspace, $to->toDateString())];
        }

        $next = $subscription->next_invoice_date?->toDateString();

        if ($next && ! $paused && ($subscription->cancels_on === null || $next <= $subscription->cancels_on->toDateString())) {
            $rows[] = ['Next invoice', $this->day($workspace, $next)];
        }

        if ($term = $this->schedule->term($subscription)) {
            $rows[] = ['Term', CustomerPlan::termLabel($subscription->term_periods, $subscription->interval_count, $subscription->interval_unit).', '
                .$this->day($workspace, $term['starts_on']).' to '.$this->day($workspace, $term['ends_on'])
                .match (true) {
                    $subscription->status === CustomerSubscription::CANCELLATION_SCHEDULED => '',
                    $subscription->renews() => ' - it renews on '.$this->day($workspace, $term['renews_on']),
                    default => ' - then it ends, unless renewed',
                }];
        }

        return $rows;
    }

    /** @return array{name: string, detail: ?string, amount: string} a line or add-on: what it is, how it is priced, and what it comes to */
    private function line(CustomerSubscriptionLine $line, string $currency): array
    {
        $quantity = $this->quantity($line->quantity);
        $unit     = $line->usageMetric?->unit ?: 'unit';
        $amount   = $this->money($currency, $line->amount);

        [$detail, $amount] = match ($line->billing_model) {
            CustomerPlan::PER_UNIT => ["{$quantity} × ".$this->money($currency, $line->unit_price), $amount],
            CustomerPlan::GRADUATED, CustomerPlan::VOLUME => ["{$quantity} at tiered prices", $amount],
            CustomerPlan::METERED  => ['By use'.($line->usageMetric ? " of {$line->usageMetric->name}" : '')
                .($line->tiers ? ', at tiered prices' : ($line->unit_price !== null ? ', '.$this->money($currency, $line->unit_price)." a {$unit}" : ''))
                .(bccomp((string) $line->included_quantity, '0', 3) > 0 ? ', '.$this->quantity($line->included_quantity)." {$unit} included" : ''), 'By use'],
            CustomerPlan::ONE_TIME => [CustomerPlanLine::CHARGE_KINDS[$line->charge_kind] ?? 'One-time charge', "{$amount} once"],
            default                => [null, $amount],
        };

        return ['name' => $line->description ?: ($line->item?->name ?? 'Charge'), 'detail' => $detail, 'amount' => $amount];
    }

    private function invoice(Workspace $workspace, CustomerPortalLink $link, SalesDocument $invoice, string $today): array
    {
        $left = bccomp((string) $invoice->balance_due, '0', 2) > 0;

        [$status, $tone] = match (true) {
            ! $left => ['Paid', 'ok'],
            (new SalesDocumentRules)->overdue($invoice, $today) => ['Overdue', 'bad'],
            bccomp((string) $invoice->balance_due, (string) $invoice->grand_total, 2) < 0 => ['Part paid', 'warn'],
            default => ['To pay', 'warn'],
        };

        return [
            'number' => $invoice->number,
            'for'    => $invoice->subscriptionPeriods->pluck('subscription.number')->filter()->unique()->implode(', '),
            'date'   => $this->day($workspace, $invoice->document_date),
            'due'    => $invoice->due_date ? $this->day($workspace, $invoice->due_date) : null,
            'total'  => $this->money($invoice->currency, $invoice->grand_total),
            'left'   => $left ? $this->money($invoice->currency, $invoice->balance_due) : null,
            'status' => $status,
            'tone'   => $tone,
            'url'    => route('portal.invoice', [$link->token, $invoice->id], false),
        ];
    }

    private function logo(Workspace $workspace, ?int $fileId): ?string
    {
        $file = $fileId ? $this->files->findFor($workspace, $fileId) : null;

        return $file ? $this->fileStorage->dataUri($file) : null;
    }

    /** "USD 1,250.00" */
    private function money(string $currency, string|float|null $amount): string
    {
        return "{$currency} ".number_format((float) $amount, 2);
    }

    /** A day as the business writes it. */
    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }

    /** "2", "1.5" - a quantity without its trailing zeros. */
    private function quantity(string|float|null $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 3, '.', ''), '0'), '.');
    }
}
