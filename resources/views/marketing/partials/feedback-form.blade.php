{{-- The questions of a request for feedback (Doc 21 Phase I1a), as its
     template asks them: each may be left out, but not all of them. On a
     template's own link's page ($open, Phase I2a) they may say who they are. --}}
@php($satisfaction = \App\Models\User\FeedbackAnswer::SATISFACTION)
<form method="post" action="{{ $action }}">
    @csrf

    @if ($errors->any())
        <div class="error" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (in_array('rating', $questions, true))
        <fieldset>
            <legend>How would you rate it?</legend>
            <div class="choices stars">
                @foreach (range(1, 5) as $stars)
                    <label>
                        <input type="radio" name="rating" value="{{ $stars }}" aria-label="{{ $stars }} {{ $stars === 1 ? 'star' : 'stars' }}" @checked((string) old('rating') === (string) $stars)>
                        <span class="star" aria-hidden="true">&#9733;</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif

    @if (in_array('csat', $questions, true))
        <fieldset>
            <legend>How satisfied were you?</legend>
            <div class="choices words">
                @foreach ($satisfaction as $score => $words)
                    <label>
                        <input type="radio" name="csat" value="{{ $score }}" @checked((string) old('csat') === (string) $score)>
                        <span>{{ $score === 3 ? 'Neither Satisfied nor Unsatisfied' : $words }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif

    @if (in_array('nps', $questions, true))
        <fieldset>
            <legend>How likely are you to recommend {{ $sender }} to a friend?</legend>
            <div class="choices numbers">
                @foreach (range(0, 10) as $score)
                    <label>
                        <input type="radio" name="nps" value="{{ $score }}" @checked((string) old('nps') === (string) $score)>
                        <span>{{ $score }}</span>
                    </label>
                @endforeach
            </div>
            <p class="ends"><span>0 - not at all likely</span><span>10 - extremely likely</span></p>
        </fieldset>
    @endif

    @if (in_array('comment', $questions, true))
        <div class="field">
            <label for="comment">What would you like to tell us?</label>
            <textarea id="comment" name="comment" rows="4" maxlength="{{ \App\Models\User\FeedbackAnswer::MAX_COMMENT }}">{{ old('comment') }}</textarea>
        </div>
    @endif

    @if ($open)
        @include('marketing.partials.feedback-giver')
    @elseif (in_array('follow_up', $questions, true))
        <fieldset>
            <legend>May we contact you about it?</legend>
            <div class="choices yes-no">
                @foreach (['1' => 'Yes', '0' => 'No'] as $value => $words)
                    <label>
                        <input type="radio" name="may_contact" value="{{ $value }}" @checked(old('may_contact') !== null && (string) old('may_contact') === (string) $value)>
                        <span>{{ $words }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif

    @if ($anonymous)
        <label class="anonymous">
            <input type="checkbox" name="anonymous" value="1" @checked(old('anonymous'))>
            <span>
                <b>Leave out my name</b>
                <small>Your answer is then kept without your name{{ $which ? " or which {$which} it is about" : '' }}. {{ $sender }} sees that you answered, but not which answer is yours, and cannot get back to you about it.</small>
            </span>
        </label>
    @endif

    <button type="submit">Send Feedback</button>
    <p class="small">You can leave a question out. Your feedback goes to {{ $sender }}{{ $open ? ', without your name unless you give it,' : '' }} and is not published.</p>
</form>
