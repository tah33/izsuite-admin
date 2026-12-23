{{-- A request for a quotation's e-mail, saying it arrived (Doc 19 Phase
     H4a): its number, the products asked about, the delivery, the date
     wanted and the message - or (Phase H4e) a message's from the
     contact page: its number and the message. --}}
@use('App\Support\EmailSentence')
@extends('emails.layouts.store')

@section('rows')
    <tr>
        <td style="padding:28px 32px; color:#33354a; font-size:15px; line-height:1.6;">
            <p style="margin:0 0 12px;">{{ __('Hello :name,', ['name' => $quote['name']]) }}</p>
            <p style="margin:0 0 16px;">{{ EmailSentence::html($quote['lead']) }}</p>
            @if ($quote['kind'] === 'message')
                <p style="margin:0; white-space:pre-line;"><strong>{{ __('Your message:') }}</strong><br>{{ $quote['message'] }}</p>
            @else
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px; font-size:14px;">
                    @foreach ($quote['items'] as $item)
                        <tr>
                            <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $item['quantity'] }} × {{ $item['title'] }}</td>
                        </tr>
                    @endforeach
                </table>
                <p style="margin:0 0 6px;"><strong>{{ __('Delivered to:') }}</strong> {{ $quote['delivery'] }}</p>
                @if ($quote['required_on'])
                    <p style="margin:0 0 6px;"><strong>{{ __('Wanted by:') }}</strong> {{ $quote['required_on'] }}</p>
                @endif
                @if ($quote['message'])
                    <p style="margin:12px 0 0; white-space:pre-line;"><strong>{{ __('Your message:') }}</strong><br>{{ $quote['message'] }}</p>
                @endif
                <p style="margin:20px 0 0; color:#6b6f80; font-size:13px;">{{ __('A request for a quotation is not an order: nothing is charged until you accept our quotation.') }}</p>
            @endif
        </td>
    </tr>
@endsection
