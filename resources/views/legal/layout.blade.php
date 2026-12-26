<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="index,follow">
    <title>@yield('title') | {{ $businessName }}</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f6f8f8; color: #18211f; font-family: Arial, Helvetica, sans-serif; line-height: 1.6; }
        main { width: min(880px, calc(100% - 32px)); margin: 36px auto; padding: 32px; background: #fff; border: 1px solid #dce4e0; border-radius: 16px; box-shadow: 0 8px 24px rgba(24, 33, 31, .06); }
        header { padding-bottom: 20px; border-bottom: 1px solid #e5ebe8; }
        h1 { margin: 0 0 8px; font-size: clamp(28px, 5vw, 40px); line-height: 1.15; }
        h2 { margin: 30px 0 8px; font-size: 21px; line-height: 1.3; }
        p, li { font-size: 16px; }
        a { color: #075f55; font-weight: 600; }
        .muted { color: #596660; margin: 0; }
        .notice { margin-top: 24px; padding: 16px; border-left: 4px solid #e97700; background: #fff8ef; border-radius: 6px; }
        footer { margin-top: 34px; padding-top: 20px; border-top: 1px solid #e5ebe8; color: #596660; font-size: 14px; }
        @media (max-width: 600px) { main { margin: 16px auto; padding: 24px; border-radius: 12px; } }
    </style>
</head>
<body>
    <main>
        <header>
            <h1>@yield('heading')</h1>
            <p class="muted">{{ $businessName }} · Last updated: November 2, 2026</p>
        </header>

        @yield('content')

        <footer>
            <a href="{{ route('privacy-policy') }}">Privacy Policy</a>
            · <a href="{{ route('terms-of-service') }}">Terms of Service</a>
            · <a href="{{ route('account-deletion') }}">Delete Account</a>
        </footer>
    </main>
</body>
</html>
