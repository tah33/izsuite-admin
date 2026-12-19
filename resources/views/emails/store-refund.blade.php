{{-- A refund made to an online order's customer (Doc 19 section 19.33 -
     Phase I2a, "refund completed"): what was refunded, what goes back and
     how, what is kept as their credit and what it took off what the order
     owed; with the order's page where there is a link to it. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $storeName }}</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f4f7; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f4f4f7; padding:32px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="560" cellspacing="0" cellpadding="0" style="max-width:560px; background-color:#ffffff; border-radius:8px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,0.08);">
                    <tr>
                        <td style="padding:20px 32px; border-bottom:1px solid #eceef1; color:#1a1a2e; font-size:16px; font-weight:600;">{{ $storeName }}</td>
                    </tr>
                    <tr>
                        <td style="padding:28px 32px 8px; color:#33354a; font-size:15px; line-height:1.6;">
                            <p style="margin:0 0 12px;">Dear {{ $refund['customer'] }},</p>
                            <p style="margin:0 0 12px;">We have refunded <strong>{{ $refund['total'] }}</strong> of your order <strong>{{ $refund['order'] }}</strong>@if ($refund['return']) for your return <strong>{{ $refund['return'] }}</strong>@endif. It covers:</p>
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
                            @if ($refund['refunded'])
                                <p style="margin:0 0 8px;"><strong>{{ $refund['refunded'] }}</strong> is paid back to you{{ $refund['method'] ? ' by '.$refund['method'] : '' }}. It may take a few days to reach you.</p>
                            @endif
                            @if ($refund['gift_cards'])
                                <p style="margin:0 0 8px;"><strong>{{ $refund['gift_cards'] }}</strong> is back on your gift {{ str_contains($refund['cards'], ',') ? 'cards' : 'card' }} {{ $refund['cards'] }}.</p>
                            @endif
                            @if ($refund['kept'])
                                <p style="margin:0 0 8px;"><strong>{{ $refund['kept'] }}</strong> is kept as credit with us: ask us to take it off your next order.</p>
                            @endif
                            @if ($refund['owed'])
                                <p style="margin:0 0 8px;"><strong>{{ $refund['owed'] }}</strong> is taken off what your order still owed.</p>
                            @endif
                        </td>
                    </tr>
                    @include('emails.partials.store-words', ['words' => $refund['words'] ?? null])
                    <tr>
                        <td style="padding:16px 32px 28px;">
                            @if ($refund['link'])
                                <a href="{{ $refund['link'] }}" style="display:inline-block; padding:10px 18px; background-color:#1d4ed8; color:#ffffff; border-radius:6px; text-decoration:none; font-size:14px; font-weight:600;">See your order</a>
                            @endif
                            <p style="margin:12px 0 0; color:#6b6f80; font-size:13px;">Questions? Reply to this e-mail{{ $supportPhone ? ' or call '.$supportPhone : '' }}.</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 32px; background-color:#f4f4f7; color:#9a9ea6; font-size:12px; text-align:center;">
                            Sent with izSuite
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
