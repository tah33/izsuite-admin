<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\LoyaltyPointEntry;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyStep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Doc 21 Phase E1: a journey added, or changed - a draft as a whole, else
 * its name and notes: its trigger, whether a contact enters again, its exit
 * condition, and its steps in order. What each step uses is checked as the
 * business's own by MarketingJourneySteps.
 *
 * Phase E3a: its days by its trigger - No Purchase's at least 1, a trial's
 * end or a renewal's 0 (the day itself) to 90 before - when the trigger is
 * sent with them.
 *
 * Phase G4c: a coupon or reward step's offer - a code of the contact's own,
 * on a coupon's terms for so many days, or bonus points in a programme.
 */
class SaveMarketingJourneyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'name'                       => [$creating ? 'required' : 'sometimes', 'string', 'max:'.MarketingJourney::MAX_NAME],
            'location_id'                => ['nullable', 'integer'],
            'trigger'                    => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(MarketingJourney::TRIGGERS))],
            'trigger_days'               => ['nullable', 'integer', 'min:0', 'max:'.MarketingJourney::MAX_TRIGGER_DAYS],
            'allow_reentry'              => ['sometimes', 'boolean'],
            'exit_condition'             => ['nullable', Rule::in(array_keys(MarketingJourney::EXIT_CONDITIONS))],
            'notes'                      => ['nullable', 'string', 'max:'.MarketingJourney::MAX_NOTES],
            'steps'                      => ['sometimes', 'array', 'max:'.MarketingJourney::MAX_STEPS],
            'steps.*.kind'               => ['required', Rule::in(array_keys(MarketingJourneyStep::KINDS))],
            'steps.*.template_id'        => ['nullable', 'integer'],
            'steps.*.consent_purpose_id' => ['nullable', 'integer'],
            'steps.*.wait_amount'        => ['nullable', 'required_if:steps.*.kind,'.MarketingJourneyStep::WAIT, 'integer', 'min:1', 'max:'.(MarketingJourneyStep::MAX_WAIT_DAYS * 24)],
            'steps.*.wait_unit'          => ['nullable', 'required_if:steps.*.kind,'.MarketingJourneyStep::WAIT, Rule::in(array_keys(MarketingJourneyStep::WAIT_UNITS))],
            'steps.*.condition'          => ['nullable', 'required_if:steps.*.kind,'.MarketingJourneyStep::CONDITION, Rule::in(array_keys(MarketingJourneyStep::CONDITIONS))],
            'steps.*.customer_group_id'  => ['nullable', 'required_if:steps.*.condition,'.MarketingJourneyStep::IN_GROUP, 'integer'],
            'steps.*.tag'                => ['nullable', 'required_if:steps.*.condition,'.MarketingJourneyStep::HAS_TAG, 'string', 'max:'.MarketingJourneyStep::MAX_TAG],
            'steps.*.offer'              => ['nullable', 'required_if:steps.*.kind,'.MarketingJourneyStep::REWARD, Rule::in(array_keys(MarketingJourneyStep::OFFERS))],
            'steps.*.coupon_id'          => ['nullable', 'required_if:steps.*.offer,'.MarketingJourneyStep::OFFER_COUPON, 'integer'],
            'steps.*.valid_days'         => ['nullable', 'required_if:steps.*.offer,'.MarketingJourneyStep::OFFER_COUPON, 'integer', 'min:1', 'max:'.MarketingJourneyStep::MAX_VALID_DAYS],
            'steps.*.programme_id'       => ['nullable', 'required_if:steps.*.offer,'.MarketingJourneyStep::OFFER_POINTS, 'integer'],
            'steps.*.points'             => ['nullable', 'required_if:steps.*.offer,'.MarketingJourneyStep::OFFER_POINTS, 'integer', 'min:1', 'max:'.LoyaltyPointEntry::MAX_ADJUSTMENT],
            'steps.*.feedback_template_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'                      => 'Give the journey a name.',
            'name.max'                           => 'A journey\'s name can be at most :max characters.',
            'trigger.required'                   => 'Choose what enters a contact into it.',
            'trigger.in'                         => 'Choose one of the triggers listed.',
            'trigger_days.min'                   => 'Choose 0 days or more.',
            'trigger_days.max'                   => 'Choose :max days at most.',
            'exit_condition.in'                  => 'Choose one of the exit conditions listed.',
            'notes.max'                          => 'Notes can be at most :max characters.',
            'steps.max'                          => 'A journey can have at most :max steps.',
            'steps.*.kind.required'              => 'Choose what this step does.',
            'steps.*.kind.in'                    => 'Choose one of the steps listed.',
            'steps.*.wait_amount.required_if'    => 'Say how long to wait.',
            'steps.*.wait_amount.min'            => 'Wait at least 1.',
            'steps.*.wait_amount.max'            => 'Wait :max at most.',
            'steps.*.wait_unit.required_if'      => 'Choose hours or days.',
            'steps.*.condition.required_if'      => 'Choose the condition to check.',
            'steps.*.condition.in'               => 'Choose one of the conditions listed.',
            'steps.*.customer_group_id.required_if' => 'Choose the customer group.',
            'steps.*.tag.required_if'            => 'Say which tag.',
            'steps.*.tag.max'                    => 'A tag can be at most :max characters.',
            'steps.*.offer.required_if'          => 'Choose a code of their own or bonus points.',
            'steps.*.offer.in'                   => 'Choose one of the offers listed.',
            'steps.*.coupon_id.required_if'      => 'Choose the coupon whose terms it gives.',
            'steps.*.valid_days.required_if'     => 'Say how many days its code lasts.',
            'steps.*.valid_days.min'             => 'Its code lasts at least 1 day.',
            'steps.*.valid_days.max'             => 'Its code lasts :max days at most.',
            'steps.*.programme_id.required_if'   => 'Choose the loyalty programme.',
            'steps.*.points.required_if'         => 'Say how many points it gives.',
            'steps.*.points.min'                 => 'Give at least 1.',
            'steps.*.points.max'                 => 'Give :max at most.',
            '*.integer'                          => 'Choose one from the list.',
            'steps.*.*.integer'                  => 'Choose one from the list.',
        ];
    }

    /** Its days as its trigger counts them, when the trigger is sent. */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $trigger = $this->input('trigger');

                if (! MarketingJourney::countsDays($trigger) || $validator->errors()->has('trigger_days')) {
                    return;
                }

                $days   = $this->input('trigger_days');
                $before = $trigger !== MarketingJourney::NO_PURCHASE;

                $error = match (true) {
                    $days === null || $days === ''                             => $before ? 'Say how many days before it a contact enters.' : 'Say how many days without a purchase enter a contact.',
                    ! $before && (int) $days < 1                               => 'Choose at least 1 day.',
                    $before && (int) $days > MarketingJourney::MAX_DAYS_BEFORE => 'Choose '.MarketingJourney::MAX_DAYS_BEFORE.' days before at most.',
                    default                                                    => null,
                };

                if ($error !== null) {
                    $validator->errors()->add('trigger_days', $error);
                }
            },
        ];
    }
}
