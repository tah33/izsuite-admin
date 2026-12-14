<?php

namespace App\Services\Api\Transfer;

use App\Http\Requests\Api\Subscriptions\RecordCustomerUsageRequest;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerUsageMetricRepository;
use App\Repositories\User\CustomerUsageRecordRepository;
use App\Repositories\User\UserRepository;
use App\Services\Api\Subscriptions\CustomerUsagePeriods;
use App\Services\Api\Subscriptions\CustomerUsageRecords;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Authors;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Usage imported from CSV (Doc 20 section 20.23 - Phase F3): a row for each
 * usage of a metric a subscription meters - the metric's code, the
 * subscription's number, the day, how much and, where given, a reference.
 *
 * - Read and checked as whoever started the import (Authors::as()): a
 *   subscription at their locations, then every check Record Usage makes
 *   (CustomerUsageRecords::problems()) - a metric it meters, a day its usage
 *   counts for and not billed, a reference its own.
 * - Added as they would record it: approved at once where they may approve
 *   usage, else waiting for approval. The import logs once.
 * - A possible duplicate: usage that counts, or another row of the file, of
 *   the same subscription, metric, day and quantity. A reference appears
 *   once in a file for a subscription's metric.
 * - Only imported: the Usage page is its list.
 */
class CustomerUsageTransfer implements Transfer
{
    use ReadsCells;

    /** The API's fields, as an import's are keyed. */
    private const FIELDS = ['usage_metric_id' => 'metric', 'subscription_id' => 'subscription'];

    /** Days as a file may write them, besides the business's own way. */
    private const DAYS = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd M Y', 'j M Y', 'd F Y', 'j F Y', 'Y/m/d'];

    /** @var array<string, CustomerSubscription|null> by business, user and number, as read */
    private array $subscriptionsRead = [];

    /** @var array<string, CustomerUsageMetric|null> by business and code, as read */
    private array $metricsRead = [];

