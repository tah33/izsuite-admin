{{-- Where a subscription stands in time (Doc 15 section 15.13): the day it began, its trial, paid period, grace or end. Expects $subscription, with open_invoice_due_on. --}}
@if($subscription->isCurrent() && $subscription->started_on && $subscription->status !== \App\Models\Billing\WorkspaceSubscription::TRIALING)
    <span class="block">{{ __('Since :date', ['date' => $subscription->started_on->format('M d, Y')]) }}</span>
@endif
@switch($subscription->status)
    @case(\App\Models\Billing\WorkspaceSubscription::TRIALING)
        {{ __('Trial :from to :to', ['from' => $subscription->trial_starts_on?->format('M d'), 'to' => $subscription->trial_ends_on?->format('M d, Y')]) }}
        @break
    @case(\App\Models\Billing\WorkspaceSubscription::AWAITING_PAYMENT)
        {{ $subscription->open_invoice_due_on ? __('First invoice due :date', ['date' => \Illuminate\Support\Carbon::parse($subscription->open_invoice_due_on)->format('M d, Y')]) : __('Waiting for its first payment') }}
        @break
    @case(\App\Models\Billing\WorkspaceSubscription::ACTIVE)
        {{-- A trial paid before its end: the paid period waits for the trial's last day. --}}
        @if($subscription->trial_ends_on && $subscription->period_starts_on?->isFuture())
            <span class="block">{{ __('Trial until :date', ['date' => $subscription->trial_ends_on->format('M d, Y')]) }}</span>
        @endif
        {{ __('Paid :from to :to', ['from' => $subscription->period_starts_on?->format('M d'), 'to' => $subscription->period_ends_on?->format('M d, Y')]) }}
        <span class="block">{{ $subscription->cancels_at_period_end ? __('Ends after :date', ['date' => $subscription->period_ends_on?->format('M d, Y')]) : __('Renews :date', ['date' => $subscription->period_ends_on?->copy()->addDay()->format('M d, Y')]) }}</span>
        @break
    @case(\App\Models\Billing\WorkspaceSubscription::GRACE)
        {{ __('Unpaid since :date', ['date' => $subscription->period_ends_on?->copy()->addDay()->format('M d, Y')]) }}
        <span class="block text-[var(--danger)]">{{ __('Grace until :date', ['date' => $subscription->grace_ends_on?->format('M d, Y')]) }}</span>
        @break
    @default
        {{-- The day it ended is kept since Doc 13's phase; before that, the last change is the nearest known. --}}
        {{ __('Ended :date', ['date' => ($subscription->endedAs() ? $subscription->left_on : $subscription->updated_at)?->format('M d, Y')]) }}
        @if($subscription->endedAs())
            <span class="block">{{ __(ucfirst(\App\Support\SubscriptionStatus::ENDINGS[$subscription->left_as] ?? $subscription->left_as)) }}</span>
        @endif
@endswitch
