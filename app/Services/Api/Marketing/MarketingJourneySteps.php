<?php

namespace App\Services\Api\Marketing;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyStep;
use App\Models\User\MarketingTemplate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingJourneyRepository;
use App\Repositories\User\MarketingTemplateRepository;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase E1: a journey's steps (21.19) - checked as saved, checked
 * again before it is made active, and each e-mail step given its own
 * campaign then, which its e-mails go out through. Phase E3a: made active
 * only while its trigger's app is on, for another app's trigger.
 *
 * Phase G4c: a coupon or reward step gives the business's own coupon's
 * terms or bonus points in its own programme, and needs Loyalty on.
 *
 * Phase I2a: an Ask for Feedback step names one of the business's feedback
 * templates - but not in a journey on Customer Feedback Request, where it
 * sends the request that entered them again.
 */
class MarketingJourneySteps
{
    public function __construct(
        protected MarketingJourneyRepository $journeys,
        protected MarketingCampaignRepository $campaigns,
        protected MarketingTemplateRepository $templates,
        protected MarketingConsentPurposeService $purposes,
        protected CustomerGroupRepository $groups,
        protected LoyaltyCouponRepository $coupons,
        protected LoyaltyProgrammeRepository $programmes,
        protected FeedbackTemplateRepository $feedbackTemplates,
    ) {}

