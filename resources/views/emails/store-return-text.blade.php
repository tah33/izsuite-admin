@use('App\Support\EmailSentence')
{!! $storeName !!}

{!! __('Dear :name,', ['name' => $return['customer']]) !!}

@foreach ($return['lead'] as $said)
{!! EmailSentence::text($said['text']) !!}

@endforeach
@foreach ($return['lines'] as $line)
{!! $line['quantity'] !!} × {!! $line['title'] !!}{!! $line['missing'] ? ' - '.__('did not reach us') : '' !!}
@endforeach

@if ($return['kind'] === 'return_requested')
{!! __('Why:') !!} {!! $return['reason'] !!}
{!! __('You would like:') !!} {!! $return['resolution'] !!}

@if ($return['comments'])
{!! __('Your comments:') !!}
{!! $return['comments'] !!}

@endif
@elseif ($return['kind'] === 'return_approved')
@if ($return['instructions'])
{!! __('How to send them back:') !!}
{!! $return['instructions'] !!}

@endif
{!! __('We will be in touch once they are back with us.') !!}

@elseif ($return['carrier'] || $return['tracking'] || $return['tracking_url'])
@if ($return['carrier'])
{!! __('Carrier:') !!} {!! $return['carrier'] !!}
@endif
@if ($return['tracking'])
{!! __('Tracking number:') !!} {!! $return['tracking'] !!}
@endif
@if ($return['tracking_url'])
{!! EmailSentence::named(__('Track your parcel'), $return['tracking_url']) !!}
@endif

@endif
@include('emails.partials.store-closing-text', ['words' => $return['words'] ?? null, 'link' => $return['link'], 'button' => __('See your order')])
