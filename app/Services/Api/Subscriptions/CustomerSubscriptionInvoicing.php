<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Item;
use App\Models\User\SalesDocument;
use App\Models\User\TaxRate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Repositories\User\SalesSettingRepository;
use App\Repositories\User\TaxRateRepository;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Api\Loyalty\LoyaltySales;
use App\Services\Api\Sales\SalesDocumentService;
use App\Services\Api\Sales\SalesLines;
use App\Services\Api\Sales\SalesSnapshots;
use App\Services\Documents\DocumentNumbers;
use App\Services\Documents\DocumentTemplates;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Closure;

/**
 * A subscription's invoice for one billing period (Doc 20 section 20.13 -
 * Phase C1): one of the business's Sales invoices, made by Subscriptions
 * (its source app), so it counts as a sale once issued, by its date.
 *
 * - Dated the business's day it is made, due by its payment terms - the
 *   subscription's, else its customer's, else Settings → Sales' - for its
 *   customer, at its location, in its currency at the business's rate for
 *   that day (none: refused until there is one), with its salesperson, team
 *   and own billing address. Its reference is the subscription's number,
 *   the customer's reference theirs; Settings → Sales' notes and terms, as a
 *   new invoice has them.
 * - Its lines are the subscription's lines and recurring add-ons, as they
 *   were activated - a tiered line in its portions, each at its tier's price
 *   and each flat fee its own (CustomerPlanPricing::portions()) - and, on its
 *   first period, its one-time add-ons. Metered usage is billed by its usage
 *   (Phase F2). Each line names its period and keeps it, and through it the
 *   subscription (20.13).
 * - Its tax is worked out on the day, as a new sales line takes it: none
 *   while taxes are off; the customer's tax treatment's rate; else the
 *   item's own sales tax while it is in effect, else the business's default.
 * - The subscription's discount comes off the lines that take it, shared
 *   over them as an amount each - its percentage of what they come to, or
 *   its amount - so the invoice comes to what the subscription says, before
 *   tax.
 * - A draft for review, or issued - numbered, with the business, customer
 *   and template as issuing keeps them. Nothing is kept of one that fails:
 *   it is made inside the transaction that keeps its period.
 * - Phase C2: one invoice may bill several subscriptions' periods, combined
 *   (makeFor()) - its reference each of their numbers, each line its own
 *   period, each subscription's discount on its own lines (20.14).
 * - Phase D1: its one-time lines - its plan's and its one-time add-ons, each
 *   saying what it is (a setup fee…) - on its first period's invoice, or,
 *   where its trial started with them invoiced, on that invoice alone
 *   ("SUB-00001/Setup"), never again by the schedule (20.16).
 * - Phase D2a: a subscription started partway through a billing period has
 *   its partial days, to its anchor, prorated (CustomerSubscriptionProration).
 *   Each recurring line is prorated on a line of its own, saying its days, on
 *   one of two invoices: the partial days' own ("SUB-00001/Partial"), which
 *   is its first invoice and so bills its one-time charges, or its first
 *   period's. Its discount comes off them as their own.
 * - Phase D2b: its changes' charges (CustomerSubscriptionChangeRows) - on a
 *   change's own invoice ("SUB-00001/Change 1"), or on the next period's
 *   where they were added to it. Each invoice line keeps the subscription
 *   line it bills (customer_subscription_line_id), so a credit finds it -
 *   and (Phase E1) what it bills (customer_subscription_charge): its period,
 *   partial days, a change's charge or a one-time charge.
 * - Phase E2c: a pause's prorated adjustment - the rest of the period it
 *   resumed in, each recurring line prorated on a line of its own, saying
 *   its days (charge resume) - on an invoice of its own ("SUB-00001/Resumed"),
 *   or on its next period's, which claims it. Billed in arrears, a period
 *   paused after its first day is billed for its days not paused: each
 *   recurring line prorated alike, saying the days paused.
 * - Phase F2: a billing period's invoice bills the usage of its periods
 *   ended by its billing day, not billed before (CustomerUsageInvoicing) -
 *   each period's of each metric on a line of its own (charge usage); an
 *   ended subscription's last usage on an invoice of its own
 *   ("SUB-00001/Usage").
 */
