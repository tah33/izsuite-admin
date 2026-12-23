@use('App\Support\EmailSentence')
{!! $storeName !!}

{!! __('Hello :name,', ['name' => $quote['name']]) !!}

{!! EmailSentence::text($quote['lead']) !!}

@if ($quote['kind'] === 'message')
{!! __('Your message:') !!}
{!! $quote['message'] !!}
@else
@foreach ($quote['items'] as $item)
{!! $item['quantity'] !!} × {!! $item['title'] !!}
@endforeach

{!! __('Delivered to:') !!} {!! $quote['delivery'] !!}
@if ($quote['required_on'])
{!! __('Wanted by:') !!} {!! $quote['required_on'] !!}
@endif
@if ($quote['message'])

{!! __('Your message:') !!}
{!! $quote['message'] !!}
@endif

{!! __('A request for a quotation is not an order: nothing is charged until you accept our quotation.') !!}
@endif
