{{-- The customer portal (Doc 20 Phase H1, section 20.28): a customer's page
     with the business, opened from their secure link without signing in -
     what they have left to pay, their subscriptions and their invoices, each
     invoice opening its own secure link to see and pay it. Built by
     CustomerPortalScreen; no scripts, nothing to send from here. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Your subscriptions - {{ $business['name'] }}</title>
    @include('portal.partials.styles')
</head>
<body>
    <main class="portal">
        <header class="card head">
            <div class="head__business">
                @if ($business['logo'])
                    <img class="head__logo" src="{{ $business['logo'] }}" alt="">
                @endif
                <div>
                    <div class="head__name">{{ $business['name'] }}</div>
                    @foreach ($business['lines'] as $line)
                        <div class="muted">{{ $line }}</div>
                    @endforeach
                </div>
            </div>
            <div class="head__customer">
                <div class="muted">Customer portal</div>
                <div class="head__who">{{ $customer }}</div>
            </div>
        </header>

        <section class="card summary {{ collect($owing)->contains(fn ($row) => $row['overdue']) ? 'summary--bad' : ($owing ? 'summary--warn' : 'summary--ok') }}">
            @forelse ($owing as $row)
                <div><strong>{{ $row['left'] }}</strong> to pay{!! $row['overdue'] ? ' - <strong>'.e($row['overdue']).'</strong> of it overdue' : '' !!}</div>
            @empty
                <div><strong>Nothing to pay</strong> - thank you.</div>
            @endforelse
            @if ($owing)
                <div class="muted">Open an invoice below to see it, how to pay it, and to tell us once you have paid.</div>
            @endif
        </section>

        <h2>Your subscriptions</h2>
        @forelse ($subscriptions as $subscription)
            @include('portal.partials.subscription', ['subscription' => $subscription])
        @empty
            <div class="card muted">You have no subscriptions with us.</div>
        @endforelse

        <h2>Your invoices</h2>
        @include('portal.partials.invoices')

        <footer class="foot muted">
            Keep this page's link to yourself: it opens without signing in.
            @if ($powered)
                <div>Powered by izSuite</div>
            @endif
        </footer>
    </main>
</body>
</html>
