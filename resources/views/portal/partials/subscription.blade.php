{{-- One of the customer's subscriptions on their portal (Doc 20 Phase H1):
     its plan, status and what that means for them, what it bills - each
     line and add-on - how and when. One that has ended shows only when.
     Phase H2a: then what it asks of them. Phase H3: its confirmation, as a
     PDF. --}}
<article class="card subscription" id="{{ $subscription['anchor'] }}">
    <div class="subscription__head">
        <div>
            <div class="subscription__plan">{{ $subscription['plan'] ?? 'Subscription' }}</div>
            <div class="muted">{{ $subscription['number'] }}</div>
        </div>
        <span class="badge badge--{{ $subscription['tone'] }}">{{ $subscription['status'] }}</span>
    </div>

    @if ($subscription['note'])
        <p class="subscription__note subscription__note--{{ $subscription['tone'] }}">{{ $subscription['note'] }}</p>
    @endif

    @if ($subscription['charges'])
        <p class="subscription__charges">{{ $subscription['charges'] }}</p>
    @endif

    @if ($subscription['lines'])
        <table class="lines">
            <tbody>
                @foreach ($subscription['lines'] as $line)
                    <tr>
                        <td>
                            {{ $line['name'] }}
                            @if ($line['detail'])
                                <div class="muted">{{ $line['detail'] }}</div>
                            @endif
                        </td>
                        <td class="num">{{ $line['amount'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($subscription['dates'])
        <dl class="dates">
            @foreach ($subscription['dates'] as [$label, $words])
                <div>
                    <dt>{{ $label }}</dt>
                    <dd>{{ $words }}</dd>
                </div>
            @endforeach
        </dl>
    @endif

    <a class="subscription__pdf" href="{{ $subscription['pdf'] }}">Confirmation (PDF) ›</a>

    @include('portal.partials.asks')
</article>
