@use('App\Support\EmailSentence')
{!! $storeName !!}

{!! __('Dear :name,', ['name' => $refund['customer']]) !!}

{!! EmailSentence::text($refund['lead']) !!}

@foreach ($refund['lines'] as $line)
{!! $line['quantity'] !!} × {!! $line['title'] !!}
@endforeach

@foreach ($refund['went'] as $said)
{!! EmailSentence::text($said) !!}
@endforeach

@include('emails.partials.store-closing-text', ['words' => $refund['words'] ?? null, 'link' => $refund['link'], 'button' => __('See your order')])
