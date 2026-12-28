<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Emails stopped · CourtFlex</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #0f172a; color: #e2e8f0; font-family: 'Inter', 'Segoe UI', Arial, sans-serif; }
        main { max-width: 26rem; margin: 1.5rem; padding: 2rem; border-radius: 16px; background: #1e293b; border: 1px solid #334155; }
        h1 { margin: 1rem 0 0.5rem; font-size: 1.5rem; color: #f8fafc; }
        p { line-height: 1.6; color: #cbd5e1; }
        a { color: #6ee7b7; }
    </style>
</head>
<body>
    <main>
        <img src="{{ asset('brand/courtflex-logo-email.png') }}" alt="CourtFlex" width="200" height="35">
        <h1>Emails stopped</h1>
        <p>You won't get {{ $what }} emails from CourtFlex any more. You'll still see these updates in the app.</p>
        <p>Changed your mind? <a href="{{ $settingsUrl }}">Choose which emails you get</a>.</p>
    </main>
</body>
</html>
