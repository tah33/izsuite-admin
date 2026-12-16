<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\MarketingSuppression;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An entry for the suppression list (Doc 21 Phase A2a): from Settings, an
 * e-mail address or a number on a channel; from a contact's page (a route
 * with the contact's id), the channel alone - the contact's own address is
 * taken. Push notifications reach a contact, so only a contact's page
 * suppresses them.
 */
class AddSuppressionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $forContact = $this->route('id') !== null;
        $channels   = $forContact ? ['email', 'sms', 'messaging', 'push', 'phone'] : ['email', 'sms', 'messaging', 'phone'];

        return [
            'channel' => ['required', 'string', Rule::in($channels)],
            'address' => $forContact ? ['prohibited'] : ['required', 'string', 'max:255', $this->input('channel') === 'email' ? 'email' : 'regex:/^\+?[0-9][0-9 ()\-.]{4,30}$/'],
            'reason'  => ['required', 'string', Rule::in(array_keys(MarketingSuppression::REASONS))],
            'note'    => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'channel.in'     => $this->route('id') !== null
                ? 'Choose E-mail, SMS, Messaging Apps, Push Notifications or Phone Calls.'
                : 'Choose E-mail, SMS, Messaging Apps or Phone Calls: push notifications are suppressed for a contact, from their page.',
            'address.email'  => 'Enter an e-mail address.',
            'address.regex'  => 'Enter a phone number: digits, with spaces, dashes or brackets if you like.',
            'reason.in'      => 'Choose why it goes on the list.',
        ];
    }
}
