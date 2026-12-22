{{-- What a journey's e-mail was sent about (Doc 21 Phase E3a), after its message: an abandoned cart's products, total
     and a link back to it; a subscription's plan, its trial's end or its renewal, and its amount; or, from Phase I2a, the
     request for feedback that entered them, with the button to its page. Written by izSuite, not in the template, as the
     footer is. --}}
<div style="margin:22px 0 0; padding:16px 18px; border:1px solid #eceef1; border-radius:6px;">
    @isset($cart)
        <p style="margin:0 0 10px; font-weight:600; color:#1a1a2e;">Your cart</p>
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 14px; font-size:14px;">
            @foreach ($cart['lines'] as $line)
                <tr>
                    <td style="padding:6px 0; border-bottom:1px solid #eceef1;">{{ $line['quantity'] }} × {{ $line['title'] }}</td>
                    <td style="padding:6px 0; border-bottom:1px solid #eceef1; text-align:right; white-space:nowrap;">{{ $line['amount'] }}</td>
                </tr>
            @endforeach
            <tr>
                <td style="padding:8px 0 0; font-weight:600;">Total</td>
                <td style="padding:8px 0 0; font-weight:600; text-align:right; white-space:nowrap;">{{ $cart['total'] }}</td>
            </tr>
        </table>
        <p style="margin:0 0 8px;">
            <a href="{{ $cart['link'] }}" style="display:inline-block; padding:10px 20px; border-radius:6px; background-color:#2563eb; color:#ffffff; text-decoration:none; font-weight:600;">Return to Your Cart</a>
        </p>
        <p style="margin:0; color:#6b6f80; font-size:13px;">Prices, stock and delivery are checked again at checkout.</p>
    @endisset
    @isset($subscription)
        <p style="margin:0 0 10px; font-weight:600; color:#1a1a2e;">Your subscription</p>
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px;">
            @foreach ($subscription as $label => $value)
                <tr>
                    <td style="padding:4px 0; color:#6b6f80;">{{ $label }}</td>
                    <td style="padding:4px 0; text-align:right;">{{ $value }}</td>
                </tr>
            @endforeach
        </table>
    @endisset
    @isset($feedback)
        <p style="margin:0 0 {{ $feedback['about'] ? '4px' : '14px' }}; font-weight:600; color:#1a1a2e;">Your feedback</p>
        @if ($feedback['about'])
            <p style="margin:0 0 14px; font-size:14px;">{{ $feedback['about'] }}</p>
        @endif
        <p style="margin:0 0 8px;">
            <a href="{{ $feedback['link'] }}" style="display:inline-block; padding:10px 20px; border-radius:6px; background-color:#2563eb; color:#ffffff; text-decoration:none; font-weight:600;">Give Feedback</a>
        </p>
        <p style="margin:0; color:#6b6f80; font-size:13px;">It takes a minute. The link works until {{ $feedback['last_day'] }}, for one answer.</p>
    @endisset
</div>
