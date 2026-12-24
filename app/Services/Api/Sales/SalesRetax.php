<?php

namespace App\Services\Api\Sales;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\SalesDocument;
use App\Models\User\TaxRate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Api\Loyalty\LoyaltyCouponSales;
use App\Services\Api\Loyalty\LoyaltyPointSales;
use App\Services\Api\Taxes\LapsedTaxes;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\EditConflicts;
use Illuminate\Support\Facades\DB;

/**
 * A sales document whose tax is no longer in effect on its date (Doc 11
 * section 10, see LapsedTaxes): SalesDocumentFlow does not number one -
 * check() - until retax() has recalculated it at the taxes in effect now.
 * Its lines stay who they are, its coupon and points are taken again on what
 * it comes to, and a quotation sent before becomes a new revision.
 */
class SalesRetax
{
    use RefusesConflicts;

    public function __construct(
        protected SalesDocumentRepository $salesDocumentRepository,
        protected SalesDocumentService $salesDocumentService,
        protected SalesDocumentRules $salesDocumentRules,
        protected SalesSnapshots $salesSnapshots,
        protected SalesLines $salesLines,
        protected LapsedTaxes $lapsedTaxes,
        protected LoyaltyCouponSales $loyaltyCouponSales,
        protected LoyaltyPointSales $loyaltyPointSales,
    ) {}

    /** Refuses $document while one of its taxes is not in effect, saying what it comes to recalculated. */
    public function check(Workspace $workspace, SalesDocument $document): void
    {
        if ($retaxed = $this->retaxed($workspace, $document)) {
            $this->lapsedTaxes->ask($workspace, $document, $retaxed);
        }
    }

    public function retax(Workspace $workspace, DocumentType $type, int $id, User $user): SalesDocument
    {
        $document = $this->salesDocumentService->find($workspace, $type, $id);

        EditConflicts::ensureUnchanged($document, 'this document');

        if (! $this->salesDocumentRules->allows($document, 'edit', $this->salesDocumentService->today($workspace))) {
            $this->refuse('Only a document that can still be changed has its tax recalculated.');
        }

        // Its taxes are all in effect: nothing to recalculate.
        if (! $retaxed = $this->retaxed($workspace, $document)) {
            return $this->salesDocumentRepository->loadShown($document);
        }

        [$totals, $rows, $coupon, $points] = $retaxed['calculated'];
        $this->loyaltyCouponSales->refuseIf($coupon);
        $this->loyaltyPointSales->refuseIf($points);

        $before = $this->salesSnapshots->document($document);

        DB::transaction(function () use ($document, $user, $totals, $rows, $coupon, $before) {
            $sent = $document->status === SalesDocumentStatus::Sent;

            $this->salesDocumentRepository->update($document, [...$totals, 'updated_by' => $user->id, ...($sent ? ['revision' => $document->revision + 1] : [])]);

            if ($document->type === DocumentType::Invoice) {
                $this->loyaltyCouponSales->keep($document, $coupon);
            }

            $this->salesDocumentRepository->syncLines($document, $rows);

            if ($sent) {
                $this->salesDocumentRepository->addRevision($document, $before['revision'], $before, $user->id);
            }
        });

        ActivityLogService::record('updated', 'Recalculated the tax of '.$this->salesDocumentService->describe($document).": {$this->lapsedTaxes->words($retaxed)}", $document, ['source' => 'api']);

        return $this->salesDocumentRepository->loadShown($document);
    }

    private function retaxed(Workspace $workspace, SalesDocument $document): ?array
    {
        $this->salesDocumentRepository->loadLineTaxes($document);

        return $this->lapsedTaxes->retaxed($workspace, TaxRate::SALES, $document, $this->salesLines->tax(...), function (array $rows) use ($workspace, $document) {
            $gifts = $this->salesDocumentRepository->loadLineItems($document)->lines->filter(fn ($line) => $line->item?->isGiftCard())->pluck('id')->all();

            return $this->salesDocumentService->couponTotals(
                $workspace,
                $document->only(['contact_id', 'document_date', 'currency', 'exchange_rate', 'discount_type', 'discount_value', 'price_tax_mode', 'tax_rounding', 'location_id']),
                array_map(fn (array $row) => [...$row, 'gift_card' => in_array($row['id'], $gifts, true)], $rows),
                $document->type === DocumentType::Invoice ? $this->loyaltyCouponSales->codeOf($document) : null,
                $document->type === DocumentType::Invoice ? ((int) $document->points_redeemed ?: null) : null,
            );
        });
    }
}
