{{-- Under the document its secure link opens, on the full Sales app (Doc 16
     Phase G2 - CustomerResponses::screen): the customer's answer to a sent
     quotation, and their comments. Plain forms, posted back to the link -
     the page has no scripts. Shown on screen only; its styles are
     respond-styles. --}}
<section class="respond" aria-label="Respond">
    @if (session('responded'))
        <p class="respond__note respond__note--done" role="status">{{ session('responded') }}</p>
    @endif

    @if ($errors->any())
        <p class="respond__note respond__note--error" role="alert">{{ $errors->first() }}</p>
    @endif

    @if ($screen['answer'])
        <p class="respond__note">
            {{ $screen['answer']['kind'] === 'accepted' ? 'Accepted' : 'Declined' }}{{ $screen['answer']['name'] ? ' by '.$screen['answer']['name'] : '' }} on {{ $screen['answer']['at'] }}.
        </p>
    @elseif ($screen['answerable'])
        <div class="respond__box">
            <h2>Your Answer</h2>
            <p class="respond__lead">Accept the quotation, or decline it, and {{ $screen['business'] }} is told at once.</p>

            <form method="post" action="{{ $screen['accept_url'] }}">
                @csrf
                <label>Your Name <input name="name" maxlength="100" autocomplete="name" value="{{ old('name') }}"></label>
                <button type="submit">Accept Quotation</button>
            </form>

            <details>
                <summary>Decline it instead</summary>
                <form method="post" action="{{ $screen['reject_url'] }}">
                    @csrf
                    <label>Your Name <input name="name" maxlength="100" autocomplete="name" value="{{ old('name') }}"></label>
                    <label>Why <textarea name="reason" maxlength="1000">{{ old('reason') }}</textarea></label>
                    <button type="submit" class="respond__decline">Decline Quotation</button>
                </form>
            </details>
        </div>
    @endif

    @if ($screen['commenting'])
        <div class="respond__box">
            <h2>Comments</h2>
            <p class="respond__lead">A question or a note for {{ $screen['business'] }}, about this document.</p>

            @foreach ($screen['comments'] as $comment)
                <div class="respond__comment">
                    <p>{{ $comment['body'] }}</p>
                    <span>{{ $comment['name'] ?: 'Sent' }} · {{ $comment['at'] }}</span>
                </div>
            @endforeach

            <form method="post" action="{{ $screen['comment_url'] }}">
                @csrf
                <label>Your Name <input name="name" maxlength="100" autocomplete="name" value="{{ old('name') }}"></label>
                <label>Comment <textarea name="body" maxlength="2000" required>{{ old('body') }}</textarea></label>
                <button type="submit">Send Comment</button>
            </form>
        </div>
    @endif
</section>
