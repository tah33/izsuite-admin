{{-- A return update to an online order's customer (Doc 19 section 19.33 -
     Phase I1a): their request received - what they asked to return, why,
     what they would like and their comments - approved, with the business's
     instructions for sending it back, or rejected with its reason; (Phase
     I1b) what they sent back received, or the return cancelled with the
     business's reason, or withdrawn; (Phase I3) a replacement or the repaired
     products on their way, with the carrier and tracking; with the order's
     page where there is a link to it. --}}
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
                            <p style="margin:0 0 12px;">Dear {{ $return['customer'] }},</p>
                            @switch ($return['kind'])
                                @case ('return_approved')
                                    <p style="margin:0 0 12px;">We have approved your return <strong>{{ $return['number'] }}</strong> for your order <strong>{{ $return['order'] }}</strong>. Please send us back:</p>
                                    @break
                                @case ('return_rejected')
                                    <p style="margin:0 0 12px;">We are sorry: we cannot accept your return request <strong>{{ $return['number'] }}</strong> for your order <strong>{{ $return['order'] }}</strong>.</p>
                                    <p style="margin:0 0 12px; padding:12px; background-color:#f4f4f7; border-radius:6px;">{!! nl2br(e($return['rejection']), false) !!}</p>
                                    <p style="margin:0 0 12px;">You asked to return:</p>
                                    @break
                                @case ('return_received')
                                    <p style="margin:0 0 12px;">We received what you sent back for your return <strong>{{ $return['number'] }}</strong> (order <strong>{{ $return['order'] }}</strong>) on {{ $return['received_on'] }}. We will be in touch about what you asked for: {{ lcfirst($return['resolution']) }}. It was for:</p>
                                    @break
                                @case ('return_cancelled')
                                    @if ($return['cancelled'])
                                        <p style="margin:0 0 12px;">We have cancelled your return <strong>{{ $return['number'] }}</strong> for your order <strong>{{ $return['order'] }}</strong>.</p>
                                        <p style="margin:0 0 12px; padding:12px; background-color:#f4f4f7; border-radius:6px;">{!! nl2br(e($return['cancelled']), false) !!}</p>
                                    @else
                                        <p style="margin:0 0 12px;">You withdrew your return request <strong>{{ $return['number'] }}</strong> for your order <strong>{{ $return['order'] }}</strong>: we will not expect anything back.</p>
                                    @endif
                                    <p style="margin:0 0 12px;">You can ask again from your order's page while its days for returns last. It was for:</p>
                                    @break
                                @case ('return_replaced')
                                    <p style="margin:0 0 12px;">We have sent you a replacement for your return <strong>{{ $return['number'] }}</strong> (order <strong>{{ $return['order'] }}</strong>) on {{ $return['sent_on'] }}, at no charge. On its way to you:</p>
                                    @break
                                @case ('return_repaired')
                                    <p style="margin:0 0 12px;">We have repaired what you sent back for your return <strong>{{ $return['number'] }}</strong> (order <strong>{{ $return['order'] }}</strong>) and sent it back to you on {{ $return['sent_on'] }}, at no charge. On its way to you:</p>
                                    @break
                                @default
                                    <p style="margin:0 0 12px;">We have your request to return products from your order <strong>{{ $return['order'] }}</strong>. Its number is <strong>{{ $return['number'] }}</strong>: we will let you know once we have looked at it. You asked to return:</p>
                            @endswitch
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:0 32px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px; color:#33354a;">
                                @foreach ($return['lines'] as $line)
                                    <tr>
                                        <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $line['quantity'] }} × {{ $line['title'] }}@if ($line['missing'] ?? false) <span style="color:#b42318;">- did not reach us</span>@endif</td>
                                    </tr>
                                @endforeach
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 32px 0; color:#33354a; font-size:15px; line-height:1.6;">
                            @if ($return['kind'] === 'return_requested')
                                <p style="margin:0 0 8px;"><strong>Why:</strong> {{ $return['reason'] }}<br><strong>You would like:</strong> {{ $return['resolution'] }}</p>
                                @if ($return['comments'])
                                    <p style="margin:0 0 8px; white-space:pre-line;"><strong>Your comments:</strong><br>{{ $return['comments'] }}</p>
                                @endif
                            @elseif ($return['kind'] === 'return_approved')
                                @if ($return['instructions'])
                                    <p style="margin:0 0 8px; padding:12px; background-color:#f4f4f7; border-radius:6px;"><strong>How to send them back</strong><br>{!! nl2br(e($return['instructions']), false) !!}</p>
                                @endif
                                <p style="margin:0 0 8px;">We will be in touch once they are back with us.</p>
                            @elseif (in_array($return['kind'], ['return_replaced', 'return_repaired'], true))
                                @if ($return['carrier'] || $return['tracking'])
                                    <p style="margin:0 0 8px;">
                                        @if ($return['carrier'])<strong>Carrier:</strong> {{ $return['carrier'] }}@endif
                                        @if ($return['carrier'] && $return['tracking'])<br>@endif
                                        @if ($return['tracking'])<strong>Tracking number:</strong> {{ $return['tracking'] }}@endif
                                    </p>
                                @endif
                                @if ($return['tracking_url'])
                                    <p style="margin:0 0 8px;"><a href="{{ $return['tracking_url'] }}" style="color:#1d4ed8; font-weight:600;">Track your parcel</a></p>
                                @endif
                            @endif
                        </td>
                    </tr>
                    @include('emails.partials.store-words', ['words' => $return['words'] ?? null])
                    <tr>
                        <td style="padding:16px 32px 28px;">
                            @if ($return['link'])
                                <a href="{{ $return['link'] }}" style="display:inline-block; padding:10px 18px; background-color:#1d4ed8; color:#ffffff; border-radius:6px; text-decoration:none; font-size:14px; font-weight:600;">See your order</a>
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
