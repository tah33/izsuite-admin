{{-- A return update to an online order's customer (Doc 19 section 19.33 -
     Phase I1a): what it says (StoreReturnMailer's lead), the products it is
     about, then, by its kind, what they asked; how to send them back; or
     (Phase I3) the carrier and tracking of what the business sent. --}}
@use('App\Support\EmailSentence')
@extends('emails.layouts.store')

@section('rows')
    <tr>
        <td style="padding:28px 32px 8px; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 12px;">{{ __('Dear :name,', ['name' => $return['customer']]) }}</p>
            @foreach ($return['lead'] as $said)
                <p style="margin:0 0 12px;{{ $said['written'] ? ' padding:12px; background-color:#f4f4f7; border-radius:6px;' : '' }}">{{ EmailSentence::html($said['text']) }}</p>
            @endforeach
        </td>
    </tr>
    <tr>
        <td style="padding:0 32px;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px; color:#33354a;">
                @foreach ($return['lines'] as $line)
                    <tr>
                        <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $line['quantity'] }} × {{ $line['title'] }}@if ($line['missing']) <span style="color:#b42318;">- {{ __('did not reach us') }}</span>@endif</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
    <tr>
        <td style="padding:16px 32px 0; color:#33354a; font-size:15px; line-height:1.6;">
            @if ($return['kind'] === 'return_requested')
                <p style="margin:0 0 8px;"><strong>{{ __('Why:') }}</strong> {{ $return['reason'] }}<br><strong>{{ __('You would like:') }}</strong> {{ $return['resolution'] }}</p>
                @if ($return['comments'])
                    <p style="margin:0 0 8px; white-space:pre-line;"><strong>{{ __('Your comments:') }}</strong><br>{{ $return['comments'] }}</p>
                @endif
            @elseif ($return['kind'] === 'return_approved')
                @if ($return['instructions'])
                    <p style="margin:0 0 8px; padding:12px; background-color:#f4f4f7; border-radius:6px;"><strong>{{ __('How to send them back:') }}</strong><br>{{ EmailSentence::html($return['instructions']) }}</p>
                @endif
                <p style="margin:0 0 8px;">{{ __('We will be in touch once they are back with us.') }}</p>
            @elseif ($return['carrier'] || $return['tracking'] || $return['tracking_url'])
                @if ($return['carrier'])
                    <p style="margin:0 0 8px;"><strong>{{ __('Carrier:') }}</strong> {{ $return['carrier'] }}</p>
                @endif
                @if ($return['tracking'])
                    <p style="margin:0 0 8px;"><strong>{{ __('Tracking number:') }}</strong> <span dir="ltr">{{ $return['tracking'] }}</span></p>
                @endif
                @if ($return['tracking_url'])
                    <p style="margin:0 0 8px;"><a href="{{ $return['tracking_url'] }}" style="color:#1d4ed8; font-weight:600;">{{ __('Track your parcel') }}</a></p>
                @endif
            @endif
        </td>
    </tr>
    @include('emails.partials.store-closing', ['words' => $return['words'] ?? null, 'link' => $return['link'], 'button' => __('See your order')])
@endsection
