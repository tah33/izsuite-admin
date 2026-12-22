{{-- The page a request for feedback opens (Doc 21 Phase I1a): what it is
     about and its template's questions, answered once by the button - a link
     a mail scanner opens answers nothing - then thanks. No script: the
     choices are radio buttons, styled in partials/feedback-styles. From
     Phase I2a the page of a template's own link too ($open). --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $answered ? 'Thank You' : 'Your Feedback' }} - {{ $sender }}</title>
    @include('marketing.partials.feedback-styles')
</head>
<body>
    <main class="card">
        @if ($answered)
            <div class="done">
                <h1>{{ $already ? 'You answered it already' : 'Thank you' }}</h1>
                <p>{{ $already ? ($open ? "{$sender} has your feedback. You can give it again tomorrow." : "{$sender} has your feedback. The link takes one answer.") : $thanks }}</p>
            </div>
        @else
            <h1>How did we do?</h1>
            @if ($about)
                <p>{{ $sender }} would like your feedback on:</p>
                <p class="about">{{ $about }}</p>
            @else
                <p>{{ $sender }} would like your feedback.</p>
            @endif
            @include('marketing.partials.feedback-form')
        @endif
        <p class="powered">Powered by izSuite</p>
    </main>
</body>
</html>
