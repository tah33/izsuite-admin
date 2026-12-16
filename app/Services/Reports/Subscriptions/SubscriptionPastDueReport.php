<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Past Due Subscriptions (Doc 20 section 20.35 - Phase J3a): each
 * subscription Past Due or suspended today, the longest first, opening it:
 * since when and for how many days, as its rules count them; its invoices
 * unpaid past their due day and what is left on them; the payment
 * reminders e-mailed for them; the day it was suspended; and its MRR - at
 * risk - with the rules it is held to.
 */
class SubscriptionPastDueReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base     = $workspace->base_currency;
        $today    = $this->calendar->today($workspace)->toDateString();
        $dunned   = $this->reports->dunned($workspace, $filters);
        $ids      = $dunned->map(fn (object $subscription) => (int) $subscription->id)->all();
        $values   = $this->mrr->of($workspace, $dunned);
        $since    = $this->reports->suspendedOn($workspace, $ids);
        $owed     = [];
        $amounts  = [];

        foreach ($this->reports->overdueOf($workspace, $ids, $today) as $invoice) {
            $amounts[(int) $invoice->id]                                         = $this->figures->base($invoice->balance_due, $invoice->exchange_rate);
            $owed[(int) $invoice->customer_subscription_id][(int) $invoice->id] = $amounts[(int) $invoice->id];
        }

        $sent    = $this->reports->reminders($workspace, array_keys($amounts));
        $rows    = [];
        $counted = ['past_due' => 0, 'suspended' => 0];

        foreach ($dunned as $subscription) {
            $own       = $owed[(int) $subscription->id] ?? [];
            $suspended = $subscription->dunning === CustomerSubscription::SUSPENDED;
            $from      = $this->dayOn($subscription->past_due_on);
            $counted[$suspended ? 'suspended' : 'past_due']++;
            $rows[] = [
                'number'    => $subscription->number,
                'customer'  => $subscription->contact_name ?? 'Removed',
                'standing'  => $suspended ? 'Suspended' : 'Past Due',
                'since'     => $from,
                // As the rules count them: its first day Past Due the first.
                'days'      => $from === null ? null : (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($today)) + 1,
                'invoices'  => count($own),
                'overdue'   => Decimal::sum($own),
                'reminders' => array_sum(array_map(fn (int $id) => $sent[$id] ?? 0, array_keys($own))),
                'suspended' => $suspended ? ($since[(int) $subscription->id] ?? null) : null,
                'mrr'       => $values[(int) $subscription->id],
                'link'      => "/subscriptions/{$subscription->id}",
            ];
        }

        $overdue = Decimal::sum($amounts);
        $mrr     = Decimal::sum(array_map(fn (?string $value) => $value ?? '0', $values));
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Past Due Subscriptions',
            period: 'As they stand on '.$this->day($today, $filters).$this->onPlan($filters),
            columns: [
                $this->column('number', 'Subscription'),
                $this->column('customer', 'Customer'),
                $this->column('standing', 'Standing'),
                $this->column('since', 'Past Due Since', 'date'),
                $this->column('days', 'Days Past Due', 'number'),
                $this->column('invoices', 'Overdue Invoices', 'number'),
                $this->column('overdue', 'Amount Overdue', 'money', $base),
                $this->column('reminders', 'Reminders Sent', 'number'),
                $this->column('suspended', 'Suspended On', 'date'),
                $this->column('mrr', 'MRR at Risk', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : [
                'number'    => 'Total', 'invoices' => count($amounts), 'overdue' => $overdue,
                'reminders' => array_sum(array_map(fn (int $id) => $sent[$id] ?? 0, array_keys($amounts))), 'mrr' => $mrr,
            ],
            summary: [
                ['label' => 'Past Due', 'value' => (string) $counted['past_due'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Suspended', 'value' => (string) $counted['suspended'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Amount Overdue', 'value' => $overdue, 'currency' => $base],
                ['label' => 'MRR at Risk', 'value' => $mrr, 'currency' => $base],
            ],
            notes: array_values(array_filter([
                "Each subscription Past Due or suspended today, the longest first. Past Due Since: the day after its oldest unpaid invoice's due day; Days Past Due: from that day, counted as its rules count them. Overdue Invoices and Amount Overdue: its issued invoices unpaid past their due day, what is left on them, tax included, in the base currency at each one's rate - one billing several subscriptions counted once in the total. Reminders Sent: the payment reminders e-mailed for them, by hand or by its rules.",
                $this->rules($this->settings->forWorkspace($workspace)),
                "MRR at Risk: its recurring charges now. ".self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' listed without its MRR.' : null,
            ])),
        );
    }

    /** "Its rules, in Settings → Customer Subscriptions: payment reminders 1, 7 and 14 days after an invoice's due day; ..." */
    private function rules(CustomerSubscriptionSetting $settings): string
    {
        $days      = $settings->reminderDays();
        $last      = array_pop($days);
        $reminders = $last === null ? 'no payment reminders' : 'payment reminders '.($days === [] ? '' : implode(', ', $days).' and ').$last.' '.($last === 1 && $days === [] ? 'day' : 'days')." after an invoice's due day";
        $suspend   = $settings->suspend_after_days === null ? 'never suspended for it' : "suspended after {$settings->suspend_after_days} days Past Due";
        $cancel    = $settings->cancel_after_days === null ? 'never cancelled for it' : "cancelled after {$settings->cancel_after_days}";

        return "Its rules, in Settings → Customer Subscriptions: {$reminders}; {$suspend}; {$cancel}.";
    }
}
