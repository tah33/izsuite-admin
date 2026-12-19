{!! $storeName !!}

Dear {!! $refund['customer'] !!},

We have refunded {!! $refund['total'] !!} of your order {!! $refund['order'] !!}{!! $refund['return'] ? ' for your return '.$refund['return'] : '' !!}. It covers:

@foreach ($refund['lines'] as $line)
{!! $line['quantity'] !!} × {!! $line['title'] !!}
@endforeach

@if ($refund['refunded'])
{!! $refund['refunded'] !!} is paid back to you{!! $refund['method'] ? ' by '.$refund['method'] : '' !!}. It may take a few days to reach you.
@endif
@if ($refund['gift_cards'])
{!! $refund['gift_cards'] !!} is back on your gift {!! str_contains($refund['cards'], ',') ? 'cards' : 'card' !!} {!! $refund['cards'] !!}.
@endif
@if ($refund['kept'])
{!! $refund['kept'] !!} is kept as credit with us: ask us to take it off your next order.
@endif
@if ($refund['owed'])
{!! $refund['owed'] !!} is taken off what your order still owed.
@endif
@if (! empty($refund['words']))

{!! $refund['words'] !!}
@endif
@if ($refund['link'])

See your order: {!! $refund['link'] !!}
@endif

Questions? Reply to this e-mail{!! $supportPhone ? ' or call '.$supportPhone : '' !!}.