    /**
     * $steps - validated, see SaveMarketingJourneyRequest - of a journey on
     * $trigger as rows: what each uses the business's own; a draft's e-mail
     * may wait for its template and consent purpose, and a request for
     * feedback for its template, until it is made active.
     */
    public function rows(Workspace $workspace, array $steps, string $trigger): array
    {
        $reminds   = $trigger === MarketingJourney::FEEDBACK_REQUEST;
        $asking    = $this->feedbackTemplates->activeFor($workspace)->pluck('id')->all();
        $templates = $this->templates->choices($workspace)->pluck('id')->all();
        $purposes  = $this->purposes->list($workspace)->where('is_active', true)->pluck('id')->all();
        $groups    = $this->groups->list($workspace, null)->pluck('id')->all();
        $errors    = [];
        $rows      = [];
        $email     = null;
        $waited    = false;
        // Phase I2a: whether feedback was asked for before the step - and a wait since.
        $asked     = $reminds;
        $given     = false;
        $loyalty   = null;

        foreach (array_values($steps) as $index => $step) {
            $key = "steps.{$index}";
            $row = ['kind' => $step['kind'], 'template_id' => null, 'consent_purpose_id' => null, 'wait_amount' => null, 'wait_unit' => null, 'condition' => null, 'customer_group_id' => null, 'tag' => null, 'offer' => null, 'coupon_id' => null, 'valid_days' => null, 'programme_id' => null, 'points' => null, 'feedback_template_id' => null];

            if ($step['kind'] === MarketingJourneyStep::EMAIL) {
                $row['template_id']        = $this->own($step['template_id'] ?? null, $templates, "{$key}.template_id", 'Choose one of your templates that is not inactive.', $errors);
                $row['consent_purpose_id'] = $this->own($step['consent_purpose_id'] ?? null, $purposes, "{$key}.consent_purpose_id", 'Choose one of your consent purposes that is switched on.', $errors);
                [$email, $waited] = [$index, false];
            } elseif ($step['kind'] === MarketingJourneyStep::WAIT) {
                $row['wait_amount'] = (int) $step['wait_amount'];
                $row['wait_unit']   = $step['wait_unit'];
                $waited             = true;
                $given              = $asked;

                if ($row['wait_amount'] * ($row['wait_unit'] === MarketingJourneyStep::DAYS ? 1 : 1 / 24) > MarketingJourneyStep::MAX_WAIT_DAYS) {
                    $errors["{$key}.wait_amount"] = 'Wait '.MarketingJourneyStep::MAX_WAIT_DAYS.' days at most.';
                }
            } elseif ($step['kind'] === MarketingJourneyStep::REWARD) {
                $this->reward($workspace, $step, $key, $row, $errors, $loyalty);
            } elseif ($step['kind'] === MarketingJourneyStep::FEEDBACK) {
                $row['feedback_template_id'] = $reminds ? null : $this->own($step['feedback_template_id'] ?? null, $asking, "{$key}.feedback_template_id", 'Choose one of your feedback templates that is on.', $errors);
                [$asked, $given] = [true, $given && $reminds];
            } else {
                $row['condition'] = $step['condition'];

                if (in_array($row['condition'], [MarketingJourneyStep::OPENED, MarketingJourneyStep::CLICKED], true) && ($email === null || ! $waited)) {
                    $errors["{$key}.condition"] = $email === null
                        ? 'Put an e-mail before it: it looks at the e-mail before it.'
                        : 'Put a wait between it and the e-mail before it, for the e-mail to be opened first.';
                }

                if ($row['condition'] === MarketingJourneyStep::ANSWERED && ! $given) {
                    $errors["{$key}.condition"] = $asked
                        ? 'Put a wait between it and the request for feedback, for them to answer first.'
                        : 'Put an Ask for Feedback step before it, or choose the trigger Customer Feedback Request.';
                }

                if ($row['condition'] === MarketingJourneyStep::IN_GROUP) {
                    $row['customer_group_id'] = $this->own($step['customer_group_id'] ?? null, $groups, "{$key}.customer_group_id", 'Choose one of your customer groups.', $errors);
                }

                if ($row['condition'] === MarketingJourneyStep::HAS_TAG) {
                    $row['tag'] = trim((string) ($step['tag'] ?? ''));
                }
            }

            $rows[] = $row;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * $journey refused, unless it can be made active: an e-mail among its
     * steps, each sending an active template under a consent purpose
     * switched on, or a request for feedback - and its trigger's app on, for
     * another app's trigger.
     */
    public function ready(MarketingJourney $journey): void
    {
        $errors = [];

        if (($app = $journey->triggerApp()) !== null && ! WorkspaceApps::for($journey->workspace)->has($app)) {
            $errors['trigger'] = 'Its trigger, '.MarketingJourney::TRIGGERS[$journey->trigger].', needs the '.MarketingJourney::APP_NAMES[$app].' app: turn it on first.';
        }

        if (! $journey->steps->contains(fn (MarketingJourneyStep $step) => in_array($step->kind, [MarketingJourneyStep::EMAIL, MarketingJourneyStep::FEEDBACK], true))) {
            $errors['steps'] = 'Add an e-mail to send first.';
        }

        if ($journey->exit_condition === MarketingJourney::EXIT_FEEDBACK && ! $journey->reminds() && ! $journey->steps->contains('kind', MarketingJourneyStep::FEEDBACK)) {
            $errors['exit_condition'] = 'Nothing in it asks for feedback: add an Ask for Feedback step, or choose another way to leave.';
        }

        foreach ($journey->steps->values() as $index => $step) {
            if ($step->kind === MarketingJourneyStep::EMAIL) {
                if ($step->template === null) {
                    $errors["steps.{$index}.template_id"] = 'Choose its template first.';
                } elseif ($step->template->status !== MarketingTemplate::ACTIVE) {
                    $is = $step->template->status === MarketingTemplate::DRAFT ? 'a draft' : 'inactive';
                    $errors["steps.{$index}.template_id"] = "Its template, {$step->template->name}, is {$is}: make it active first.";
                }

                if ($step->purpose === null) {
                    $errors["steps.{$index}.consent_purpose_id"] = 'Choose its consent purpose first.';
                } elseif (! $step->purpose->is_active) {
                    $errors["steps.{$index}.consent_purpose_id"] = "Its consent purpose, {$step->purpose->name}, is switched off: choose another.";
                }
            }

            if ($step->kind === MarketingJourneyStep::REWARD) {
                $this->rewardReady($journey, $step, $index, $errors);
            }

            if ($step->kind === MarketingJourneyStep::FEEDBACK && ! $journey->reminds() && ! $step->feedbackTemplate?->is_active) {
                $errors["steps.{$index}.feedback_template_id"] = $step->feedbackTemplate === null
                    ? 'Choose its feedback template first.'
                    : "Its feedback template, {$step->feedbackTemplate->name}, is turned off: turn it on, or choose another.";
            }

            if ($step->condition === MarketingJourneyStep::IN_GROUP && $step->customer_group_id === null) {
                $errors["steps.{$index}.customer_group_id"] = 'Its customer group was deleted: choose another.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** $journey's e-mail steps each given its campaign, kept off the Campaigns list, unless one is theirs already. */
    public function campaigns(MarketingJourney $journey, User $user): void
    {
        $emails = $journey->steps->where('kind', MarketingJourneyStep::EMAIL)->values();

        foreach ($emails as $number => $step) {
            if ($step->campaign_id !== null) {
                continue;
            }

            $campaign = $this->campaigns->create([
                'workspace_id'       => $journey->workspace_id,
                'journey_id'         => $journey->id,
                'name'               => Str::limit($journey->name, MarketingCampaign::MAX_NAME - 12, '').': E-mail '.($number + 1),
                'channel'            => MarketingCampaign::EMAIL,
                'location_id'        => $journey->location_id,
                'consent_purpose_id' => $step->consent_purpose_id,
                'template_id'        => $step->template_id,
                'status'             => MarketingCampaign::DRAFT,
                'created_by'         => $user->id,
                'updated_by'         => $user->id,
            ]);

            $this->journeys->updateStep($step, ['campaign_id' => $campaign->id]);
        }
    }

    /** Doc 21 Phase G4c: what a journey's coupon or reward steps may give - none while Loyalty is off. @return array{coupons: Collection, programmes: Collection} */
    public function loyaltyChoices(Workspace $workspace): array
    {
        $on = WorkspaceApps::for($workspace)->has('loyalty');

        return [
            'coupons'    => $on ? $this->coupons->termsFor($workspace) : collect(),
            'programmes' => $on ? $this->programmes->giving($workspace) : collect(),
        ];
    }

    /** Coupon or reward step $step as $row: a coupon of the business's own, not disabled, for so many days - or points in one of its programmes not ended - while Loyalty is on. */
    private function reward(Workspace $workspace, array $step, string $key, array &$row, array &$errors, ?array &$loyalty): void
    {
        if (! WorkspaceApps::for($workspace)->has('loyalty')) {
            $errors["{$key}.kind"] = 'Giving a coupon or reward needs the Loyalty app: turn it on first.';

            return;
        }

        $loyalty ??= $this->loyaltyChoices($workspace);
        $row['offer'] = $step['offer'];

        if ($step['offer'] === MarketingJourneyStep::OFFER_COUPON) {
            $row['coupon_id']  = $this->own($step['coupon_id'] ?? null, $loyalty['coupons']->pluck('id')->all(), "{$key}.coupon_id", 'Choose one of your coupons that is not disabled.', $errors);
            $row['valid_days'] = (int) $step['valid_days'];
        } else {
            $row['programme_id'] = $this->own($step['programme_id'] ?? null, $loyalty['programmes']->pluck('id')->all(), "{$key}.programme_id", 'Choose one of your loyalty programmes that has not ended.', $errors);
            $row['points']       = (int) $step['points'];
        }
    }

    /** Coupon or reward step $step, number $index, refused unless Loyalty is on and what it gives is there to give. */
    private function rewardReady(MarketingJourney $journey, MarketingJourneyStep $step, int $index, array &$errors): void
    {
        if (! WorkspaceApps::for($journey->workspace)->has('loyalty')) {
            $errors["steps.{$index}.kind"] = 'It gives a coupon or reward: turn the Loyalty app on first.';

            return;
        }

        [$key, $error] = $step->offer === MarketingJourneyStep::OFFER_COUPON
            ? ['coupon_id', match (true) {
                $step->coupon === null                            => 'Its coupon was deleted: choose another.',
                $step->coupon->status === LoyaltyCoupon::DISABLED => "Its coupon, {$step->coupon->name}, is disabled: choose another.",
                default                                           => null,
            }]
            : ['programme_id', match (true) {
                $step->programme === null                                                                                => 'Its loyalty programme was deleted: choose another.',
                in_array($step->programme->status, [LoyaltyProgramme::ENDED, LoyaltyProgramme::ARCHIVED], true) => "Its loyalty programme, {$step->programme->name}, has ended: choose another.",
                default                                                                                                  => null,
            }];

        if ($error !== null) {
            $errors["steps.{$index}.{$key}"] = $error;
        }
    }

    /** $value, when one of $choices - none for null; else refused under $key. */
    private function own(mixed $value, array $choices, string $key, string $refused, array &$errors): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! in_array((int) $value, $choices, true)) {
            $errors[$key] = $refused;
        }

        return (int) $value;
    }
}
