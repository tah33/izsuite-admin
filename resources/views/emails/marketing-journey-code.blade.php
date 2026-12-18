{{-- The code a journey gave its contact (Doc 21 Phase G4c), after its e-mail's message while the code is unused and
     running: what it takes off, its least sale and its last day. Written by izSuite, not in the template, as the
     footer is. --}}
<div style="margin:22px 0 0; padding:16px 18px; border:1px solid #eceef1; border-radius:6px;">
    <p style="margin:0 0 6px; font-weight:600; color:#1a1a2e;">Your code</p>
    <p style="margin:0 0 10px; font-family:Consolas, Menlo, monospace; font-size:20px; font-weight:700; letter-spacing:1px; color:#1a1a2e;">{{ $code }}</p>
    <p style="margin:0; font-size:14px;">{{ $offer }}@if ($minimum), {{ $minimum }}@endif.</p>
    <p style="margin:6px 0 0; color:#6b6f80; font-size:13px;">Use it once{{ $until ? ', by '.$until : '' }}.</p>
</div>
