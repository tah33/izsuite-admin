<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrderEmail;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceSettingRepository;
use App\Services\Shared\ActivityLogService;
use Illuminate\Validation\ValidationException;

/**
 * Settings → eCommerce's customer e-mails (Doc 19 sections 19.35 and 19.37 -
 * Phase I5): each kind of an order's e-mail to its customer, in its order,
 * whether the business may stop it, whether it sends it, and its own words
 * shown in it - kept with the settings by kind, only where they differ from
 * sending it as it is. An e-mail the customer needs always goes. Each save is
 * logged.
 */
class EcommerceCustomerEmailService
{
    public function __construct(
        protected EcommerceSettingRepository $settings,
    ) {}

    /** @return list<array{kind: string, optional: bool, send: bool, words: ?string}> */
    public function list(Workspace $workspace): array
    {
        $settings = $this->settings->forWorkspace($workspace);

        return array_map(fn (string $kind) => [
            'kind'     => $kind,
            'optional' => in_array($kind, EcommerceOrderEmail::OPTIONAL, true),
            'send'     => $settings->sendsEmail($kind),
            'words'    => $settings->emailWords($kind),
        ], EcommerceOrderEmail::KINDS);
    }

    /**
     * $emails as SaveEcommerceCustomerEmailsRequest takes them - each a kind,
     * whether it is sent, and its words, trimmed (none when blank) - over those
     * saved, the kinds not sent kept as they were.
     *
     * @return list<array{kind: string, optional: bool, send: bool, words: ?string}>
     */
    public function save(Workspace $workspace, array $emails): array
    {
        $kept = $this->settings->forWorkspace($workspace)->customer_emails ?? [];

        foreach ($emails as $at => $email) {
            $kind = $email['kind'];

            if (! $email['send'] && ! in_array($kind, EcommerceOrderEmail::OPTIONAL, true)) {
                throw ValidationException::withMessages(["emails.{$at}.send" => 'This e-mail always goes: your customer needs it.']);
            }

            $words = trim((string) ($email['words'] ?? '')) ?: null;
            unset($kept[$kind]);

            if (! $email['send'] || $words !== null) {
                $kept[$kind] = array_filter(['off' => ! $email['send'], 'words' => $words]);
            }
        }

        $settings = $this->settings->save($workspace, ['customer_emails' => $kept ?: null]);
        ActivityLogService::record('updated', 'Updated the eCommerce customer e-mails', $settings, ['source' => 'api']);

        return $this->list($workspace);
    }
}
