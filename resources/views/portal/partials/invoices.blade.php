{{-- The customer's invoices on their portal (Doc 20 Phase H1): the latest
     first, each with its total, what is left to pay and when it is due, and
     opening its own secure link - to see it, how to pay it, and tell the
     business once paid. --}}
<div class="card invoices">
    @forelse ($invoices as $invoice)
        <a class="invoice" href="{{ $invoice['url'] }}">
            <div class="invoice__main">
                <div class="invoice__number">{{ $invoice['number'] }}</div>
                <div class="muted">
                    {{ $invoice['date'] }}@if ($invoice['for']) · {{ $invoice['for'] }}@endif
                </div>
            </div>
            <div class="invoice__money">
                <div class="num">{{ $invoice['total'] }}</div>
                @if ($invoice['left'] && $invoice['left'] !== $invoice['total'])
                    <div class="muted num">{{ $invoice['left'] }} to pay</div>
                @endif
            </div>
            <div class="invoice__state">
                <span class="badge badge--{{ $invoice['tone'] }}">{{ $invoice['status'] }}</span>
                @if ($invoice['left'] && $invoice['due'])
                    <div class="muted">Due {{ $invoice['due'] }}</div>
                @endif
            </div>
            <div class="invoice__go">{{ $invoice['left'] ? 'View and pay' : 'View' }} ›</div>
        </a>
    @empty
        <div class="muted">No invoices yet.</div>
    @endforelse
    @if ($more)
        <div class="muted invoices__more">and {{ $more }} earlier {{ $more === 1 ? 'invoice' : 'invoices' }} - ask us for {{ $more === 1 ? 'it' : 'them' }}.</div>
    @endif
</div>