class CustomerSubscriptionInvoicing
{
    public function __construct(
        protected SalesDocumentRepository $salesDocuments,
        protected SalesSettingRepository $salesSettings,
        protected SalesDocumentService $documents,
        protected SalesLines $salesLines,
        protected SalesSnapshots $snapshots,
        protected DocumentTemplates $templates,
        protected DocumentNumbers $documentNumbers,
        protected ExchangeRateService $exchangeRates,
        protected TaxRateRepository $taxRates,
        protected CustomerPlanPricing $pricing,
        protected CustomerSubscriptionProration $proration,
        protected CustomerSubscriptionChangeRows $changeRows,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerUsageInvoicing $usage,
        protected LoyaltySales $loyaltySales,
    ) {}

    /**
     * $subscription's invoice for $period, dated $today: issued when $issue,
     * else a draft - none when the period has nothing to bill. $user made it
     * by hand; none, the schedule.
     *
     * @throws SubscriptionInvoiceRefused when it cannot be made as things are
     */
    public function make(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, string $today, bool $issue, ?User $user): ?SalesDocument
    {
        return $this->makeFor($workspace, [[$subscription, $period]], $today, $issue, $user);
    }

    /**
     * Phase C2: one invoice for $parts, each a subscription and its period -
     * one customer's, billed the same day and alike in all its invoice's
     * header holds (CustomerSubscriptionBilling combines them so; the first's
     * details stand for all) - its lines each subscription's in turn, each
     * with its own discount and keeping its own period (20.14). None when
     * none of them has anything to bill.
     *
     * @param  non-empty-list<array{0: CustomerSubscription, 1: CustomerSubscriptionPeriod}>  $parts
     *
     * @throws SubscriptionInvoiceRefused when it cannot be made as things are
     */
    public function makeFor(Workspace $workspace, array $parts, string $today, bool $issue, ?User $user): ?SalesDocument
    {
        $first   = $parts[0][0];
        $taxFor  = $this->taxFor($workspace, $first->contact, $today);
        $rows    = [];
        $billing = [];
        $billed  = [];
        $charges = [];

        foreach ($parts as [$subscription, $period]) {
            // Phase E2c: billed in arrears, a period paused after its first day is billed for its days not paused.
            $kept = $this->proration->keptDays($subscription, $period);
            $own  = [
                ...$this->discounted($subscription, $this->rows($workspace, $subscription, $period, $taxFor, $kept !== null)),
                ...($kept === null ? [] : $this->kept($workspace, $subscription, $period, $kept, $taxFor)),
                ...$this->prorated($workspace, $subscription, $period, $taxFor),
                ...$this->changeRows->for($workspace, $subscription, $period, $taxFor),
                ...$this->resumed($workspace, $subscription, $period, $taxFor),
                // Phase F2: the usage of its periods ended by its billing day.
                ...$this->usage->rows($workspace, $subscription, $period, $today, $taxFor),
            ];

            foreach ($own as $row) {
                $rows[]    = Arr::except($row, ['customer_subscription_line_id', 'customer_subscription_charge']);
                $billing[] = $period->id;
                $billed[]  = $row['customer_subscription_line_id'] ?? null;
                $charges[] = $row['customer_subscription_charge'] ?? null;
            }
        }

        if ($rows === []) {
            return null;
        }

        $rate = $this->exchangeRates->rateOn($workspace, $first->currency, $today)
            ?? throw new SubscriptionInvoiceRefused("There is no exchange rate for {$first->currency} on {$this->day($workspace, $today)}. Add it in Settings → Currencies, and the invoice is made on the schedule's next run.");

        $settings = $this->salesSettings->forWorkspace($workspace);
        $terms    = $this->termsOf($workspace, $first);
        $header   = [
            'type'               => DocumentType::Invoice,
            'status'             => SalesDocumentStatus::Draft,
            'contact_id'         => $first->contact_id,
            'location_id'        => $first->location_id,
            'document_date'      => $today,
            'due_date'           => CarbonImmutable::parse($today)->addDays($terms)->toDateString(),
            'payment_terms'      => $terms,
            'currency'           => $first->currency,
            'exchange_rate'      => $rate,
            ...$this->exchangeRates->originOf($workspace, $first->currency, $today, $rate),
            'price_tax_mode'     => $workspace->price_tax_mode,
            'tax_rounding'       => $workspace->tax_rounding,
            'customer_reference' => $first->customer_reference,
            'sales_reference'    => $this->salesReference($parts),
            'salesperson_id'     => $first->salesperson_id,
            'sales_team_id'      => $first->sales_team_id,
            'billing_address'    => $first->billing_address,
            'notes'              => $settings->notes,
            'terms'              => $settings->terms,
            'internal_notes'     => $this->madeFor($workspace, $parts),
            'created_by'         => $user?->id,
            'updated_by'         => $user?->id,
        ];

        [$totals, $lines] = $this->documents->totals($header, $this->salesLines->rows($workspace, $rows));

        $invoice = $this->salesDocuments->createMadeBy($workspace, [...$header, ...$totals], WorkspaceApps::for($workspace)->row('subscriptions')?->app_id);
        $this->salesDocuments->replaceLines($invoice, array_map(fn (array $line, int $period, ?int $billedLine, ?string $charge) => [
            ...$line, 'source_line_id' => null, 'customer_subscription_period_id' => $period, 'customer_subscription_line_id' => $billedLine, 'customer_subscription_charge' => $charge,
        ], $lines, $billing, $billed, $charges));

        return $issue ? $this->issue($workspace, $invoice, $today, $user) : $invoice;
    }

