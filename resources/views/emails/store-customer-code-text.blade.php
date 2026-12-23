{!! $storeName !!}

{!! $reset ? __('Use this code to choose a new password for your account:') : __('Use this code to verify your e-mail for your account:') !!}

{!! $code !!}

{!! trans_choice('It holds for :count minute.|It holds for :count minutes.', $minutes) !!} {!! __('If you did not ask for it, you can leave this e-mail be.') !!}

{!! __('Sent with izSuite') !!}
