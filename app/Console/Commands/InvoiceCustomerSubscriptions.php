<?php

namespace App\Console\Commands;

use App\Services\Api\Subscriptions\CustomerSubscriptionBilling;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Makes the recurring invoices of businesses' customer subscriptions whose
 * day has come (Doc 20 section 20.13 - Phase C1), each business by its own
 * today, missed periods too. Scheduled hourly, so each business is seen soon
 * after its own midnight; a period is invoiced once, however often it runs
 * (CustomerSubscriptionBilling). Not izSuite's own package billing, which
 * subscriptions:advance runs.
 */
class InvoiceCustomerSubscriptions extends Command
{
    protected $signature   = 'customer-subscriptions:invoice';

    protected $description = 'Make the recurring invoices of customer subscriptions whose billing day has come';

    public function handle(CustomerSubscriptionBilling $billing): int
    {
        $billed = $billing->run();

        $this->info('Billed '.$billed.' '.Str::plural('period', $billed).'.');

        return self::SUCCESS;
    }
}
