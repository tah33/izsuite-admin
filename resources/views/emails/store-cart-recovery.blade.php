{{-- An abandoned cart's recovery e-mail (Doc 19 Phase H3b): its products as
     last priced, the link back to the cart, and why it came - with how to
     stop such e-mails. --}}
@extends('emails.layouts.store')

@section('rows')
    <tr>
        <td style="padding:28px 32px; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 12px;">{{ $cart['name'] ? __('Hello :name,', ['name' => $cart['name']]) : __('Hello,') }}</p>
            <p style="margin:0 0 16px;">{{ __('You left these in your cart at :store. They are kept for you:', ['store' => $storeName]) }}</p>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px; font-size:14px;">
                @foreach ($cart['lines'] as $line)
                    <tr>
                        <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $line['quantity'] }} × {{ $line['title'] }}</td>
                        <td dir="ltr" style="padding:6px 0; border-bottom:1px solid #eceef1; text-align:{{ $end }}; white-space:nowrap;">{{ $line['amount'] }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td style="padding:8px 0 0; font-weight:600;">{{ __('Total') }}</td>
                    <td dir="ltr" style="padding:8px 0 0; font-weight:600; text-align:{{ $end }}; white-space:nowrap;">{{ $cart['total'] }}</td>
                </tr>
            </table>
            <p style="margin:0 0 20px; color:#6b6f80; font-size:13px;">{{ __('Prices, stock and delivery are checked again at checkout.') }}</p>
            <p style="margin:0 0 20px;">
                <a href="{{ $cart['link'] }}" style="display:inline-block; padding:10px 20px; border-radius:6px; background-color:#2563eb; color:#ffffff; text-decoration:none; font-weight:600;">{{ __('Return to Your Cart') }}</a>
            </p>
            <p style="margin:0 0 6px; color:#6b6f80; font-size:13px;">{{ __('You get this e-mail because you agreed to news and offers by e-mail from :store.', ['store' => $storeName]) }}</p>
            <p style="margin:0; color:#6b6f80; font-size:13px;">
                <a href="{{ $cart['unsubscribe'] }}" style="color:#2563eb;">{{ __('Unsubscribe') }}</a>
                @if ($cart['account'])
                    &nbsp;·&nbsp; <a href="{{ $cart['account'] }}" style="color:#2563eb;">{{ __('Change it in your account') }}</a>
                @endif
            </p>
        </td>
    </tr>
@endsection
