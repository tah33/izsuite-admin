<?php

namespace App\Services\Api\Transfer;

use App\Http\Requests\Api\Contacts\SaveContactRequest;
use App\Models\User\Contact;
use App\Models\User\Import;
use App\Models\User\MarketingConsent;
use App\Models\User\Workspace;
use App\Repositories\Admin\LanguageRepository;
use App\Services\Api\Contacts\ContactDuplicates;
use App\Services\Api\Marketing\MarketingContactImport;
use App\Support\Countries;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase B4a: marketing contacts from CSV (21.9), beside Contacts' own
 * import - each contact's details and its answer on each channel, for the
 * consent purpose the import is for: Yes, given, or No, refused, with the
 * day and where it was given. The import says where its list came from,
 * and that goes on every answer it records, with the file's name.
 *
 * A row whose e-mail - or, without one, whose phone - is a contact's already
 * adds its answers to that contact; any other row is a new contact, an
 * individual unless its type says otherwise. An opt-out and the
 * suppression list are never overwritten (21.6): see MarketingContactImport.
 * Push notifications are agreed to on a device, so a list has no column
 * for them.
 */
class MarketingContactTransfer implements OptionedTransfer
{
    use ReadsCells;

    /** The channels a list answers for. */
    public const CHANNELS = ['email', 'sms', 'messaging', 'phone'];

    private const ANSWERS = [
        MarketingConsent::GIVEN   => ['yes', 'y', 'true', '1', 'agreed', 'subscribed', 'opted in', 'opt in'],
        MarketingConsent::REFUSED => ['no', 'n', 'false', '0', 'declined', 'unsubscribed', 'opted out', 'opt out'],
    ];

    private const TYPES = ['individual' => ['person', 'personal'], 'business' => ['company', 'organisation', 'organization']];

    // MarketingConsent::SOURCES, by key or the words that mean them.
    private const SOURCES = [
        'web_form' => ['web', 'website', 'online', 'form'], 'in_person' => ['person', 'in store', 'store', 'shop'], 'phone' => ['call', 'telephone'],
        'email'    => ['mail'], 'paper' => ['paper form', 'written'], 'event' => ['trade show', 'fair', 'exhibition'], 'import' => [], 'other' => [],
    ];

    public function __construct(
        protected MarketingContactImport $imports,
        protected ContactDuplicates $contactDuplicates,
        protected LanguageRepository $languageRepository,
    ) {}

    public function plural(): string
    {
        return 'marketing contacts';
    }

    public function fields(Workspace $workspace): array
    {
        $answer = 'Yes (given) or No (refused). Empty records nothing.';

        return [
            'contact_type'       => $this->field('Contact Type', hint: 'Individual or Business. Empty means Individual.', aliases: ['type']),
            'name'               => $this->field('Name', true, aliases: ['full name', 'contact name', 'customer name', 'subscriber name']),
            'email'              => $this->field('Email', aliases: ['email address', 'e-mail address']),
            'phone'              => $this->field('Phone', aliases: ['phone number', 'mobile', 'mobile number', 'telephone']),
            'preferred_language' => $this->field('Preferred Language', hint: 'A language name or code.', aliases: ['language']),
            'birthday'           => $this->field('Birthday', hint: self::BIRTHDAY_HINT, aliases: ['date of birth', 'birth date', 'dob']),
            'billing_country'    => $this->field('Country', hint: 'A country name, or its two-letter code.'),
            'tags'               => $this->field('Tags', hint: 'Separated by semicolons or commas.'),
            'consent_email'      => $this->field('E-mail Consent', hint: $answer, aliases: ['email opt in', 'email subscribed', 'email marketing', 'subscribed', 'opt in', 'accepts marketing']),
            'consent_sms'        => $this->field('SMS Consent', hint: $answer, aliases: ['sms opt in', 'sms subscribed', 'text messages']),
            'consent_messaging'  => $this->field('Messaging Apps Consent', hint: $answer, aliases: ['messaging consent', 'whatsapp consent', 'whatsapp opt in']),
            'consent_phone'      => $this->field('Phone Calls Consent', hint: $answer, aliases: ['phone consent', 'calls consent', 'phone calls']),
            'consent_date'       => $this->field('Consent Date', hint: 'The day they answered: 2026-12-31, or as the business writes a day. Empty means the day of the import.', aliases: ['opt in date', 'subscribed on', 'date subscribed', 'signup date', 'sign up date']),
            'consent_source'     => $this->field('Consent Source', hint: 'Where they answered: Web Form, In Person, Phone, E-mail, Paper, Event, Import or Other. Empty means Import.', aliases: ['signup source', 'opt in source']),
        ];
    }

    public function example(): array
    {
        return [
            'contact_type'    => 'Individual',
            'name'            => 'Nadia Rahman',
            'email'           => 'nadia@example.com',
            'phone'           => '+880 1711-000001',
            'birthday'        => '14 March',
            'billing_country' => 'Bangladesh',
            'tags'            => 'Spring Fair',
            'consent_email'   => 'Yes',
            'consent_sms'     => 'No',
            'consent_date'    => now()->toDateString(),
            'consent_source'  => 'Event',
        ];
    }

