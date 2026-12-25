<?php

namespace App\Services\Billing;

use App\Mail\SubscriptionNoticeMail;
use App\Models\Billing\Package;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\User\Workspace;
use App\Repositories\Billing\PackageRepository;
use App\Repositories\User\WorkspaceBillingRepository;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\NotificationAudience;
use App\Services\Shared\Notifications\Notifier;
use App\Services\User\Workspaces\PackageChangeImpact;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;

/**
 * What a business is told about its izSuite subscription (Doc 13 section
 * 19): by e-mail to its billing e-mail and its owner, and in the app to
 * those who manage the subscription, but the one who did it.
 *
 * The daily cycle's reminders go once a day. A change of plan is told each
 * time: moved up, with the apps it may turn on now; a move down or a
 * cancellation planned, with what turns off then, and either undone - in the
 * app only - and moved down, as it happens. One an izSuite admin plans is
 * told by the admin's own message, with its reason (SubscriptionAdminService).
 */
class SubscriptionNotices
{
    private const PAGE = '/settings?tab=subscription';

    public function __construct(
        private WorkspaceBillingRepository $billingDetails,
        private NotificationAudience $audience,
        private Notifier $notifier,
        private BusinessCalendar $calendar,
        private PackageRepository $packages,
        private PackageChangeImpact $impact,
    ) {}

    /** One of the daily cycle's - a trial ending, a day of grace, the end - or a new price: $details is what SubscriptionNoticeMail says. */
    public function send(Workspace $workspace, string $kind, array $details): void
    {
        $invoice = isset($details['invoice']) ? "Invoice {$details['invoice']}, {$details['total']}.".(! empty($details['declined']) ? " {$details['declined']}" : '') : null;

        // In the app once a day each (Doc 14 section 15).
        $this->both($workspace, $kind, $details, $invoice, $this->calendar->today($workspace)->toDateString());
    }

    /** Moved up from $from, $fromCycle: on $subscription's plan now, its invoice paid. */
    public function upgraded(Workspace $workspace, Package $from, string $fromCycle, WorkspaceSubscription $subscription): void
    {
        $to    = $subscription->package;
        $until = $subscription->period_ends_on->format('j M Y');
        $plan  = $this->named($to, $subscription->cycle, $from);
        $was   = $this->named($from, $fromCycle, $to);

        $this->change($workspace, SubscriptionNoticeMail::UPGRADED, ['plan' => $plan, 'from' => $was, 'until' => $until], [
            "{$workspace->name} has moved from {$was} to {$plan}, paid until {$until}.",
            $this->ready($from, $to),
        ]);
    }

    /** A move down to $to, $cycle, planned by the business for $on - with what it turns off then ($apps, PackageChangeImpact). */
    public function downgradePlanned(Workspace $workspace, Package $from, string $fromCycle, Package $to, string $cycle, string $on, array $apps): void
    {
        $plan = $this->named($to, $cycle, $from);
        $was  = $this->named($from, $fromCycle, $to);
        $off  = $this->names($apps);

        $this->change($workspace, SubscriptionNoticeMail::DOWNGRADE_SCHEDULED, ['plan' => $plan, 'from' => $was, 'on' => $on, 'apps' => $off], [
            "As asked, {$workspace->name} moves from {$was} to {$plan} on {$on}, when its paid period ends. Until then nothing changes, and you can undo it on your Subscription page.",
            $off ? "Turned off with the move: {$off}. Everything you recorded in them is kept." : null,
        ]);
    }

    /** Moved down from $from, $fromCycle, to $to, as the paid period ended - $apps, read before the move, turned off with it. */
    public function downgraded(Workspace $workspace, Package $from, string $fromCycle, Package $to, string $cycle, array $apps): void
    {
        $plan = $this->named($to, $cycle, $from);
        $was  = $this->named($from, $fromCycle, $to);

        $this->change($workspace, SubscriptionNoticeMail::DOWNGRADED, ['plan' => $plan, 'from' => $was, 'apps' => $this->names($apps)], [
            "{$workspace->name} has moved from {$was} to {$plan}, as its paid period ended.",
            $this->off($apps),
        ]);
    }

