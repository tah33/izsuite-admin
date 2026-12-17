<?php

namespace App\Services\Api\Marketing;

use App\Models\User\BusinessSetting;
use App\Models\User\Contact;
use App\Models\User\MarketingTemplate;
use App\Models\User\Workspace;
use App\Repositories\User\BusinessSettingRepository;
use App\Support\Countries;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase C1a: a marketing e-mail as a contact gets it (21.14). A
 * template's subject and message name variables - {{first_name}} - each
 * filled with the contact's value, else the fallback the template gives it,
 * else left out and reported missing, for the sending to keep that contact
 * out (Phase C3). Every e-mail carries, after the message, why it came, how
 * to stop such e-mails and who sent it - not written in the template.
 */
class MarketingEmailRenderer
{
    /** The variables a template may use, by name, with how each reads. */
    public const VARIABLES = [
        'first_name'    => 'First Name',
        'name'          => 'Name',
        'email'         => 'E-mail',
        'city'          => 'City',
        'country'       => 'Country',
        'business_name' => 'Business Name',
    ];

    /** Never missing: the name the e-mail comes under. */
    public const ALWAYS = ['business_name'];

    private const TOKEN = '/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/';

    public function __construct(
        protected BusinessSettingRepository $profiles,
        protected MarketingSettingService $settings,
    ) {}

    /** The variables $texts name, known or not, as written in lower case, each once. */
    public function used(string ...$texts): array
    {
        preg_match_all(self::TOKEN, implode("\n", $texts), $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /** Those among them that are no variable. */
    public function unknown(string ...$texts): array
    {
        return array_values(array_diff($this->used(...$texts), array_keys(self::VARIABLES)));
    }

    /** Who $template's e-mails come from: its own sender, else Marketing's. @return array{name: string, reply_to: ?string} */
    public function senderOf(Workspace $workspace, MarketingTemplate $template): array
    {
        $marketing = $this->settings->senderOf($workspace);

        return ['name' => $template->sender_name ?: $marketing['name'], 'reply_to' => $template->reply_to ?: $marketing['reply_to']];
    }

    /**
     * The e-mail of $subject and $content (a version's, or what is being
     * written) for $contact - or, with none, sample values - from $template's
     * sender: its subject, its HTML and the variables left without a value.
     * $purpose names what they agreed to; $unsubscribe is their link.
     *
     * @return array{subject: string, html: string, missing: list<string>, sender_name: string, reply_to: ?string}
     */
    public function email(Workspace $workspace, MarketingTemplate $template, string $language, string $subject, string $content, array $fallbacks, ?Contact $contact, ?string $purpose = null, string $unsubscribe = '#'): array
    {
        $sender  = $this->senderOf($workspace, $template);
        $profile = $this->profiles->findFor($workspace);
        $values  = $contact ? $this->values($contact, $sender['name']) : $this->samples($profile, $sender['name']);

        [$subject, $inSubject] = $this->fill($subject, $values, $fallbacks, false);
        [$body, $inBody]       = $this->fill($content, $values, $fallbacks, true);

        $html = view('emails.marketing-campaign', [
            'language'    => $language,
            'subject'     => $subject,
            'sender'      => $sender['name'],
            'body'        => $body,
            'purpose'     => $purpose,
            'unsubscribe' => $unsubscribe,
            'identity'    => $this->identity($profile, $sender['name']),
        ])->render();

        return [
            'subject'     => $subject,
            'html'        => $html,
            'missing'     => array_values(array_unique([...$inSubject, ...$inBody])),
            'sender_name' => $sender['name'],
            'reply_to'    => $sender['reply_to'],
        ];
    }

    /** $contact's values, by variable - null where they have none. */
    public function values(Contact $contact, string $sender): array
    {
        // A business's first name is its contact person's.
        $person = $contact->contact_type === 'business' ? $contact->contact_person : $contact->name;

        return [
            'first_name'    => filled($person) ? Str::before(trim($person), ' ') : null,
            'name'          => filled($contact->name) ? trim($contact->name) : null,
            'email'         => filled($contact->email) ? trim($contact->email) : null,
            'city'          => filled($contact->billing_city) ? trim($contact->billing_city) : null,
            'country'       => Countries::name($contact->billing_country),
            'business_name' => $sender,
        ];
    }

    /** What a preview without a contact shows: a made-up one, in the business's own city and country. */
    private function samples(?BusinessSetting $profile, string $sender): array
    {
        return [
            'first_name'    => 'Alex',
            'name'          => 'Alex Morgan',
            'email'         => 'alex@example.com',
            'city'          => filled($profile?->city) ? $profile->city : null,
            'country'       => Countries::name($profile?->country),
            'business_name' => $sender,
        ];
    }

    /**
     * $text with each variable filled - escaped, in HTML - from $values,
     * else $fallbacks; one with neither is left out, and listed.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function fill(string $text, array $values, array $fallbacks, bool $html): array
    {
        $missing = [];

        $filled = preg_replace_callback(self::TOKEN, function (array $match) use ($values, $fallbacks, $html, &$missing) {
            $key   = strtolower($match[1]);
            $value = filled($values[$key] ?? null) ? $values[$key] : ($fallbacks[$key] ?? null);

            if (! filled($value)) {
                $missing[] = $key;

                return '';
            }

            return $html ? e($value) : $value;
        }, $text);

        return [$filled, $missing];
    }

    /** Who sent it (21.14's business identification): the business's name and address, as its profile has them. @return array{name: string, address: ?string} */
    private function identity(?BusinessSetting $profile, string $sender): array
    {
        $place   = trim(implode(' ', array_filter([$profile?->state, $profile?->zip_code])));
        $address = array_filter([$profile?->address_line_1, $profile?->address_line_2, $profile?->city, $place, Countries::name($profile?->country)], 'filled');

        return [
            'name'    => $profile?->business_name ?: ($profile?->trading_name ?: $sender),
            'address' => $address === [] ? null : implode(', ', $address),
        ];
    }
}
