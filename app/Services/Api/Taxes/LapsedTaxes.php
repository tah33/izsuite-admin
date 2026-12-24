<?php

namespace App\Services\Api\Taxes;

use App\Models\User\TaxRate;
use App\Models\User\Workspace;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Documents\DocumentFormat;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * A draft's taxes that are no longer in effect on its date: the rate was
 * switched off, or ended, after the draft was saved. "Draft transactions
 * request confirmation before recalculation" (Doc 11 section 10): it is not
 * numbered while it has one, but says what its total comes to at the taxes
 * in effect now, for someone to have it recalculated.
 *
 * What takes a tax's place is the tax the same line of a new document would
 * start with (TransactionOverrides), so nobody has to be allowed to change
 * taxes for it. Where that is none, the draft is edited instead: a tax is
 * never taken off by itself. A deposit deducted keeps the deposit's own tax,
 * which was charged on it then.
 *
 * A sale, a purchase and an expense each come with how their lines keep a tax
 * ($tax) and how they are calculated ($calculate, from rows to its totals and
 * those rows with their amounts).
 */
class LapsedTaxes
{
    use RefusesConflicts;

    public function __construct(
        protected TransactionOverrides $transactionOverrides,
    ) {}

    /**
     * $record at the taxes in effect now - null when all of its own are.
     * It comes with its lines' tax rates loaded.
     *
     * @param  Closure(TaxRate): array<string, mixed>  $tax
     * @param  Closure(list<array<string, mixed>>): array  $calculate
     * @return ?array{calculated: array, was: list<string>, now: list<string>}
     */
    public function retaxed(Workspace $workspace, string $side, Model $record, Closure $tax, Closure $calculate): ?array
    {
        $lapsed = $record->lines->filter(fn (Model $line) => $line->tax_rate_id && ! $line->deposit_invoice_id && ! $line->taxRate?->inEffectOn($record->document_date));

        if ($lapsed->isEmpty()) {
            return null;
        }

        $rates = $this->inTheirPlace($workspace, $side, $record, $lapsed);
        $rows  = $record->lines->map(fn (Model $line) => [
            ...$line->only($line->getFillable()),
            'id' => $line->id,
            ...(isset($rates[$line->id]) ? $tax($rates[$line->id]) : []),
        ])->values()->all();

        return [
            'calculated' => $calculate($rows),
            'was'        => $lapsed->map(fn (Model $line) => $this->label($line->tax_name, (string) $line->tax_rate))->unique()->values()->all(),
            'now'        => collect($rates)->map(fn (TaxRate $rate) => $this->label($rate->name, (string) $rate->rate))->unique()->values()->all(),
        ];
    }

    /** Refuses to number $record as it is, saying what its total would come to (a validation error on `taxes`). */
    public function ask(Workspace $workspace, Model $record, array $retaxed): never
    {
        $format = $this->format($workspace);
        $before = (string) $record->grand_total;
        $after  = (string) $retaxed['calculated'][0]['grand_total'];
        $money  = fn (string $amount) => $format->money($amount, $record->currency);

        throw ValidationException::withMessages([
            'taxes' => $this->listed($retaxed['was']).(count($retaxed['was']) > 1 ? ' are' : ' is')." no longer in effect on {$format->date($record->document_date)}: "
                .$this->listed($retaxed['now']).(count($retaxed['now']) > 1 ? ' are' : ' is').' now. Recalculate the tax first: '
                .(bccomp($before, $after, 2) === 0 ? "the total stays {$money($before)}." : "the total goes from {$money($before)} to {$money($after)}."),
        ]);
    }

    /** What the Activity Log says of it: "VAT 15% gave way to VAT 17.5%". */
    public function words(array $retaxed): string
    {
        return $this->listed($retaxed['was']).' gave way to '.$this->listed($retaxed['now']);
    }

    /** The rate that takes each lapsed one's place, by its line. @return array<int, TaxRate> */
    private function inTheirPlace(Workspace $workspace, string $side, Model $record, Collection $lapsed): array
    {
        $about = $side === TaxRate::EXPENSES ? 'expense_category_id' : 'item_id';
        $start = $this->transactionOverrides->startingTax($workspace, $side, $record->only(['contact_id', 'document_date']), $lapsed->pluck($about)->filter()->all());
        $rates = [];

        foreach ($lapsed as $line) {
            $rates[$line->id] = $start((int) $line->{$about}) ?? $this->refuse(
                $this->label($line->tax_name, (string) $line->tax_rate).' on "'.($side === TaxRate::EXPENSES ? $line->category_name : $line->name)
                    ."\" is no longer in effect on {$this->format($workspace)->date($record->document_date)}, and no other tax takes its place. Edit it and choose its tax first.",
            );
        }

        return $rates;
    }

    /** "VAT 15%": its name, with the rate where the name leaves it out. */
    private function label(string $name, string $rate): string
    {
        return str_contains($name, '%') ? $name : $name.' '.(str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate).'%';
    }

    /** "VAT 15%", "VAT 15% and Levy 2%". @param  list<string>  $names */
    private function listed(array $names): string
    {
        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : $names[0];
    }

    private function format(Workspace $workspace): DocumentFormat
    {
        return new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
    }
}
