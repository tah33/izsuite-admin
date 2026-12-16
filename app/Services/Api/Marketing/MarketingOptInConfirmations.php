<?php

namespace App\Services\Api\Marketing;

use App\Jobs\SendMarketingOptInConfirmation;
use App\Mail\MarketingOptInConfirmationMail;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingConsentRepository;
use App\Repositories\User\MarketingSettingRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Confirmed opt-in (Doc 21 Phase A2c - section 21.5's Pending
 * Confirmation): with Settings' Marketing Contact rules asking for it, while
 * Marketing is on, consent to marketing by e-mail given online - at a
 * store's checkout or in a store account - waits, pending, until the
 * customer confirms it through a link e-mailed to them. Its page asks first
 * - a link a mail scanner opens confirms nothing - then the consent is
 * given, with when it was confirmed. The e-mail comes under Marketing's
 * sender name and reply-to address (Phase A1), as campaigns will.
 */
class MarketingOptInConfirmations
{
    /** However often they agree again, one e-mail asking in this many minutes. */
    public const AGAIN_AFTER = 10;

    public function __construct(
        protected MarketingSettingService $settings,
        protected MarketingSettingRepository $settingRows,
        protected MarketingConsentRepository $consents,
        protected MarketingSuppressionRepository $suppressions,
    ) {}

    /** Whether consent given online in $workspace waits to be confirmed: Marketing on, with Settings' rule on. */
    public function asked(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('marketing') && (bool) $this->settingRows->for($workspace)->confirm_opt_in;
    }

    /**
     * $consent - pending, for its contact's e-mail - to be confirmed: an
     * e-mail asking, sent through the queue once saved; not to an address on
     * the suppression list. What the Activity Log says of it - or null for
     * nothing done: one asked in the last 10 minutes.
     */
    public function ask(Workspace $workspace, MarketingConsent $consent): ?string
    {
        $address = MarketingSuppression::normalize('email', $consent->contact?->email);

        if ($address === null) {
            return 'not asked to confirm: the contact has no e-mail';
        }

        if ($this->suppressions->standing($workspace, 'email', $address, null)) {
            return "not asked to confirm: {$address} is on the suppression list";
        }

        if ($consent->confirm_sent_at?->gt(now()->subMinutes(self::AGAIN_AFTER))) {
            return null;
        }

        $this->consents->update($consent, ['confirm_sent_at' => now()]);
        SendMarketingOptInConfirmation::dispatch($consent->id)->afterCommit();

        return "asked to confirm by e-mail, at {$address}";
    }

    /**
     * The queue job's work: consent $consentId's e-mail, with a new link -
     * the one before stops working - while it waits and its address is not
     * on the suppression list.
     */
    public function deliver(int $consentId): void
    {
        $consent = $this->consents->findToConfirm($consentId);
        $email   = trim((string) $consent?->contact?->email);
        $address = MarketingSuppression::normalize('email', $email);

        if (! $consent || $consent->status !== MarketingConsent::PENDING || $address === null || $this->suppressions->standing($consent->workspace, 'email', $address, null)) {
            return;
        }

        $token = Str::random(48);
        $this->consents->update($consent, ['confirm_token_hash' => hash('sha256', $token)]);
        ['name' => $sender, 'reply_to' => $replyTo] = $this->settings->senderOf($consent->workspace);

        Mail::to($email)->send(new MarketingOptInConfirmationMail($sender, $replyTo, [
            'name' => $consent->contact->contact_person ?: $consent->contact->name,
            'link' => rtrim((string) config('app.url'), '/').route('marketing.confirm', $token, false),
        ]));
    }

    /** What link $token's page shows - whose e-mails, to which address, and whether confirmed - or null for one that no longer works. */
    public function page(string $token): ?array
    {
        $consent = $this->consents->findByConfirmToken($token);

        return $consent && $this->works($consent) ? $this->shown($consent, $token, $consent->status === MarketingConsent::GIVEN, false) : null;
    }

    /**
     * Link $token followed, and asked: its consent given, confirmed now, and
     * logged. Its page - saying so again if it was confirmed before - or null
     * for a link that no longer works.
     */
    public function confirm(string $token): ?array
    {
        $found = $this->consents->findByConfirmToken($token);

        if (! $found) {
            return null;
        }

        return DB::transaction(function () use ($found, $token) {
            // One at a time: its button clicked twice confirms it once.
            $consent = $this->consents->locked($found);

            if (! $this->works($consent)) {
                return null;
            }

            if ($consent->status === MarketingConsent::GIVEN) {
                return $this->shown($consent, $token, true, true);
            }

            $this->consents->update($consent, ['status' => MarketingConsent::GIVEN, 'confirmed_at' => now()]);
            $sender = $this->settings->senderOf($consent->workspace)['name'];

            ActivityLogService::recordCustomer($consent->workspace, 'updated', "Recorded marketing consent confirmed for {$consent->purpose?->name} by e-mail: {$consent->contact->name} confirmed it through the link in the e-mail from {$sender}", $consent->contact);

            return $this->shown($consent, $token, true, false);
        });
    }

    /**
     * Whether $consent's link works: it waits, or was confirmed through it,
     * and it is the answer standing for its contact - not withdrawn, nor
     * replaced by a later one.
     */
    private function works(MarketingConsent $consent): bool
    {
        $open = $consent->status === MarketingConsent::PENDING || ($consent->status === MarketingConsent::GIVEN && $consent->confirmed_at !== null);

        return $open && $consent->contact !== null
            && $this->consents->standing($consent->workspace, 'contact_id', $consent->contact_id, $consent->purpose_id, $consent->channel)?->id === $consent->id;
    }

    /** The page's words: $already when it was confirmed before. */
    private function shown(MarketingConsent $consent, string $token, bool $confirmed, bool $already): array
    {
        return [
            'token'     => $token,
            'sender'    => $this->settings->senderOf($consent->workspace)['name'],
            'address'   => MarketingSuppression::masked((string) $consent->contact?->email),
            'confirmed' => $confirmed,
            'already'   => $already,
        ];
    }
}
