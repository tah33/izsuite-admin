{{-- store-closing, in the text of the e-mail. --}}
@use('App\Support\EmailSentence')
@if (! empty($words))
{!! $words !!}

@endif
@if ($link)
{!! EmailSentence::named($button, $link) !!}

@endif
{!! $supportPhone ? EmailSentence::text(__('Questions? Reply to this e-mail or call :phone.', ['phone' => EmailSentence::code($supportPhone)])) : __('Questions? Reply to this e-mail.') !!}
