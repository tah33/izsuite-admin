{{-- A marketing e-mail (Doc 21 Phase C1a): a template's message, its variables
     filled, under the business's name - then why it came, how to stop such
     e-mails, and who sent it (21.14's unsubscribe section and business
     identification), which every one carries. The message is rich text kept
     by App\Support\RichText::email(), its values escaped as filled. --}}
<!DOCTYPE html>
<html lang="{{ $language }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subject }}</title>
    <style>
        .campaign-message h2 { margin: 0 0 12px; font-size: 20px; line-height: 1.3; color: #1a1a2e; }
        .campaign-message h3 { margin: 0 0 10px; font-size: 17px; line-height: 1.35; color: #1a1a2e; }
        .campaign-message p { margin: 0 0 14px; }
        .campaign-message ul, .campaign-message ol { margin: 0 0 14px; padding-left: 22px; }
        .campaign-message a { color: #2563eb; }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f4f4f7; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f4f4f7; padding:32px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="560" cellspacing="0" cellpadding="0" style="width:100%; max-width:560px; background-color:#ffffff; border-radius:8px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,0.08);">
                    <tr>
                        <td style="padding:20px 32px; border-bottom:1px solid #eceef1; color:#1a1a2e; font-size:16px; font-weight:600;">{{ $sender }}</td>
                    </tr>
                    <tr>
                        <td class="campaign-message" style="padding:28px 32px; color:#33354a; font-size:15px; line-height:1.6;">
                            {!! $body !!}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 32px; border-top:1px solid #eceef1; color:#6b6f80; font-size:13px; line-height:1.5;">
                            <p style="margin:0 0 8px;">{{ $why ?? 'You get this e-mail because you agreed to '.($purpose ?? 'news and offers')." by e-mail from {$sender}." }} To stop them, <a href="{{ $unsubscribe }}" style="color:#2563eb;">unsubscribe</a>.</p>
                            <p style="margin:0;">{{ $identity['name'] }}@if ($identity['address']) · {{ $identity['address'] }}@endif</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 32px; background-color:#f4f4f7; color:#9a9ea6; font-size:12px; text-align:center;">
                            Sent with izSuite
                        </td>
                    </tr>
                </table>
                @if (! empty($pixel))
                    {{-- Doc 21 Phase D1: its open, an estimate (21.16) --}}
                    <img src="{{ $pixel }}" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">
                @endif
            </td>
        </tr>
    </table>
</body>
</html>
