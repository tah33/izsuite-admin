<?php

namespace App\Services\Api\Marketing\Concerns;

use App\Models\User\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * New customers among the purchases campaign e-mails brought (Doc 21 section
 * 21.17), as a campaign's results (Phase D2a) and Marketing's reports (Phase
 * J1) count them. For a service with a MarketingAttributionRepository as
 * $attribution.
 */
trait CountsNewCustomers
{
    /**
     * How many of the people invoiced ($invoiced) had their first sale from
     * the campaign: no invoice issued before to them - the recipient's contact
     * or the one their order made.
     */
    protected function countNewCustomers(Workspace $workspace, Collection $invoiced): int
    {
        $contacts = fn (Collection $purchases) => $purchases->flatMap(fn (array $purchase) => [$purchase['person'], data_get($purchase, 'invoice.contact_id')])->filter()->map(fn ($id) => (int) $id)->unique();
        $first    = $this->attribution->firstSales($workspace->id, $contacts($invoiced)->values()->all());

        return $invoiced->groupBy(fn (array $purchase) => (int) ($purchase['person'] ?? data_get($purchase, 'invoice.contact_id')))
            ->filter(function (Collection $purchases) use ($contacts, $first) {
                $earliest = $contacts($purchases)->map(fn (int $id) => isset($first[$id]) ? Carbon::parse($first[$id]) : null)->filter()->min();

                return $earliest && $earliest->gte($purchases->min(fn (array $purchase) => data_get($purchase, 'invoice.issued_at')));
            })->count();
    }
}
