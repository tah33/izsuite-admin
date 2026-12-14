<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerUsageMetric;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerUsageMetricRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Usage metrics (Doc 20 sections 20.23 and 20.33 - Phase A2), kept in
 * Settings → Customer Subscriptions: what a plan's metered lines measure,
 * each with a code unique in the business (in capitals), a name and its
 * unit. Made inactive, a metric is put on no new line; one a plan's line has
 * is never deleted. Each is logged.
 */
class CustomerUsageMetricService
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerUsageMetricRepository $metrics,
    ) {}

    public function list(Workspace $workspace): Collection
    {
        return $this->metrics->listFor($workspace);
    }

    /** $data is validated (see SaveCustomerUsageMetricRequest). */
    public function create(Workspace $workspace, array $data): CustomerUsageMetric
    {
        $fields = $this->fields($data);

        $this->checkCode($workspace, $fields['code']);

        $metric = $this->metrics->create($workspace, $fields);

        ActivityLogService::record('created', "Added usage metric {$this->named($metric)}", $metric, ['source' => 'api']);

        return $this->metrics->withUse($metric);
    }

    /** $data is validated (see SaveCustomerUsageMetricRequest). */
    public function update(Workspace $workspace, int $id, array $data): CustomerUsageMetric
    {
        $metric = $this->find($workspace, $id);
        $fields = $this->fields($data);

        $this->checkCode($workspace, $fields['code'], $metric->id);

        $this->metrics->update($metric, $fields);

        ActivityLogService::record('updated', "Updated usage metric {$this->named($metric)}".($metric->wasChanged('is_active') ? ($metric->is_active ? ', now active' : ', now inactive') : ''), $metric, ['source' => 'api']);

        return $this->metrics->withUse($metric);
    }

    /** Only one no plan's line meters by: one that does is made inactive instead. */
    public function delete(Workspace $workspace, int $id): void
    {
        $metric = $this->find($workspace, $id);

        if ($this->metrics->inUse($metric)) {
            $this->refuse("A plan meters {$metric->name}, so it is kept. Make it inactive instead.");
        }

        // Doc 20 Phase B1: a subscription keeps its plan version's metric after the plan has moved on.
        if ($this->metrics->onSubscriptions($metric)) {
            $this->refuse("A subscription meters {$metric->name}, so it is kept. Make it inactive instead.");
        }

        // Phase F1: nor one whose usage is recorded - an add-on metering it let go since.
        if ($this->metrics->hasUsage($metric)) {
            $this->refuse("Usage of {$metric->name} is recorded, so it is kept. Make it inactive instead.");
        }

        $this->metrics->delete($metric);

        ActivityLogService::record('deleted', "Deleted usage metric {$this->named($metric)}", $metric, ['source' => 'api']);
    }

    private function find(Workspace $workspace, int $id): CustomerUsageMetric
    {
        return $this->metrics->findFor($workspace, $id) ?? abort(404, 'Usage metric not found.');
    }

    /** Trimmed, its code in capitals; active unless said otherwise. */
    private function fields(array $data): array
    {
        return [
            'code'      => Str::upper(trim($data['code'])),
            'name'      => trim($data['name']),
            'unit'      => trim($data['unit']),
            'is_active' => (bool) Arr::get($data, 'is_active', true),
        ];
    }

    private function checkCode(Workspace $workspace, string $code, ?int $except = null): void
    {
        if ($this->metrics->codeTaken($workspace, $code, $except)) {
            throw ValidationException::withMessages(['code' => 'Another usage metric has this code.']);
        }
    }

    /** "API Calls" (API-CALLS), for the Activity Log. */
    private function named(CustomerUsageMetric $metric): string
    {
        return "\"{$metric->name}\" ({$metric->code})";
    }
}