    /** What $subscription's invoices are due in: its own payment terms, else its customer's, else Settings → Sales'. */
    public function termsOf(Workspace $workspace, CustomerSubscription $subscription): int
    {
        return (int) ($subscription->payment_terms ?? $subscription->contact?->customer_payment_terms ?? $this->salesSettings->forWorkspace($workspace)->payment_terms);
    }

    /** "SUB-00001/3": the subscription's number and the period's, from 1 - its billing reference (20.12); "SUB-00001/Setup" for a trial's one-time charges. */
    public function reference(CustomerSubscription $subscription, CustomerSubscriptionPeriod $period): string
    {
        return "{$subscription->number}/{$period->label()}";
    }

    /** "04 Dec 2026 to 03 Jan 2027", in the business's own date format. */
    public function days(Workspace $workspace, CustomerSubscriptionPeriod $period): string
    {
        return $this->day($workspace, $period->starts_on->toDateString()).' to '.$this->day($workspace, $period->ends_on->toDateString());
    }

    /** Its reference: "SUB-00001", or "SUB-00001, SUB-00003" once combined - "SUB-00001 and 7 more" past the 100 characters it holds. */
    private function salesReference(array $parts): string
    {
        $numbers = array_values(array_unique(array_map(fn (array $part) => $part[0]->number, $parts)));
        $all     = implode(', ', $numbers);

        return mb_strlen($all) <= 100 ? $all : $numbers[0].' and '.(count($numbers) - 1).' more';
    }

    /** Its internal notes: what made it, and each billing period it bills by its reference and days. */
    private function madeFor(Workspace $workspace, array $parts): string
    {
        if (count($parts) === 1) {
            [$subscription, $period] = $parts[0];

            return match (true) {
                $period->isSetup()   => "Made by Subscriptions for {$subscription->number}'s one-time charges ({$this->reference($subscription, $period)}), as its trial started: {$this->days($workspace, $period)}.",
                $period->isPartial() => "Made by Subscriptions for {$subscription->number}'s days before its billing anchor ({$this->reference($subscription, $period)}), prorated: {$this->days($workspace, $period)}.",
                // Phase D2b: a change's charges invoiced at once.
                $period->isChange()  => "Made by Subscriptions for {$subscription->number}'s change ({$this->reference($subscription, $period)}), charged at once for its days: {$this->days($workspace, $period)}.",
                // Phase E2c: the rest of a period, charged as it resumed from a pause.
                $period->isResume()  => "Made by Subscriptions for {$subscription->number}'s days as it resumed ({$this->reference($subscription, $period)}), prorated: {$this->days($workspace, $period)}.",
                // Phase F2: an ended subscription's last usage.
                $period->isUsage()   => "Made by Subscriptions for {$subscription->number}'s last usage ({$this->reference($subscription, $period)}), once it ended: {$this->days($workspace, $period)}.",
                default              => "Made by Subscriptions for {$subscription->number}, billing period {$this->reference($subscription, $period)}: {$this->days($workspace, $period)}.",
            };
        }

        return 'Made by Subscriptions for '.count($parts).' billing periods, combined: '
            .implode('; ', array_map(fn (array $part) => "{$this->reference($part[0], $part[1])}: {$this->days($workspace, $part[1])}", $parts)).'.';
    }

