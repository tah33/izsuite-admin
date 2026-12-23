@use('App\Support\EmailSentence')
{!! $storeName !!}

{!! $cart['name'] ? __('Hello :name,', ['name' => $cart['name']]) : __('Hello,') !!}

{!! __('You left these in your cart at :store. They are kept for you:', ['store' => $storeName]) !!}

@foreach ($cart['lines'] as $line)
{!! EmailSentence::named($line['quantity'].' × '.$line['title'], $line['amount']) !!}
@endforeach
{!! EmailSentence::named(__('Total'), $cart['total']) !!}

{!! __('Prices, stock and delivery are checked again at checkout.') !!}

{!! EmailSentence::named(__('Return to Your Cart'), $cart['link']) !!}

{!! __('You get this e-mail because you agreed to news and offers by e-mail from :store.', ['store' => $storeName]) !!}
{!! EmailSentence::named(__('Unsubscribe'), $cart['unsubscribe']) !!}
@if ($cart['account'])
{!! EmailSentence::named(__('Change it in your account'), $cart['account']) !!}
@endif
