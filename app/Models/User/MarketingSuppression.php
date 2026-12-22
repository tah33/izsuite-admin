<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An entry on a business's suppression list (Doc 21 section 21.7 - Phase
 * A2a): an address, a number or a contact that no marketing reaches on a
 * channel, and why. Removed only with a reason, and kept.
 */
class MarketingSuppression extends Model
{
    /** Why it is on the list => its name. */
    public const REASONS = [
        'unsubscribed' => 'Unsubscribed',
        'invalid'      => 'Invalid Address',
        'bounced'      => 'Hard Bounce',
        'complaint'    => 'Abuse Complaint',
        'blocked'      => 'Blocked',
        'legal'        => 'Legally Restricted',
    ];

    /** The reasons that make an address Invalid, not Suppressed. */
    public const INVALID = ['invalid', 'bounced'];

    /** The channels a phone number reaches. */
    public const PHONE_CHANNELS = ['sms', 'messaging', 'phone'];

    protected $fillable = [
        'workspace_id', 'channel', 'address', 'contact_id', 'reason', 'note', 'added_by', 'unsubscribe_link_id', 'removed_at', 'removed_by', 'removal_reason',
    ];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function adder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    /**
     * $address as the list keeps it on $channel: an e-mail trimmed and
     * lower-cased; a number without its spaces, dashes, brackets and dots, as
     * a contact's is compared; none for push notifications, which reach a
     * contact, not an address.
     */
    public static function normalize(string $channel, ?string $address): ?string
    {
        $address = trim((string) $address);

        if ($address === '' || $channel === 'push') {
            return null;
        }

        return $channel === 'email' ? mb_strtolower($address) : str_replace([' ', '-', '(', ')', '.'], '', $address);
    }

    /** $address as a public page shows it - its first letter, dots, then its domain - should a link to it be passed on. */
    public static function masked(string $address): string
    {
        [$name, $domain] = array_pad(explode('@', mb_strtolower(trim($address)), 2), 2, '');

        return mb_substr($name, 0, 1).str_repeat('•', max(1, min(5, mb_strlen($name) - 1))).($domain === '' ? '' : "@{$domain}");
    }

    /** How a channel's status reads with this entry: Invalid, Unsubscribed or Suppressed. */
    public function status(): string
    {
        return match (true) {
            in_array($this->reason, self::INVALID, true) => 'invalid',
            $this->reason === 'unsubscribed'             => 'unsubscribed',
            default                                      => 'suppressed',
        };
    }
}