    /** Numbered and issued, with the business, its customer and the template as they are now - as Sales issues a draft. */
    private function issue(Workspace $workspace, SalesDocument $invoice, string $today, ?User $user): SalesDocument
    {
        $this->salesDocuments->loadParties($invoice);

        $this->salesDocuments->update($invoice, [
            'number'            => $this->documentNumbers->next(
                $workspace,
                DocumentType::Invoice,
                CarbonImmutable::parse($today),
                fn (string $number) => $this->salesDocuments->numberTaken($workspace, DocumentType::Invoice, $number),
                $invoice->location_id,
            ),
            'issued_at'         => now(),
            'business_snapshot' => $this->snapshots->business($workspace, $invoice->location, $invoice->currency),
            'customer_snapshot' => $this->snapshots->customerOf($invoice),
            'template_snapshot' => $this->templates->snapshot($workspace, DocumentType::Invoice),
            'status'            => SalesDocumentStatus::Issued,
            'payment_status'    => bccomp((string) $invoice->grand_total, '0', 2) > 0 ? SalesDocument::PAYMENT_UNPAID : 'paid',
            'balance_due'       => $invoice->grand_total,
            'updated_by'        => $user?->id,
        ]);

        // Doc 21 Phase F2c: its loyalty points, pending.
        $this->loyaltySales->issued($invoice);

        return $invoice;
    }

    /**
     * The invoice's lines as SalesLines takes them - its lines, then its
     * add-ons, in their order - each with whether the subscription's
     * discount applies to it (discountable, taken off before SalesLines).
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, Closure $taxFor, bool $kept = false): array
    {
        $rows  = [];
        $when  = "{$this->reference($subscription, $period)}: {$this->days($workspace, $period)}";
        $first = $this->billsOnce($subscription, $period);

        foreach ($subscription->lines->concat($subscription->addons) as $line) {
            $once = $line->billing_model === CustomerPlan::ONE_TIME;

            // A one-time line on its first invoice alone; a trial's setup, or its partial days, bill no period in full; metered usage is billed by its usage (Phase F).
            // Phase E2c: nor one billed for its days not paused (kept()).
            $skip = match (true) {
                $once                                          => ! $first,
                ! $period->isPeriod() || $kept                 => true,
                $line->billing_model === CustomerPlan::METERED => true,
                default                                        => false,
            };

            if ($skip) {
                continue;
            }

            foreach ($this->pricing->portions($line->billing_model, (string) $line->quantity, (string) $line->unit_price, $line->tiers ?? []) as $part) {
                $rows[] = [
                    'item_id'      => $line->item_id,
                    'name'         => $line->item?->name ?? $line->description ?? $subscription->number,
                    'description'  => implode("\n", array_filter([$line->description, $this->tierWords($line, $part), $this->kindWords($line), $once ? "{$subscription->number}: once" : $when])),
                    'quantity'     => $part['quantity'],
                    'unit'         => $part['flat_fee'] ? null : $line->item?->unit,
                    'unit_price'   => $part['unit_price'],
                    'tax_rate_id'  => $line->item ? $taxFor($line->item) : null,
                    'discountable' => $line->discountable && ! $once,
                    'customer_subscription_line_id' => $line->id,
                    // Phase E1: what it bills - its period, or a one-time charge.
                    'customer_subscription_charge'  => $once ? 'once' : 'period',
                ];
            }
        }

        return $rows;
    }

    /**
     * Phase D2a: its partial days prorated, on $period's invoice when it
     * bills them - their own, or its first period's where they are added to
     * it - each recurring line on a line of its own, saying its days, its
     * discount off them as their own. None for any other.
     *
     * @return list<array<string, mixed>>
     */
    private function prorated(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, Closure $taxFor): array
    {
        $bills = $period->isPartial() || ($period->isPeriod() && $period->sequence === 0 && $this->proration->billsWithFirst($subscription));
        $days  = $bills ? $this->proration->partial($subscription) : null;

        if ($days === null) {
            return [];
        }

        return $this->proratedRows($workspace, $subscription, $days, "{$subscription->number}: prorated, {$this->day($workspace, $days['starts_on'])} to {$this->day($workspace, $days['ends_on'])}", 'partial', $taxFor);
    }

