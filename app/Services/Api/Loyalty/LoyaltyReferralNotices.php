<?php

namespace App\Services\Api\Loyalty;

use App\Mail\RecordMail;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\Workspace;
use App\Repositories\User\EmailSettingRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Api\Documents\EmailSettingService;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\NotificationAudience;
use App\Services\Shared\Notifications\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Doc 21 Phase H3c: a referral's news (21.28). Its rewards are told by
 * e-mail, once they are saved, to each side given one that has an e-mail
 * address: the code, what it takes off and until when, or the points and the
 * membership they are in - under the business's sender name, replies going
 * to the business. It tells the referrer that a friend's purchase earned it,
 * never whose. One held for review is told to those who may approve it.
 */
class LoyaltyReferralNotices
{
    public function __construct(
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltyReferralGiving $giving,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
        protected Notifier $notifier,
        protected NotificationAudience $audience,
    ) {}

    /** $referral, just held for review: those who manage referrals told why, once each, as they receive Loyalty's notifications. */
    public function held(Workspace $workspace, LoyaltyReferral $referral): void
    {
        $this->notifier->send($workspace, $this->audience->withPermission($workspace, 'loyalty.referrals.manage'), new Notice(
            trigger: 'loyalty.referral_held',
            key: "loyalty.referral_held:{$referral->id}",
            title: "A referral to review: {$referral->nameOf('referred')}, referred by {$referral->nameOf('referrer')}",
            body: implode(' ', $referral->review),
            link: "/loyalty/referrals/{$referral->id}",
            subject: $referral,
            email: true,
        ));
    }

    /** Each side of $referral, just rewarded, told of what it was given, once the caller's transaction is saved. */
    public function rewarded(Workspace $workspace, LoyaltyReferral $referral): void
    {
        $given = $this->referrals->withGiven($referral);

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $reward  = $this->reward($workspace, $given->{"{$side}Coupon"}, $given->{"{$side}Entry"});
            $contact = $this->giving->contactOf($referral, $side);

            if ($reward === null || blank($contact?->email)) {
                continue;
            }

            $email = $contact->email;
            $lines = [
                "Dear {$contact->name},",
                '',
                $side === 'referrer' ? 'Thank you for referring a friend. Their first purchase has earned you a reward:' : 'Thank you for your first purchase. Coming by a friend\'s referral, it has earned you a reward:',
                '',
                ...$reward,
            ];

            DB::afterCommit(fn () => $this->send($workspace, $email, $lines));
        }
    }

    /** What one side was given, in lines: the code it was made, or the points it was posted - null for neither. */
    private function reward(Workspace $workspace, ?LoyaltyCoupon $coupon, ?LoyaltyPointEntry $entry): ?array
    {
        if ($coupon !== null) {
            $format   = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
            $currency = (string) $workspace->base_currency;

            return [
                LoyaltyCouponIssue::offer($coupon, $format, $currency).($coupon->minimum !== null ? ', on orders of '.$format->money((string) $coupon->minimum, $currency).' or more' : ''),
                "Code: {$coupon->code}",
                '',
                'It is yours alone, to use once'.($coupon->ends_on ? ', by '.$format->date($coupon->ends_on->toDateString()) : '').'.',
            ];
        }

        if ($entry !== null) {
            $membership = $entry->membership;

            return [number_format($entry->points).' bonus '.mb_strtolower($membership->programme->points_name)." in {$membership->programme->name}, as member {$membership->number}."];
        }

        return null;
    }

    /** @param  list<string>  $lines */
    private function send(Workspace $workspace, string $email, array $lines): void
    {
        try {
            $setting = $this->emailSettings->forWorkspace($workspace);
            $sender  = $this->emailSettingService->senderName($workspace, $setting);

            Mail::to($email)->queue(new RecordMail("Your referral reward from {$sender}", implode("\n", [...$lines, '', $sender]), $sender, $this->emailSettingService->replyTo($workspace, $setting), []));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
