<?php

namespace App\Services\Crm;

use App\Models\User\Workspace;
use App\Repositories\User\MarketingCampaignRepository;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The Marketing campaigns a lead or an opportunity can name as where it came
 * from (Doc 17 sections 17.6 and 17.12 - Doc 21 Phase D3a): the business's
 * own that went out, while Marketing is on. One named already stays, even
 * once Marketing is off.
 */
class CampaignChoices
{
    public function __construct(
        protected MarketingCampaignRepository $campaigns,
    ) {}

    /** The campaigns a form offers, the latest first - none while Marketing is off. */
    public function for(Workspace $workspace): Collection
    {
        return WorkspaceApps::for($workspace)->has('marketing') ? $this->campaigns->wentOut($workspace) : collect();
    }

    /** $fields with their campaign, when they name one, checked: refused unless one of for()'s, or $kept - the record's own. */
    public function checked(Workspace $workspace, array $fields, ?int $kept): array
    {
        if (! array_key_exists('marketing_campaign_id', $fields)) {
            return $fields;
        }

        $id = $fields['marketing_campaign_id'] === null ? null : (int) $fields['marketing_campaign_id'];

        if ($id !== null && $id !== $kept && (! WorkspaceApps::for($workspace)->has('marketing') || ! $this->campaigns->wentOutWith($workspace, $id))) {
            throw ValidationException::withMessages(['marketing_campaign_id' => 'Choose one of your campaigns that went out.']);
        }

        return [...$fields, 'marketing_campaign_id' => $id];
    }
}
