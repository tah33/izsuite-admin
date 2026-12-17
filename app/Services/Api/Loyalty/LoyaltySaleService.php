<?php

namespace App\Services\Api\Loyalty;

use App\Enums\SalesDocumentStatus;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltySaleRepository;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase F2d: a sale's loyalty points, read on its page - each
 * membership that earned from the invoice: what it holds of them now, what
 * still waits and the day it is due once the invoice is paid in full, and
 * what its credit notes or its voiding took back. Only the programmes the
 * user sees, by their locations, as the members' list.
 */
class LoyaltySaleService
{
    public function __construct(
        protected LoyaltySaleRepository $sales,
        protected WorkspaceAccess $access,
    ) {}

    /** Invoice $id's points, membership by membership - none for a sale that earned none. */
    public function pointsOf(Workspace $workspace, int $id): Collection
    {
        $invoice = $this->sales->invoiceFor($workspace, $id) ?? abort(404, 'Invoice not found.');
        $paid    = $invoice->status === SalesDocumentStatus::Issued && $invoice->payment_status === 'paid';
        $day     = CarbonImmutable::parse(substr((string) $invoice->document_date, 0, 10));

        return $this->sales->pointsOfSale($invoice->id, $this->access->locations())->map(function (object $row) use ($paid, $day) {
            $row->taken_back = max(0, (int) $row->given - (int) $row->held);
            // Paid in full, what waits is due once its days to return have passed; else when it is paid.
            $row->due_on     = (int) $row->waiting > 0 && $paid ? $day->addDays((int) $row->return_days)->toDateString() : null;

            return $row;
        });
    }
}