    public function payload(Workspace $workspace, array $cells): array
    {
        $errors  = [];
        $payload = ['role' => Contact::ROLE_CUSTOMER, 'is_active' => true, 'shipping_same_as_billing' => true];

        foreach (['name', 'email', 'phone'] as $key) {
            $payload[$key] = $this->text($cells, $key);
        }

        $type = $this->choice($this->text($cells, 'contact_type'), self::TYPES);

        if ($type === false) {
            $errors['contact_type'] = 'Write Individual or Business.';
        }

        $payload['contact_type'] = $type ?: Contact::TYPE_INDIVIDUAL;

        $country                    = $this->text($cells, 'billing_country');
        $payload['billing_country'] = Countries::codeFor($country);

        if ($country !== null && $payload['billing_country'] === null) {
            $errors['billing_country'] = "\"{$country}\" is not a country this list knows.";
        }

        $language                      = $this->text($cells, 'preferred_language');
        $payload['preferred_language'] = $language === null ? null : $this->languageRepository->activeCodeFor($language);

        if ($language !== null && $payload['preferred_language'] === null) {
            $errors['preferred_language'] = "\"{$language}\" is not one of the available languages.";
        }

        $payload['tags'] = array_values(array_unique(array_filter(array_map('trim', preg_split('/[;,]/', (string) $this->text($cells, 'tags')) ?: []))));

        $birthday = $this->birthday($workspace, $this->text($cells, 'birthday'));

        [$payload['birthday_day'], $payload['birthday_month'], $payload['birth_year']] = is_array($birthday) ? $birthday : [null, null, null];

        if (is_string($birthday)) {
            $errors['birthday'] = $birthday;
        }

        $payload['consents'] = [];

        foreach (self::CHANNELS as $channel) {
            $answer = $this->choice($this->text($cells, "consent_{$channel}"), self::ANSWERS);

            if ($answer === false) {
                $errors["consent_{$channel}"] = 'Write Yes or No.';
            } elseif ($answer !== null) {
                $payload['consents'][$channel] = $answer;
            }
        }

        $day                     = $this->text($cells, 'consent_date');
        $payload['consent_date'] = $day === null ? null : $this->day($workspace, $day);

        if ($day !== null && $payload['consent_date'] === null) {
            $errors['consent_date'] = 'Write a day, such as '.now()->toDateString().'.';
        }

        $source                    = $this->choice($this->text($cells, 'consent_source'), self::SOURCES);
        $payload['consent_source'] = $source ?: 'import';

        if ($source === false) {
            $errors['consent_source'] = 'Write Web Form, In Person, Phone, E-mail, Paper, Event, Import or Other.';
        }

        return [$payload, $errors];
    }

    public function errors(Workspace $workspace, array $payload): array
    {
        $errors = $this->birthdayErrors($this->formErrors(SaveContactRequest::class, Arr::only($payload, MarketingContactImport::CONTACT_FIELDS), ['workspace' => $workspace]));

        return $errors + $this->imports->errors($workspace, $payload);
    }

    public function keys(array $payload): array
    {
        return ['duplicates' => $this->contactDuplicates->keys($payload), 'unique' => []];
    }

    /** None for a row that goes to a contact already: its answers are recorded there. */
    public function duplicatesOf(Workspace $workspace, array $payload): array
    {
        if ($this->imports->contactFor($workspace, $payload) !== null) {
            return [];
        }

        return array_map(fn (array $duplicate) => [
            'id'         => $duplicate['id'],
            'number'     => $duplicate['contact_number'],
            'name'       => $duplicate['name'],
            'matched_on' => $duplicate['matched_on'],
        ], $this->contactDuplicates->find($workspace, $payload));
    }

    public function create(Workspace $workspace, array $payload): Model
    {
        return $this->add($workspace, $payload)['record'];
    }

    /** The consent purposes switched on. */
    public function choices(Workspace $workspace): array
    {
        return ['purposes' => $this->imports->purposes($workspace)->map(fn ($purpose) => ['id' => $purpose->id, 'name' => $purpose->name])->all()];
    }

    /**
     * The consent purpose - one switched on - where the list came from, and,
     * since Phase C4a, the importer's word that its people agreed to hear from
     * the business: a bought, rented or borrowed list is not consent (21.18).
     */
    public function options(Workspace $workspace, array $options): array
    {
        $purpose = $this->imports->purposes($workspace)->firstWhere('id', (int) ($options['purpose_id'] ?? 0));
        $source  = trim((string) ($options['list_source'] ?? ''));
        $errors  = [];

        if (! $purpose) {
            $errors['options.purpose_id'] = 'Choose one of the consent purposes switched on in Settings.';
        }

        if ($source === '') {
            $errors['options.list_source'] = 'Say where the list came from: it is kept with every answer recorded.';
        }

        if (! filter_var($options['consent_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $errors['options.consent_confirmed'] = 'Confirm the people on it agreed to hear from you: a bought, rented or borrowed list is not consent.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['purpose_id' => $purpose->id, 'list_source' => Str::limit($source, 150, ''), 'consent_confirmed' => true];
    }

    /** The purpose, and the evidence each answer keeps: the file and where its list came from. */
    public function withOptions(Import $import, array $payload): array
    {
        return [
            ...$payload,
            'purpose_id' => $import->options['purpose_id'] ?? null,
            'evidence'   => Str::limit('Import of "'.Str::limit($import->file_name, 80).'": '.($import->options['list_source'] ?? ''), 250),
        ];
    }

    public function preview(Workspace $workspace, array $payload): array
    {
        return $this->imports->preview($workspace, $payload);
    }

    public function add(Workspace $workspace, array $payload): array
    {
        return $this->imports->add($workspace, $payload);
    }

    /** @return array{label: string, required: bool, aliases: list<string>, hint: ?string} */
    private function field(string $label, bool $required = false, ?string $hint = null, array $aliases = []): array
    {
        return ['label' => $label, 'required' => $required, 'aliases' => $aliases, 'hint' => $hint];
    }
}
