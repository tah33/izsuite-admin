{{-- A code for a storefront customer (Doc 19 Phase E1): to verify their
     e-mail, or to reset their password, with how long it holds. --}}
@extends('emails.layouts.store')

@section('rows')
    <tr>
        <td style="padding:28px 32px; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 12px;">{{ $reset ? __('Use this code to choose a new password for your account:') : __('Use this code to verify your e-mail for your account:') }}</p>
            <p style="margin:0 0 16px; font-size:28px; font-weight:700; letter-spacing:6px; color:#1a1a2e;">{{ $code }}</p>
            <p style="margin:0; color:#6b6f80; font-size:13px;">{{ trans_choice('It holds for :count minute.|It holds for :count minutes.', $minutes) }} {{ __('If you did not ask for it, you can leave this e-mail be.') }}</p>
        </td>
    </tr>
@endsection
