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
@case ('return_received')
We received what you sent back for your return {!! $return['number'] !!} (order {!! $return['order'] !!}) on {!! $return['received_on'] !!}. We will be in touch about what you asked for: {!! lcfirst($return['resolution']) !!}. It was for:
@break
@case ('return_cancelled')
@if ($return['cancelled'])
We have cancelled your return {!! $return['number'] !!} for your order {!! $return['order'] !!}.

{!! $return['cancelled'] !!}
@else
You withdrew your return request {!! $return['number'] !!} for your order {!! $return['order'] !!}: we will not expect anything back.
@endif

You can ask again from your order's page while its days for returns last. It was for:
@break
@case ('return_replaced')
We have sent you a replacement for your return {!! $return['number'] !!} (order {!! $return['order'] !!}) on {!! $return['sent_on'] !!}, at no charge. On its way to you:
@break
@case ('return_repaired')
We have repaired what you sent back for your return {!! $return['number'] !!} (order {!! $return['order'] !!}) and sent it back to you on {!! $return['sent_on'] !!}, at no charge. On its way to you:
@break
@default
We have your request to return products from your order {!! $return['order'] !!}. Its number is {!! $return['number'] !!}: we will let you know once we have looked at it. You asked to return:
@endswitch

@foreach ($return['lines'] as $line)
{!! $line['quantity'] !!} × {!! $line['title'] !!}{!! ($line['missing'] ?? false) ? ' - did not reach us' : '' !!}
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
@elseif (in_array($return['kind'], ['return_replaced', 'return_repaired'], true))
@if ($return['carrier'])
Carrier: {!! $return['carrier'] !!}
@endif
@if ($return['tracking'])
Tracking number: {!! $return['tracking'] !!}
@endif
@if ($return['tracking_url'])
Track your parcel: {!! $return['tracking_url'] !!}
@endif
@endif
@if (! empty($return['words']))

{!! $return['words'] !!}
@endif
@if ($return['link'])

See your order: {!! $return['link'] !!}
@endif

Questions? Reply to this e-mail{!! $supportPhone ? ' or call '.$supportPhone : '' !!}.
