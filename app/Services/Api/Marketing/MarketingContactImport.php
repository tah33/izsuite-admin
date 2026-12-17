<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Contact;
use App\Models\User\ImportRow;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\MarketingConsentRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use App\Services\Api\Contacts\ContactDuplicates;
use App\Services\Api\Contacts\ContactService;
use App\Services\Shared\BusinessCalendar;
use App\Support\Authors;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase B4a: what the marketing contact import (21.9) does with a
 * row - see MarketingContactTransfer. The contact it goes to: the one with
 * its e-mail or, with none, its phone - or a new one; two with it is a
 * question the import cannot answer. Then each answer on its consent, for
 * the purpose the import is for: recorded - or kept from overwriting an
 * opt-out or the suppression list (21.6), or not needed - with why, for
 * the review before and the row's outcome after.
 *
 * A contact already keeps its details: only its answers are recorded.
 */
class MarketingContactImport
{
    /** A row's fields that make a new contact. */
    public const CONTACT_FIELDS = [
        'contact_type', 'role', 'name', 'email', 'phone', 'preferred_language', 'tags', 'billing_country',
        'birthday_day', 'birthday_month', 'birth_year', 'shipping_same_as_billing', 'is_active',
    ];

    public function __construct(
        protected ContactRepository $contacts,
        protected ContactDuplicates $duplicates,
        protected ContactService $contactService,
        protected MarketingConsentRepository $consents,
        protected MarketingSuppressionRepository $suppressions,
        protected MarketingConsentPurposeService $purposes,
        protected BusinessCalendar $calendar,
    ) {}

    /** The consent purposes an import can be for: those switched on - the list started if it never was. */
    public function purposes(Workspace $workspace): Collection
    {
        return $this->purposes->list($workspace)->where('is_active', true)->values();
    }

    /**
     * The contact $payload's row goes to - null: a new one - or what stops
     * it: more than one contact with its e-mail, or with its phone.
     */
    public function contactFor(Workspace $workspace, array $payload): Contact|string|null
    {
        $email = trim((string) ($payload['email'] ?? ''));
        $phone = $email === '' ? $this->duplicates->phoneKey($payload['phone'] ?? null) : null;

        $found = match (true) {
            $email !== ''  => $this->contacts->withEmail($workspace, $email),
            $phone !== null => $this->contacts->withPhone($workspace, $phone),
            default        => new Collection,
        };

        return match ($found->count()) {
            0       => null,
            1       => $found->first(),
            default => 'More than one contact has this '.($email !== '' ? 'e-mail' : 'phone').': merge them, or record the consent on the one you mean from its page.',
        };
    }

    /** What is wrong with $payload's row besides its cells and its contact's details, by field key. */
    public function errors(Workspace $workspace, array $payload): array
    {
        $errors  = [];
        $answers = $payload['consents'] ?? [];

        foreach (array_keys($answers) as $channel) {
            $address = $channel === 'email' ? 'email' : 'phone';

            if (blank($payload[$address] ?? null)) {
                $errors["consent_{$channel}"] = $channel === 'email' ? 'Give the e-mail address this answer is for.' : 'Give the phone number this answer is for.';
            }
        }

        if (($payload['consent_date'] ?? null) !== null && $payload['consent_date'] > $this->calendar->today($workspace)->toDateString()) {
            $errors['consent_date'] = 'An answer cannot be given after today.';
        }

        $contact = $this->contactFor($workspace, $payload);

        if (is_string($contact)) {
            $errors[blank($payload['email'] ?? null) ? 'phone' : 'email'] = $contact;
        }

        return $errors;
    }

    /**
     * What adding $payload's checked row would do: the contact it goes to, if
     * one already, and each answer - with why it would not be recorded.
     *
     * @return array{contact: ?array{id: int, number: string, name: string}, consents: list<array{channel: string, status: string, note: ?string}>}
     */
    public function preview(Workspace $workspace, array $payload): array
    {
        $contact = $this->contactFor($workspace, $payload);
        $contact = $contact instanceof Contact ? $contact : null;

        return [
            'contact'  => $contact ? ['id' => $contact->id, 'number' => $contact->contact_number, 'name' => $contact->name] : null,
            'consents' => $this->answers($workspace, $contact, $payload),
        ];
    }

