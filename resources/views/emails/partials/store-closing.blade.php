{{-- How an order's, return's or refund's e-mail ends: the business's own
     $words for its kind (store-words), its $button to $link while there is
     one, and how to ask about it. --}}
@use('App\Support\EmailSentence')
@include('emails.partials.store-words', ['words' => $words])
<tr>
    <td style="padding:16px 32px 28px;">
        @if ($link)
            <a href="{{ $link }}" style="display:inline-block; padding:10px 18px; background-color:#1d4ed8; color:#ffffff; border-radius:6px; text-decoration:none; font-size:14px; font-weight:600;">{{ $button }}</a>
        @endif
        <p style="margin:12px 0 0; color:#6b6f80; font-size:13px;">{{ $supportPhone ? EmailSentence::html(__('Questions? Reply to this e-mail or call :phone.', ['phone' => EmailSentence::code($supportPhone)])) : __('Questions? Reply to this e-mail.') }}</p>
    </td>
</tr>
