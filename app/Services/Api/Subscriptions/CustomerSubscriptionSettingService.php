<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Shared\ActivityLogService;
use App\Support\SettingChanges;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Settings → Customer Subscriptions (Doc 20 section 20.33 - Phases A1, B1
 * and C1): the prefix of the subscriptions' numbers (in capitals), what a
 * new plan starts with - its billing interval and timing - how a new
 * subscription's invoices are made, what a missed period's invoice is made
 * as (20.12's catch-up rule), and whether a customer's subscriptions billed
 * the same day share one invoice (20.14). Phase D1: days of trial-ending
 * notice. Phase D2a: a new plan's proration policy (20.17). Phase E3a:
 * whether a plan change needs the customer's confirmation. Phase E4a: how
 * many days ahead a price change is told at least. Phase E4b: how many
 * days before a renewal its customer is reminded, and whether a renewal by
 * hand needs the customer's confirmation. Settings never
 * saved read as their defaults. Each save is logged with what it changed.
 */
class CustomerSubscriptionSettingService
{
    /** What the settings form saves. */
    private const SAVED = ['subscription_prefix', 'default_interval_count', 'default_interval_unit', 'default_timing', 'default_invoice_method', 'missed_invoices', 'consolidate_invoices', 'trial_notice_days', 'default_proration', 'plan_change_confirmation', 'price_change_notice_days', 'renewal_notice_days', 'renewal_confirmation', 'reminder_days', 'suspend_after_days', 'cancel_after_days', 'portal_price_answers', 'portal_renewals', 'portal_cancellations'];

    public function __construct(
        protected CustomerSubscriptionSettingRepository $settings,
    ) {}

    public function show(Workspace $workspace): CustomerSubscriptionSetting
    {
        return $this->settings->forWorkspace($workspace);
    }

    /** $data is validated (see SaveCustomerSubscriptionSettingsRequest). */
    public function save(Workspace $workspace, array $data): CustomerSubscriptionSetting
    {
        $fields                        = Arr::only($data, self::SAVED);
        $fields['subscription_prefix'] = Str::upper(trim($fields['subscription_prefix']));

        // Phase G2a: kept as "1,7,14", in order.
        if (array_key_exists('reminder_days', $fields)) {
            $fields['reminder_days'] = collect($fields['reminder_days'])->map(fn ($day) => (int) $day)->unique()->sort()->implode(',');
        }

        // What they read as before: as saved, or - never saved - their defaults, which a first save's changes are from.
        $before = $this->settings->forWorkspace($workspace)->only(self::SAVED);

        $this->checkRules([...$before, ...$fields]);

        $settings = $this->settings->save($workspace, $fields);

        ActivityLogService::record('updated', 'Updated the Customer Subscriptions settings', $workspace, ['source' => 'api', 'changes' => SettingChanges::between($before, $settings->only(self::SAVED))]);

        return $settings;
    }

    /**
     * Phase J5b: how the billing periods missed while Subscriptions was off
     * are invoiced - chosen in its Turn on dialog, its settings page being
     * off with it - saved and logged as the settings form's save is, when it
     * changes.
     */
    public function catchUpAs(Workspace $workspace, string $rule): void
    {
        $before = $this->settings->forWorkspace($workspace)->only(['missed_invoices']);

        if ($before['missed_invoices'] === $rule) {
            return;
        }

        $settings = $this->settings->save($workspace, ['missed_invoices' => $rule]);

        ActivityLogService::record('updated', 'Updated the Customer Subscriptions settings', $workspace, ['source' => 'api', 'changes' => SettingChanges::between($before, $settings->only(['missed_invoices']))]);
    }

    /** Phase G2b: cancelled after more days than it is suspended after, as they read once saved - either may be never. */
    private function checkRules(array $after): void
    {
        $suspend = $after['suspend_after_days'] ?? null;
        $cancel  = $after['cancel_after_days'] ?? null;

        if ($suspend !== null && $cancel !== null && (int) $cancel <= (int) $suspend) {
            throw ValidationException::withMessages(['cancel_after_days' => 'Cancel after more days than it is suspended after - or never suspend it.']);
        }
    }
}