    /**
     * Adds $payload's checked row: a new contact, or its answers to the one
     * it goes to - each answer not kept from being recorded. Created, updated
     * or unchanged, and the answers not recorded, with why.
     *
     * @return array{record: Contact, outcome: string, message: ?string}
     */
    public function add(Workspace $workspace, array $payload): array
    {
        $contact = $this->contactFor($workspace, $payload);

        // Two contacts with its address since the check: the job's catch marks the row failed.
        if (is_string($contact)) {
            throw new \RuntimeException($contact);
        }

        $new       = $contact === null;
        $contact ??= $this->contactService->import($workspace, Arr::only($payload, self::CONTACT_FIELDS));
        $answers   = $this->answers($workspace, $new ? null : $contact, $payload);
        $recorded  = 0;

        foreach ($answers as $answer) {
            if ($answer['note'] === null) {
                $this->record($workspace, $contact, $payload, $answer['channel'], $answer['status']);
                $recorded++;
            }
        }

        $notes = collect($answers)->whereNotNull('note')->map(fn (array $answer) => MarketingConsent::CHANNEL_NAMES[$answer['channel']].': '.$answer['note'])->implode(' ');

        return [
            'record'  => $contact,
            'outcome' => $new ? ImportRow::CREATED : ($recorded > 0 ? ImportRow::UPDATED : ImportRow::UNCHANGED),
            'message' => $notes === '' ? null : Str::limit($notes, 250),
        ];
    }

    /**
     * Each of $payload's answers for $contact - none: a new one - with why
     * it would not be recorded: an address not theirs, the suppression list,
     * an opt-out that stands, or the same answer standing already.
     *
     * @return list<array{channel: string, status: string, note: ?string}>
     */
    private function answers(Workspace $workspace, ?Contact $contact, array $payload): array
    {
        $entries = $contact && ($payload['consents'] ?? []) ? $this->suppressions->standingFor($workspace, $contact) : new Collection;
        $today   = $this->calendar->today($workspace)->toDateString();
        $answers = [];

        foreach ($payload['consents'] ?? [] as $channel => $status) {
            $answers[] = ['channel' => $channel, 'status' => $status, 'note' => $this->kept($workspace, $contact, $payload, $channel, $status, $entries, $today)];
        }

        return $answers;
    }

    private function kept(Workspace $workspace, ?Contact $contact, array $payload, string $channel, string $status, Collection $entries, string $today): ?string
    {
        // A contact already is reached on its own phones: the row's must be one of them.
        if ($contact && $channel !== 'email') {
            $theirs = array_filter([$this->duplicates->phoneKey($contact->phone), $this->duplicates->phoneKey($contact->alt_phone)]);

            if (! $theirs) {
                return "Not recorded - {$contact->name} has no phone on file.";
            }

            if (! in_array($this->duplicates->phoneKey($payload['phone'] ?? null), $theirs, true)) {
                return "Not recorded - this phone is not {$contact->name}'s.";
            }
        }

        $standing = $contact ? $this->consents->standing($workspace, 'contact_id', $contact->id, (int) $payload['purpose_id'], $channel) : null;
        $saidNo   = $standing && in_array($standing->status, [MarketingConsent::REFUSED, MarketingConsent::WITHDRAWN], true);

        if ($status === MarketingConsent::REFUSED) {
            return $saidNo ? 'Said no already.' : null;
        }

        $address = $channel === 'email' ? ($payload['email'] ?? null) : ($payload['phone'] ?? null);
        $entry   = $contact
            ? $entries->where('channel', $channel)->sortBy(fn (MarketingSuppression $entry) => array_search($entry->status(), MarketingContactStatus::ORDER, true))->first()
            : $this->suppressions->standing($workspace, $channel, MarketingSuppression::normalize($channel, $address), null);

        return match (true) {
            $entry !== null => 'Not recorded - on the suppression list as '.ucfirst($entry->status()).'.',
            $saidNo         => 'Not recorded - they '.($standing->status === MarketingConsent::WITHDRAWN ? 'withdrew their consent' : 'said no').' on '.$this->day($workspace, $standing->withdrawn_at ?? $standing->recorded_at).', and that stands.',
            $standing?->status === MarketingConsent::GIVEN && ($standing->expires_on === null || $standing->expires_on->toDateString() >= $today) => 'Given already.',
            default         => null,
        };
    }

    /** An answer of $payload's for $contact, as the import's: from where its row says, on the day it says, with the import's evidence. */
    private function record(Workspace $workspace, Contact $contact, array $payload, string $channel, string $status): void
    {
        $this->consents->create($workspace, [
            'contact_id'  => $contact->id,
            'purpose_id'  => (int) $payload['purpose_id'],
            'channel'     => $channel,
            'status'      => $status,
            'source'      => $payload['consent_source'] ?? 'import',
            'recorded_at' => $this->when($workspace, $payload['consent_date'] ?? null),
            'recorded_by' => Authors::current(),
            'evidence'    => $payload['evidence'] ?? null,
        ]);
    }

    /** When an answer on $day was given: its start, in the business's time zone - today's, or none's, now. */
    private function when(Workspace $workspace, ?string $day): CarbonImmutable
    {
        if ($day === null || $day >= $this->calendar->today($workspace)->toDateString()) {
            return CarbonImmutable::now();
        }

        return CarbonImmutable::parse($day, $this->calendar->timezone($workspace))->startOfDay()->utc();
    }

    /** $at as the business writes a day. */
    private function day(Workspace $workspace, CarbonInterface $at): string
    {
        return $at->copy()->setTimezone($this->calendar->timezone($workspace))->format($workspace->date_format ?: 'd M Y');
    }
}
