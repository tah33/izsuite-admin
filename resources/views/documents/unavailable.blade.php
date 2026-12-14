{{-- What a secure link opens once it no longer works - revoked, its
     document voided or cancelled, or never a link at all: the same page for
     each, so a link's past is not given away. Doc 20 Phase H1: a customer
     portal's link too ($portal). --}}
@php($portal = $portal ?? false)
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $portal ? 'Page unavailable' : 'Document unavailable' }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box; background: #eef0f3; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1f2937; }
        .card { max-width: 440px; padding: 32px; border-radius: 8px; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .08); text-align: center; }
        h1 { margin: 0 0 8px; font-size: 18px; }
        p { margin: 0; color: #6b7280; font-size: 14px; line-height: 1.6; }
        .powered { margin-top: 20px; font-size: 12px; color: #9ca3af; }
    </style>
</head>
<body>
    <div class="card">
        @if ($portal)
            <h1>This page is no longer available</h1>
            <p>The link may have been withdrawn. Please ask the business that sent it for a new link.</p>
        @else
            <h1>This document is no longer available</h1>
            <p>The link may have been withdrawn or have expired, or the document cancelled. Please ask the business that sent it for a new link.</p>
        @endif
        <p class="powered">Powered by izSuite</p>
    </div>
</body>
</html>