    /** The end of the paid plan planned by the business, for when its period ends. */
    public function cancellationPlanned(Workspace $workspace, WorkspaceSubscription $subscription): void
    {
        $plan    = $subscription->package->name;
        $until   = $subscription->period_ends_on->format('j M Y');
        $starter = $this->packages->starter();
        $off     = $starter ? $this->names($this->impact->apps($workspace, $starter)) : null;

        $this->change($workspace, SubscriptionNoticeMail::CANCELLATION_SCHEDULED, ['plan' => $plan, 'until' => $until, 'apps' => $off], [
            "As asked, {$workspace->name} keeps {$plan} until {$until}, and nothing more is charged. The day after, it moves to Billing Starter, the free plan. Until then you can undo it on your Subscription page.",
            $off ? "Turned off then: {$off}. Everything you recorded in them is kept." : null,
        ]);
    }

    /** Put on another plan by izSuite, by hand, outside any subscription - $apps, read before the move, turned off with it. */
    public function movedByIzSuite(Workspace $workspace, ?Package $from, Package $to, array $apps): void
    {
        $down = $from !== null && $to->rank < $from->rank;
        $was  = $from?->name ?? 'no plan';

        $this->change($workspace, $down ? SubscriptionNoticeMail::DOWNGRADED : SubscriptionNoticeMail::UPGRADED, ['plan' => $to->name, 'from' => $was, 'until' => null, 'apps' => $this->names($apps)], [
            "izSuite has moved {$workspace->name} from {$was} to {$to->name}.",
            $down ? $this->off($apps) : $this->ready($from, $to),
        ]);
    }

    /** A move down or a cancellation undone: $plan carries on. In the app only. */
    public function carriesOn(Workspace $workspace, string $plan, string $undone): void
    {
        $this->tell($workspace, new Notice(
            trigger: 'subscription.change_undone',
            key: "subscription.change_undone:{$workspace->id}:".$this->moment(),
            title: "{$plan} carries on",
            body: "{$undone} was undone: nothing changes, and it renews as before.",
            link: self::PAGE,
        ));
    }

    /** $notice in the app for the business's users with Manage Subscription - not the one who did it. */
    public function tell(Workspace $workspace, Notice $notice): void
    {
        $this->notifier->send($workspace, $this->audience->withPermission($workspace, 'settings.subscription'), $notice, auth()->user());
    }

    /** @return list<string> the billing e-mail and the owner's, once each */
    public function recipients(Workspace $workspace, ?string $billingEmail): array
    {
        return collect([$billingEmail, $workspace->user?->email])->filter()->unique()->values()->all();
    }

    /** @param  list<?string>  $lines what the e-mail says, a paragraph each; the notice in the app says the same */
    private function change(Workspace $workspace, string $kind, array $details, array $lines): void
    {
        $lines = array_values(array_filter($lines));

        $this->both($workspace, $kind, [...$details, 'lines' => $lines], implode(' ', $lines), $this->moment());
    }

    private function both(Workspace $workspace, string $kind, array $details, ?string $body, string $once): void
    {
        $to   = $this->recipients($workspace, $this->billingDetails->for($workspace)?->email);
        $mail = new SubscriptionNoticeMail($kind, [...$details, 'business' => $workspace->name]);

        if ($to) {
            Mail::to($to)->queue($mail);
        }

        $this->tell($workspace, new Notice(
            trigger: "subscription.{$kind}",
            key: "subscription.{$kind}:{$workspace->id}:{$once}",
            title: $mail->envelope()->subject,
            body: $body,
            link: self::PAGE,
        ));
    }

    /** "Premium" - or, of the same plan on another cycle, "Standard, yearly". */
    private function named(Package $package, string $cycle, Package $other): string
    {
        return $package->id === $other->id ? "{$package->name}, {$cycle}" : $package->name;
    }

    /** The apps $to adds, to turn on: none goes on by itself (Doc 13 section 13). */
    private function ready(?Package $from, Package $to): ?string
    {
        $added = Arr::join($this->packages->appsAdded($from, $to), ', ', ' and ');

        return $added === '' ? null : "Ready to turn on now, in the Apps Center: {$added}. None of them turns on by itself.";
    }

    /** @param  list<array{name: string, lite: ?string}>  $apps */
    private function off(array $apps): ?string
    {
        $names = $this->names($apps);

        return $names ? "Turned off with the move: {$names}. Everything you recorded in them is kept, and they can be turned on again on a plan that has them." : null;
    }

    /** "Point of Sale, CRM and Sales (back to Sales Lite)" - null for no apps. */
    private function names(array $apps): ?string
    {
        return Arr::join(array_map(fn (array $app) => $app['lite'] ? "{$app['name']} (back to {$app['lite']})" : $app['name'], $apps), ', ', ' and ') ?: null;
    }

    /** Now, for a notice of something done, which may be done again the same day. */
    private function moment(): string
    {
        return now()->format('YmdHisv');
    }
}
