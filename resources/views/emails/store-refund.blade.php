{{-- A refund to an online order's customer (Doc 19 section 19.33 - Phase
     I2a): what was refunded, what is paid back and how, what is back on their
     gift cards, kept as their credit, or taken off what the order still owed
     (StoreRefundMailer). --}}
@use('App\Support\EmailSentence')
@extends('emails.layouts.store')

@section('rows')
    <tr>
        <td style="padding:28px 32px 8px; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 12px;">{{ __('Dear :name,', ['name' => $refund['customer']]) }}</p>
            <p style="margin:0 0 12px;">{{ EmailSentence::html($refund['lead']) }}</p>
        </td>
    </tr>
    <tr>
        <td style="padding:0 32px;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px; color:#33354a;">
                @foreach ($refund['lines'] as $line)
                    <tr>
                        <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $line['quantity'] }} × {{ $line['title'] }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
    <tr>
        <td style="padding:16px 32px 0; color:#33354a; font-size:15px; line-height:1.6;">
            @foreach ($refund['went'] as $said)
                <p style="margin:0 0 8px;">{{ EmailSentence::html($said) }}</p>
            @endforeach
        </td>
    </tr>
    @include('emails.partials.store-closing', ['words' => $refund['words'] ?? null, 'link' => $refund['link'], 'button' => __('See your order')])
@endsection
