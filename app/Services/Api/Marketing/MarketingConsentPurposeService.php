<?php

namespace App\Services\Api\Marketing;

use App\Models\User\CrmOption;
use App\Models\User\Workspace;
use App\Repositories\User\CrmOptionRepository;
use App\Services\Api\Crm\CrmSettingService;
use Illuminate\Support\Collection;

/**
 * The consent purposes, kept in Settings → Marketing, Loyalty and Engagement
 * too (Doc 21 section 21.31 - Phase A1): one list with CRM's, so a contact's
 * answers mean the same in both. Added, renamed, switched off or deleted as
 * Settings → CRM does it - logged, and kept once an answer names it.
 */
class MarketingConsentPurposeService
{
    public function __construct(
        protected CrmOptionRepository $options,
        protected CrmSettingService $crmSettings,
    ) {}

    /** @return Collection<int, CrmOption> the list, starting with izSuite's own if it never did */
    public function list(Workspace $workspace): Collection
    {
        $this->crmSettings->start($workspace);

        return $this->options->getFor($workspace)->where('kind', 'consent_purpose')->values();
    }

    /** $data is validated (see SaveConsentPurposeRequest). */
    public function add(Workspace $workspace, array $data): CrmOption
    {
        return $this->crmSettings->addOption($workspace, [...$data, 'kind' => 'consent_purpose']);
    }

    public function update(Workspace $workspace, int $id, array $data): CrmOption
    {
        return $this->crmSettings->updateOption($workspace, $this->purpose($workspace, $id)->id, $data);
    }

    public function delete(Workspace $workspace, int $id): void
    {
        $this->crmSettings->deleteOption($workspace, $this->purpose($workspace, $id)->id);
    }

    /** Another list's entry, or another business's, answers like one that does not exist. */
    private function purpose(Workspace $workspace, int $id): CrmOption
    {
        $option = $this->options->findFor($workspace, $id);

        return $option?->kind === 'consent_purpose' ? $option : abort(404, 'Not found among your consent purposes.');
    }
}