    /**
     * Phase E2c: billed in arrears, $period's recurring lines for its days
     * not paused ($kept: CustomerSubscriptionProration::keptDays()), each on a
     * line of its own saying its days and those paused - billing its period.
     *
     * @return list<array<string, mixed>>
     */
    private function kept(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, array $kept, Closure $taxFor): array
    {
        $paused = implode(', ', array_map(fn (array $days) => "{$this->day($workspace, $days['from'])} to {$this->day($workspace, $days['until'])}", $kept['paused']));

        return $this->proratedRows($workspace, $subscription, $kept, "{$this->reference($subscription, $period)}: {$this->days($workspace, $period)}, paused {$paused}", 'period', $taxFor);
    }

    /**
     * Phase E2c: the rest of the period a pause charged as it resumed - on
     * $period's invoice where it bills it: its own (kind resume), or, for a
     * billing period, those waiting for its next invoice, claimed by it.
     *
     * @return list<array<string, mixed>>
     */
    private function resumed(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, Closure $taxFor): array
    {
        if (! $period->isPeriod() && ! $period->isResume()) {
            return [];
        }

        return $this->subscriptions->claimPauseCharges($subscription, $period, $period->isPeriod())
            ->flatMap(fn (CustomerSubscriptionPause $pause) => $this->proratedRows(
                $workspace,
                $subscription,
                ['days' => $pause->charge_days, 'of_days' => $pause->charge_of_days],
                "{$subscription->number}/".($pause->charge_sequence + 1).": resumed, {$this->day($workspace, $pause->charge_from->toDateString())} to {$this->day($workspace, $pause->charge_until->toDateString())}",
                'resume',
                $taxFor,
            ))
            ->values()
            ->all();
    }

    /**
     * Each recurring line prorated for $days' days of its period's - a line
     * of its own saying so and $words, billing $charge - its discount off
     * them prorated alike (Phase D2a's rule).
     *
     * @param  array{days: int, of_days: int}  $days
     * @return list<array<string, mixed>>
     */
    private function proratedRows(Workspace $workspace, CustomerSubscription $subscription, array $days, string $words, string $charge, Closure $taxFor): array
    {
        $amounts = $this->proration->amounts($subscription, $days);
        $every   = lcfirst(CustomerPlan::intervalLabel($subscription->interval_count, $subscription->interval_unit));
        $rows    = [];

        foreach ($subscription->lines->concat($subscription->addons) as $line) {
            $amount = $amounts[$line->id] ?? null;

            if ($amount === null || Decimal::isZero($amount)) {
                continue;
            }

            $rows[] = [
                'item_id'      => $line->item_id,
                'name'         => $line->item?->name ?? $line->description ?? $subscription->number,
                'description'  => implode("\n", array_filter([$line->description, "{$days['days']} of {$days['of_days']} days of {$this->eachPeriod($subscription, $line)} {$every}", $words])),
                'quantity'     => '1',
                'unit'         => null,
                'unit_price'   => $amount,
                'tax_rate_id'  => $line->item ? $taxFor($line->item) : null,
                'discountable' => $line->discountable,
                'customer_subscription_line_id' => $line->id,
                'customer_subscription_charge'  => $charge,
            ];
        }

        return $this->discounted($subscription, $rows, $days);
    }

    /** "3 at USD 10.00, USD 30.00": what a prorated line comes to each period - its quantity where it is priced by it. */
    private function eachPeriod(CustomerSubscription $subscription, CustomerSubscriptionLine $line): string
    {
        $money    = fn (string $amount) => "{$subscription->currency} ".number_format((float) $amount, 2);
        $quantity = rtrim(rtrim((string) $line->quantity, '0'), '.');

        return match ($line->billing_model) {
            CustomerPlan::PER_UNIT                        => "{$quantity} at {$money((string) $line->unit_price)}, {$money((string) $line->amount)}",
            CustomerPlan::GRADUATED, CustomerPlan::VOLUME => "{$quantity} by its tiers, {$money((string) $line->amount)}",
            default                                       => $money((string) $line->amount),
        };
    }