    /** @var array<int, User> by id, as read */
    private array $importers = [];

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerUsageMetricRepository $metrics,
        protected CustomerUsageRecordRepository $records,
        protected UserRepository $users,
        protected CustomerUsageRecords $usage,
        protected WorkspaceAccess $access,
    ) {}

    public function plural(): string
    {
        return 'usage records';
    }

    public function fields(Workspace $workspace): array
    {
        return [
            'metric'       => $this->field('Metric Code', true, 'The code of the usage metric, such as CALLS.', ['metric', 'code', 'usage metric']),
            'subscription' => $this->field('Subscription Number', true, 'Such as SUB-00001: one at your locations.', ['subscription', 'subscription no']),
            'used_on'      => $this->field('Day', true, 'The day it was used: 2026-12-31, or as the business writes a day.', ['date', 'used on', 'usage date']),
            'quantity'     => $this->field('Quantity', true, 'How much was used: more than 0, to 3 decimal places.', ['qty', 'usage']),
            'reference'    => $this->field('Reference', hint: 'The log or meter reading it came from - its own among the subscription\'s usage of that metric.', aliases: ['ref', 'reference number']),
        ];
    }

    public function example(): array
    {
        return ['metric' => 'CALLS', 'subscription' => 'SUB-00001', 'used_on' => now()->toDateString(), 'quantity' => '1250', 'reference' => 'LOG-0001'];
    }

    public function payload(Workspace $workspace, array $cells): array
    {
        $errors   = [];
        $code     = $this->text($cells, 'metric');
        $number   = $this->text($cells, 'subscription');
        $typed    = $this->text($cells, 'used_on');
        $quantity = $this->amount($this->text($cells, 'quantity'));
        $metric   = $code === null ? null : $this->metricFor($workspace, $code);
        $owner    = $number === null ? null : $this->subscriptionFor($workspace, $number);
        $day      = $typed === null ? null : $this->day($workspace, $typed);
        $exact    = $this->exact($quantity);

        $errors['metric'] = match (true) {
            $code === null   => 'Write the code of the usage metric.',
            $metric === null => "No usage metric has the code \"{$code}\".",
            default          => null,
        };
        $errors['subscription'] = match (true) {
            $number === null => 'Write the subscription\'s number.',
            $owner === null  => "No subscription at your locations has the number \"{$number}\".",
            default          => null,
        };
        $errors['used_on'] = $typed !== null && $day === null ? "\"{$typed}\" is not a day this can read: write it as 2026-12-31." : null;

        return [[
            // What the check shows of the row: whose usage, of what - and how much, on which day.
            'name'            => implode(' · ', array_filter([$owner->number ?? $number, $metric->name ?? $code])),
            'usage'           => $day !== null && $exact !== null ? CustomerUsagePeriods::quantityWords($exact).' on '.$this->dayWords($workspace, $day) : null,
            'subscription_id' => $owner?->id,
            'usage_metric_id' => $metric?->id,
            'used_on'         => $day ?? $typed,
            'quantity'        => $quantity,
            'reference'       => $this->text($cells, 'reference'),
        ], array_filter($errors)];
    }

    public function errors(Workspace $workspace, array $payload): array
    {
        $errors = $this->keyed($this->formErrors(RecordCustomerUsageRequest::class, $payload));

        if ($errors !== [] || $payload['subscription_id'] === null || $payload['usage_metric_id'] === null) {
            return $errors;
        }

        return $this->keyed($this->usage->problems($workspace, $this->importer(), $payload));
    }

    public function keys(array $payload): array
    {
        if ($payload['subscription_id'] === null || $payload['usage_metric_id'] === null) {
            return ['duplicates' => [], 'unique' => []];
        }

        $of    = "{$payload['subscription_id']}:{$payload['usage_metric_id']}";
        $exact = $this->exact($payload['quantity']);

        return [
            'duplicates' => $exact === null ? [] : ["usage:{$of}:{$payload['used_on']}:{$exact}"],
            'unique'     => $payload['reference'] === null ? [] : ['reference' => "reference:{$of}:".mb_strtolower($payload['reference'])],
        ];
    }

    public function duplicatesOf(Workspace $workspace, array $payload): array
    {
        $exact = $this->exact($payload['quantity']);

        if ($exact === null || $payload['subscription_id'] === null || $payload['usage_metric_id'] === null) {
            return [];
        }

        return $this->records->sameAs($workspace, (int) $payload['subscription_id'], (int) $payload['usage_metric_id'], $payload['used_on'], $exact)
            ->map(fn (CustomerUsageRecord $record) => [
                'id'         => $record->id,
                'number'     => "{$record->subscription->number}/{$record->number}",
                'name'       => "{$record->metric->name}, ".CustomerUsagePeriods::quantityWords((string) $record->quantity).' on '.$this->dayWords($workspace, $record->used_on->toDateString()),
                'matched_on' => ['usage'],
            ])
            ->all();
    }

    public function create(Workspace $workspace, array $payload): Model
    {
        return $this->usage->import($workspace, $this->importer(), $payload);
    }

    /** Whoever started the import: its rows are read, checked and added as theirs (ImportService runs them as them). */
    private function importer(): User
    {
        $id = (int) Authors::current();

        return $this->importers[$id] ??= ($this->users->findById($id) ?? throw new RuntimeException('Usage is imported as whoever started the import.'));
    }

    /** $quantity to its third place ("1250.000") where it is a plain number - for comparing and showing it; else null, for the form to name. */
    private function exact(?string $quantity): ?string
    {
        return $quantity !== null && preg_match('/^\+?(\d+\.?\d*|\.\d+)$/', $quantity) === 1 ? bcadd($quantity, '0', 3) : null;
    }

    /** The subscription numbered $number at the importer's locations - its id and number - as read once. */
    private function subscriptionFor(Workspace $workspace, string $number): ?CustomerSubscription
    {
        $user = $this->importer();
        $key  = "{$workspace->id}:{$user->id}:".mb_strtolower($number);

        if (! array_key_exists($key, $this->subscriptionsRead)) {
            $this->subscriptionsRead[$key] = $this->subscriptions->numberedFor($workspace, $number, $this->access->locationsOf($user, $workspace));
        }

        return $this->subscriptionsRead[$key];
    }

    /** The business's metric coded $code, as read once. */
    private function metricFor(Workspace $workspace, string $code): ?CustomerUsageMetric
    {
        $key = "{$workspace->id}:".mb_strtoupper($code);

        if (! array_key_exists($key, $this->metricsRead)) {
            $this->metricsRead[$key] = $this->metrics->findByCode($workspace, $code);
        }

        return $this->metricsRead[$key];
    }

    /**
     * $typed as a day ("2026-12-31"): written so, as the business writes one,
     * or another usual way - its day and month with or without a nought
     * ("1/2/2027"). None: it is not one, nor a day that is (31/02/2027).
     */
    private function day(Workspace $workspace, string $typed): ?string
    {
        foreach (array_unique(['Y-m-d', $workspace->date_format ?: 'd M Y', ...self::DAYS]) as $format) {
            foreach (array_unique([$format, strtr($format, ['d' => 'j', 'm' => 'n'])]) as $written) {
                $day = DateTimeImmutable::createFromFormat('!'.$written, $typed);

                if ($day !== false && strcasecmp($day->format($written), $typed) === 0) {
                    return $day->format('Y-m-d');
                }
            }
        }

        return null;
    }

    private function dayWords(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }

    /** $errors keyed by the import's fields: the metric's and the subscription's as the file names them. */
    private function keyed(array $errors): array
    {
        $keyed = [];

        foreach ($errors as $key => $message) {
            $keyed[self::FIELDS[$key] ?? $key] ??= $message;
        }

        return $keyed;
    }

    /** @return array{label: string, required: bool, aliases: list<string>, hint: ?string} */
    private function field(string $label, bool $required = false, ?string $hint = null, array $aliases = []): array
    {
        return ['label' => $label, 'required' => $required, 'aliases' => $aliases, 'hint' => $hint];
    }
}
