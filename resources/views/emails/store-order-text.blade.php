@use('App\Support\EmailSentence')
{!! $storeName !!}

{!! __('Dear :name,', ['name' => $order['customer']]) !!}

{!! EmailSentence::text($order['lead']) !!}

@foreach ($order['lines'] as $line)
@php($product = $line['quantity'].' × '.$line['title'].($line['options'] ? " ({$line['options']})" : ''))
- {!! $line['amount'] === '' ? $product : EmailSentence::named($product, $line['amount']) !!}
@endforeach

@foreach ($order['totals'] as $label => $amount)
{!! EmailSentence::named($label, $amount) !!}
@endforeach

{!! $order['delivery_title'] !!}
{!! EmailSentence::text($order['delivery']) !!}
@if ($order['payment_shown'] ?? true)

{!! __('Payment: :method', ['method' => $order['payment']]) !!}
{!! EmailSentence::text($order['payment_note']) !!}
@endif
@if ($order['instructions'])

{!! $order['instructions'] !!}
@endif

@include('emails.partials.store-closing-text', ['words' => $order['words'] ?? null, 'link' => $order['link'], 'button' => $order['button']])

{!! __('Sent with izSuite') !!}