    /**
     * Whether $period's invoice bills its one-time lines: its first invoice.
     * That is its trial's setup, where they were invoiced as its trial
     * started; else (Phase D2a) its partial days', where those are billed on
     * their own; else its first period's.
     */
    private function billsOnce(CustomerSubscription $subscription, CustomerSubscriptionPeriod $period): bool
    {
        return match (true) {
            $this->chargedAsTrialStarted($subscription) => $period->isSetup(),
            $this->proration->billsAlone($subscription) => $period->isPartial(),
            default                                     => $period->isPeriod() && $period->sequence === 0,
        };
    }

    /** Phase D1: whether its one-time lines were invoiced as its trial started, on an invoice of their own. */
    private function chargedAsTrialStarted(CustomerSubscription $subscription): bool
    {
        return $subscription->trial_started_at !== null && $subscription->trial_charges === CustomerPlan::TRIAL_CHARGES_START;
    }

    /** Phase D1: what a one-time line is - "Setup fee" - none for any other, or for a charge of no named kind. */
    private function kindWords(CustomerSubscriptionLine $line): ?string
    {
        return $line->billing_model === CustomerPlan::ONE_TIME && $line->charge_kind !== 'other' ? (CustomerPlanLine::CHARGE_KINDS[$line->charge_kind] ?? null) : null;
    }

    /**
     * $rows with the subscription's discount off those that take it: its
     * percentage of what they come to, or its amount (never more) - for
     * $partial's days, prorated alike (Phase D2a) - shared over them by what
     * each comes to, to the cent.
     */
    private function discounted(CustomerSubscription $subscription, array $rows, ?array $partial = null): array
    {
        $taking = array_keys(array_filter($rows, fn (array $row) => $row['discountable']));
        $each   = array_map(fn (int $key) => Decimal::round(bcmul($rows[$key]['quantity'], $rows[$key]['unit_price'], 6)), $taking);
        $base   = Decimal::sum($each);
        $off    = $this->proration->off($subscription, $base, $partial);

        if (! Decimal::isZero($off)) {
            foreach (Decimal::shares($off, $each) as $at => $share) {
                if (! Decimal::isZero($share)) {
                    $rows[$taking[$at]] = [...$rows[$taking[$at]], 'discount_type' => 'amount', 'discount_value' => $share];
                }
            }
        }

        return array_map(fn (array $row) => array_diff_key($row, ['discountable' => true]), $rows);
    }

    /** A tiered line's portion in words, as its plan shows its tiers: "Over 10, up to 20", "Flat fee, over 20". None for any other line. */
    private function tierWords(CustomerSubscriptionLine $line, array $part): ?string
    {
        if ($part['tier'] === null) {
            return null;
        }

        $tiers  = array_values($line->tiers ?? []);
        $at     = $part['tier'];
        $plain  = fn (?string $number) => $number === null ? null : (str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number);
        $before = $at > 0 ? $plain((string) ($tiers[$at - 1]['up_to'] ?? '')) : null;
        $upTo   = $plain(isset($tiers[$at]['up_to']) ? (string) $tiers[$at]['up_to'] : null);
        $range  = match (true) {
            $upTo === null && $before === null => 'any quantity',
            $upTo === null                     => "over {$before}",
            $before === null                   => "up to {$upTo}",
            default                            => "over {$before}, up to {$upTo}",
        };

        return $part['flat_fee'] ? "Flat fee, {$range}" : ucfirst($range);
    }

    /** What gives the tax rate a line of an item takes for $contact on $date (PosPricing's and the Sales form's rule). */
    private function taxFor(Workspace $workspace, ?Contact $contact, string $date): Closure
    {
        if (! $workspace->usesTaxes()) {
            return fn (Item $item) => null;
        }

        $treatment = $contact?->salesTaxTreatment();

        if ($treatment) {
            $id = $this->taxRates->forSalesWithTreatment($workspace, $treatment, $date)?->id;

            return fn (Item $item) => $id;
        }

        $usable  = $this->taxRates->getFor($workspace)
            ->filter(fn (TaxRate $rate) => $rate->is_active && $rate->for_sales && $rate->effective_from <= $date && (! $rate->effective_to || $rate->effective_to >= $date))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $default = $this->taxRates->defaultFor($workspace, TaxRate::SALES);
        $none    = $default && in_array((int) $default->id, $usable, true) ? (int) $default->id : null;

        return fn (Item $item) => $item->sales_tax_id !== null && in_array((int) $item->sales_tax_id, $usable, true) ? (int) $item->sales_tax_id : $none;
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
