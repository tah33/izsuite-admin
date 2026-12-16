{{-- Confirming a subscription to a business's marketing e-mails (Doc 21
     Phase A2c): asked first - a link a mail scanner opens confirms
     nothing - then done. The address is shown masked, should the link be
     passed on. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $confirmed ? 'Subscribed' : 'Confirm Subscription' }} - {{ $sender }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box; background: #eef0f3; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #1f2937; }
        .card { max-width: 440px; width: 100%; padding: 32px; border-radius: 8px; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .08); text-align: center; box-sizing: border-box; }
        h1 { margin: 0 0 12px; font-size: 20px; line-height: 1.3; }
        p { margin: 0 0 12px; color: #4b5563; font-size: 15px; line-height: 1.6; }
        .address { color: #1f2937; font-weight: 600; word-break: break-all; }
        .small { font-size: 13px; color: #6b7280; }
        form { margin: 20px 0 8px; }
        button { padding: 10px 24px; border: 0; border-radius: 6px; background: #2563eb; color: #fff; font-size: 15px; font-weight: 600; cursor: pointer; }
        button:hover { background: #1d4ed8; }
        .powered { margin: 20px 0 0; font-size: 12px; color: #9ca3af; }
    </style>
</head>
<body>
    <main class="card">
        @if ($confirmed)
            <h1>{{ $already ? 'You confirmed it already' : 'You are subscribed' }}</h1>
            <p><span class="address">{{ $address }}</span> gets news and offers by e-mail from {{ $sender }}.</p>
            <p class="small">Each of them has a link to unsubscribe.</p>
        @else
            <h1>Get {{ $sender }}'s news and offers?</h1>
            <p>Confirm that <span class="address">{{ $address }}</span> may get news and offers by e-mail from {{ $sender }}.</p>
            <form method="post" action="{{ route('marketing.confirm.store', $token, false) }}">
                @csrf
                <button type="submit">Confirm Subscription</button>
            </form>
            <p class="small">Did not ask for them? Close this page: you get none.</p>
        @endif
        <p class="powered">Powered by izSuite</p>
    </main>
</body>
</html>
