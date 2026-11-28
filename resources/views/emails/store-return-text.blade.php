{!! $storeName !!}

Dear {!! $return['customer'] !!},

@switch ($return['kind'])
@case ('return_approved')
We have approved your return {!! $return['number'] !!} for your order {!! $return['order'] !!}. Please send us back:
@break
@case ('return_rejected')
We are sorry: we cannot accept your return request {!! $return['number'] !!} for your order {!! $return['order'] !!}.

{!! $return['rejection'] !!}

You asked to return:
@break
@default
We have your request to return products from your order {!! $return['order'] !!}. Its number is {!! $return['number'] !!}: we will let you know once we have looked at it. You asked to return:
@endswitch

@foreach ($return['lines'] as $line)
{!! $line['quantity'] !!} × {!! $line['title'] !!}
@endforeach

@if ($return['kind'] === 'return_requested')
Why: {!! $return['reason'] !!}
You would like: {!! $return['resolution'] !!}
@if ($return['comments'])

Your comments:
{!! $return['comments'] !!}
@endif
@elseif ($return['kind'] === 'return_approved')
@if ($return['instructions'])
How to send them back:
{!! $return['instructions'] !!}

@endif
We will be in touch once they are back with us.
@endif
@if ($return['link'])

See your order: {!! $return['link'] !!}
@endif

Questions? Reply to this e-mail{!! $supportPhone ? ' or call '.$supportPhone : '' !!}.
