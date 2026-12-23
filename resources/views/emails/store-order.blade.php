{{-- An online order's e-mail to its customer (Doc 19 section 19.35): what
     it is about (StoreOrderEmailWords), what was ordered and its totals, how
     it reaches them and how to pay it - received (Phase D5), with the order's
     own page; confirmed (Phase F2), with its invoice's; its payment received
     or not (Phase F3), with the invoice's once it has one; cancelled (Phase
     F4); a payment link (Phase F6a), with the link's own page; a shipment on
     its way with its tracking link, ready to collect, delivered or collected
     (Phase G1) - their payment only while it is owed before it arrives;
     digital products delivered, with their keys, links and notes, and a
     service performed (Phase G3a). --}}
@use('App\Support\EmailSentence')
@extends('emails.layouts.store')

@section('rows')
    <tr>
        <td style="padding:28px 32px 8px; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 12px;">{{ __('Dear :name,', ['name' => $order['customer']]) }}</p>
            <p style="margin:0 0 12px;">{{ EmailSentence::html($order['lead']) }}</p>
        </td>
    </tr>
    <tr>
        <td style="padding:0 32px;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px; color:#33354a;">
                @foreach ($order['lines'] as $line)
                    <tr>
                        <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $line['quantity'] }} × {{ $line['title'] }}@if ($line['options']) <span style="color:#6b6f80;">({{ $line['options'] }})</span>@endif</td>
                        <td dir="ltr" style="padding:6px 0; border-bottom:1px solid #eceef1; text-align:{{ $end }}; white-space:nowrap;">{{ $line['amount'] }}</td>
                    </tr>
                @endforeach
                @foreach ($order['totals'] as $label => $amount)
                    <tr>
                        <td style="padding:6px 0;{{ $loop->last ? ' font-weight:700;' : '' }}">{{ $label }}</td>
                        <td dir="ltr" style="padding:6px 0; text-align:{{ $end }}; white-space:nowrap;{{ $loop->last ? ' font-weight:700;' : '' }}">{{ $amount }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
    <tr>
        <td style="padding:16px 32px 0; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 8px;"><strong>{{ $order['delivery_title'] }}</strong><br>{{ EmailSentence::html($order['delivery']) }}</p>
            @if ($order['payment_shown'] ?? true)
                <p style="margin:0 0 8px;"><strong>{{ __('Payment: :method', ['method' => $order['payment']]) }}</strong><br>{{ EmailSentence::html($order['payment_note']) }}</p>
            @endif
            @if ($order['instructions'])
                <p style="margin:0 0 8px; padding:12px; background-color:#f4f4f7; border-radius:6px;">{{ EmailSentence::html($order['instructions']) }}</p>
            @endif
        </td>
    </tr>
    @include('emails.partials.store-closing', ['words' => $order['words'] ?? null, 'link' => $order['link'], 'button' => $order['button']])
@endsection
