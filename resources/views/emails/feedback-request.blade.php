{{-- What an e-mail asking for feedback says (Doc 21 Phase I1a), inside the
     frame every marketing e-mail has: the template's words, what it is about,
     the button to the page that takes the answer, and until when it works. --}}
@foreach ($paragraphs as $paragraph)
    <p>{!! nl2br(e($paragraph)) !!}</p>
@endforeach
@if ($about)
    <p style="padding:10px 14px; border-left:3px solid #d8dce3; color:#1a1a2e;">{{ $about }}</p>
@endif
<p style="margin:20px 0;">
    <a href="{{ $link }}" style="display:inline-block; padding:10px 20px; border-radius:6px; background-color:#2563eb; color:#ffffff; text-decoration:none; font-weight:600;">Give Feedback</a>
</p>
<p style="margin:0; color:#6b6f80; font-size:13px;">It takes a minute. The link works until {{ $last_day }}, for one answer.</p>
