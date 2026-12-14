{{-- What the portal asks the customer of one subscription (Doc 20 Phase
     H2a): their answer to its new price, and their confirmation of its next
     term - each with their name - and what came of the last they sent. --}}
@php($said = session('portal_said'))
@if ($said && $said['anchor'] === $subscription['anchor'])
    <p class="said said--{{ $said['done'] ? 'done' : 'refused' }}" role="status">{{ $said['message'] }}</p>
@elseif ($errors->any() && old('for') === $subscription['anchor'])
    <p class="said said--refused" role="alert">{{ $errors->first() }}</p>
@endif

@foreach (array_filter($subscription['asks']) as $kind => $ask)
    <form method="post" action="{{ $ask['url'] }}" class="ask">
        @csrf
        <input type="hidden" name="for" value="{{ $subscription['anchor'] }}">
        <p class="ask__words">{{ $ask['words'] }}</p>
        <div class="ask__row">
            <label class="ask__name">
                <span class="muted">Your name</span>
                <input type="text" name="name" value="{{ old('name') }}" maxlength="100" required autocomplete="name">
            </label>
            @if ($kind === 'price')
                <button type="submit" name="answer" value="accepted" class="ask__go">Accept</button>
                <button type="submit" name="answer" value="declined" class="ask__go ask__go--quiet">Decline</button>
            @else
                <button type="submit" class="ask__go">Renew</button>
            @endif
        </div>
    </form>
@endforeach
