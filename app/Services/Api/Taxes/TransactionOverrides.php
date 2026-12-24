<?php

namespace App\Services\Api\Taxes;

use App\Models\User\Contact;
use App\Models\User\TaxRate;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\ExpenseCategoryRepository;
use App\Repositories\User\ItemRepository;
use App\Repositories\User\TaxRateRepository;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Shared\WorkspaceAccess;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * What a sale, a purchase or an expense may change about its own exchange
 * rate and taxes (Doc 11 sections 7 and 11). It starts with the business's
 * rate for its currency on its date, and each line with the tax section 11's
 * order gives it: the contact's own tax treatment's, else the item's or the
 * expense category's, else the business's default, else none. Another rate
 * needs "Change Exchange Rates", another tax "Change Taxes on Lines" - unless
 * the document, or the one it was made from, already had it. In a currency
 * the business has no rate for on that date, the rate typed is the first one,
 * so it changes nothing.
 */
class TransactionOverrides
{
    public const RATE = 'transactions.rate';

    public const TAX = 'transactions.tax';

    public function __construct(
        protected WorkspaceAccess $access,
        protected ExchangeRateService $exchangeRates,
        protected TaxRateRepository $taxRates,
        protected ContactRepository $contacts,
        protected ItemRepository $items,
        protected ExpenseCategoryRepository $categories,
    ) {}

    public function mayChangeRates(): bool
    {
        return $this->access->can(self::RATE);
    }

    public function mayChangeTaxes(): bool
    {
        return $this->access->can(self::TAX);
    }

    /**
     * Refuses (a validation error on the field) a rate or a tax the signed-in
     * user may not set. $side: TaxRate::SALES, PURCHASES or EXPENSES. $header:
     * the document's contact_id, document_date, currency and exchange_rate;
     * $rows: its lines, each with its tax_rate_id and its item_id or
     * expense_category_id. $kept: the document as it was, and the one it was
     * made from.
     *
     * @param  list<Model|null>  $kept
     */
    public function check(Workspace $workspace, string $side, array $header, array $rows, array $kept = []): void
    {
        $kept = array_values(array_filter($kept));

        $this->checkRate($workspace, $header, $kept);
        $this->checkTaxes($workspace, $side, $header, $rows, $kept);
    }

    /** @param  list<Model>  $kept */
    private function checkRate(Workspace $workspace, array $header, array $kept): void
    {
        $currency = $header['currency'];

        if ($currency === $workspace->base_currency || $this->mayChangeRates()) {
            return;
        }

        $given = (string) $header['exchange_rate'];
        $own   = $this->exchangeRates->rateOn($workspace, $currency, $header['document_date']);
        $had   = array_map(fn (Model $document) => (string) $document->exchange_rate, array_filter($kept, fn (Model $document) => $document->currency === $currency));

        foreach ([$own ?? $given, ...$had] as $allowed) {
            if (bccomp((string) $allowed, $given, 8) === 0) {
                return;
            }
        }

        $rate = rtrim(rtrim((string) $own, '0'), '.');

        throw ValidationException::withMessages([
            'exchange_rate' => "Your business's rate for {$currency} on this date is {$rate}. Only someone who may change exchange rates sets another one.",
        ]);
    }

    /** @param  list<Model>  $kept */
    private function checkTaxes(Workspace $workspace, string $side, array $header, array $rows, array $kept): void
    {
        if (! $workspace->usesTaxes() || $this->mayChangeTaxes()) {
            return;
        }

        $of    = $side === TaxRate::EXPENSES ? 'expense_category_id' : 'item_id';
        $had   = collect($kept)->flatMap(fn (Model $document) => $document->lines)->map(fn (Model $line) => (int) $line->{$of}.':'.(int) $line->tax_rate_id)->all();
        $start = $this->startingTax($workspace, $side, $header, array_filter(array_column($rows, $of)));

        foreach (array_values($rows) as $index => $row) {
            $about = (int) ($row[$of] ?? 0);
            $tax   = (int) ($row['tax_rate_id'] ?? 0);

            // A deposit's deduction takes the deposit's own tax, and a gift card never has one.
            if (! empty($row['deposit_invoice_id']) || ! empty($row['gift_card']) || in_array("{$about}:{$tax}", $had, true)) {
                continue;
            }

            $expected = $start($about);

            if ($tax !== (int) $expected?->id) {
                throw ValidationException::withMessages([
                    "lines.{$index}.tax_rate_id" => 'This line takes '.($expected->name ?? 'no tax').'. Only someone who may change taxes on lines chooses another one.',
                ]);
            }
        }
    }

    /**
     * What gives the tax a line of an item or an expense category starts with,
     * for the document's contact on its date ($header's contact_id and
     * document_date). $ids: the items or categories it will be asked about.
     *
     * @return Closure(int): ?TaxRate
     */
    public function startingTax(Workspace $workspace, string $side, array $header, array $ids): Closure
    {
        $date      = $header['document_date'];
        $contact   = empty($header['contact_id']) ? null : $this->contacts->findFor($workspace, (int) $header['contact_id']);
        $treatment = $side === TaxRate::SALES ? $contact?->salesTaxTreatment() : $contact?->purchaseTaxTreatment();

        if ($treatment) {
            $rate = match ($side) {
                TaxRate::SALES     => $this->taxRates->forSalesWithTreatment($workspace, $treatment, $date),
                TaxRate::PURCHASES => $this->taxRates->forPurchasesWithTreatment($workspace, $treatment, $date),
                default            => $this->taxRates->forExpensesWithTreatment($workspace, $treatment, $date),
            };

            return fn (int $id) => $rate;
        }

        $usable  = $this->taxRates->getFor($workspace)->filter(fn (TaxRate $rate) => $this->usable($rate, $side, $date))->keyBy('id');
        $default = $usable->get($this->taxRates->defaultFor($workspace, $side)?->id ?? 0);
        $own     = $side === TaxRate::EXPENSES
            ? $this->categories->findManyFor($workspace, $ids)->pluck('tax_rate_id', 'id')
            : $this->items->findManyInWorkspace($workspace->id, $ids)->pluck($side === TaxRate::SALES ? 'sales_tax_id' : 'purchase_tax_id', 'id');

        return fn (int $id) => $usable->get($own->get($id) ?? 0) ?? $default;
    }

    /** Whether a document on $date can take $rate: active, for its side, and in effect. */
    private function usable(TaxRate $rate, string $side, string $date): bool
    {
        return $rate->{"for_{$side}"} && $rate->inEffectOn($date);
    }
}
