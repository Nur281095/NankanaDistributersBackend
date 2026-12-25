<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ $businessName }} — order products easily through our mobile app.">
    <title>{{ $businessName }} | Ordering made simple</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f5f8f7; color: #15241f; font-family: Arial, Helvetica, sans-serif; line-height: 1.5; }
        a { color: inherit; }
        .wrap { width: min(1120px, calc(100% - 40px)); margin: 0 auto; }
        header { background: #fff; border-bottom: 1px solid #e3ebe7; }
        .nav { min-height: 76px; display: flex; align-items: center; justify-content: space-between; gap: 24px; }
        .brand { display: flex; align-items: center; gap: 11px; font-size: 20px; font-weight: 800; text-decoration: none; }
        .brand-mark { width: 36px; height: 36px; display: grid; place-items: center; border-radius: 10px; background: #075f55; color: #fff; font-size: 18px; }
        .admin-link { padding: 10px 16px; border: 1px solid #b9d0c8; border-radius: 9px; color: #075f55; font-size: 14px; font-weight: 700; text-decoration: none; }
        .hero { padding: 82px 0 70px; background: radial-gradient(circle at 86% 12%, #d8eee5 0, transparent 29%), linear-gradient(135deg, #f7fbf9, #eaf4ef); }
        .hero-grid { display: grid; grid-template-columns: 1.2fr .8fr; align-items: center; gap: 64px; }
        .eyebrow { margin: 0 0 14px; color: #087264; font-size: 14px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
        h1 { max-width: 680px; margin: 0; font-size: clamp(42px, 6vw, 68px); line-height: 1.05; letter-spacing: -.04em; }
        .lead { max-width: 600px; margin: 22px 0 0; color: #4d5c55; font-size: clamp(18px, 2.3vw, 21px); }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 32px; }
        .button { display: inline-block; padding: 14px 20px; border-radius: 10px; font-weight: 800; text-decoration: none; }
        .button-primary { background: #075f55; color: #fff; box-shadow: 0 9px 20px rgba(7, 95, 85, .2); }
        .button-secondary { border: 1px solid #a9c6bc; color: #075f55; background: #fff; }
        .card { padding: 28px; border: 1px solid #d6e5de; border-radius: 20px; background: rgba(255,255,255,.84); box-shadow: 0 18px 45px rgba(35, 68, 54, .1); }
        .card h2 { margin: 0; font-size: 22px; }
        .steps { display: grid; gap: 18px; margin: 24px 0 0; padding: 0; list-style: none; }
        .step { display: flex; align-items: flex-start; gap: 13px; }
        .number { flex: 0 0 28px; height: 28px; display: grid; place-items: center; border-radius: 50%; background: #d8eee5; color: #075f55; font-size: 14px; font-weight: 800; }
        .step strong { display: block; font-size: 16px; }
        .step span { color: #5a6962; font-size: 14px; }
        .info { padding: 65px 0; background: #fff; }
        .info h2 { margin: 0; font-size: clamp(28px, 4vw, 40px); letter-spacing: -.025em; }
        .info p { max-width: 670px; color: #56655e; font-size: 17px; }
        .tiles { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; margin-top: 34px; }
        .tile { padding: 24px; border: 1px solid #dce7e2; border-radius: 14px; }
        .tile b { display: block; margin-bottom: 7px; color: #075f55; font-size: 18px; }
        .tile span { color: #5a6962; font-size: 15px; }
        footer { padding: 30px 0; color: #5b6963; background: #eef4f1; font-size: 14px; }
        .footer-content { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 16px; }
        .footer-links { display: flex; flex-wrap: wrap; gap: 16px; }
        .footer-links a { color: #075f55; font-weight: 700; }
        @media (max-width: 760px) { .wrap { width: min(100% - 32px, 1120px); } .hero { padding: 60px 0; } .hero-grid { grid-template-columns: 1fr; gap: 34px; } .tiles { grid-template-columns: 1fr; } .card { padding: 24px; } }
    </style>
</head>
<body>
    <header>
        <div class="wrap nav">
            <a class="brand" href="{{ url('/') }}"><span class="brand-mark">A</span><span>{{ $businessName }}</span></a>
            <a class="admin-link" href="{{ url('/admin') }}">Admin sign in</a>
        </div>
    </header>

    <main>
        <section class="hero">
            <div class="wrap hero-grid">
                <div>
                    <p class="eyebrow">Nankana Sahib</p>
                    <h1>Everyday products, simply ordered.</h1>
                    <p class="lead">{{ $businessName }} helps customers browse products, place orders, and track them from one convenient mobile app.</p>
                    <div class="actions">
                        <a class="button button-primary" href="mailto:{{ $supportEmail }}">Contact support</a>
                        <a class="button button-secondary" href="{{ route('privacy-policy') }}">Privacy policy</a>
                    </div>
                </div>
                <aside class="card" aria-label="How to order">
                    <h2>How it works</h2>
                    <ol class="steps">
                        <li class="step"><span class="number">1</span><div><strong>Browse products</strong><span>Find the products you need in the mobile app.</span></div></li>
                        <li class="step"><span class="number">2</span><div><strong>Place your order</strong><span>Add items to cart and select your delivery details.</span></div></li>
                        <li class="step"><span class="number">3</span><div><strong>Stay updated</strong><span>Follow your order status from confirmation to delivery.</span></div></li>
                    </ol>
                </aside>
            </div>
        </section>

        <section class="info">
            <div class="wrap">
                <h2>A straightforward way to order.</h2>
                <p>Our mobile ordering service is built to make regular purchasing easier for local customers and shopkeepers.</p>
                <div class="tiles">
                    <div class="tile"><b>Product catalogue</b><span>Explore available products, brands, prices, and stock.</span></div>
                    <div class="tile"><b>Simple checkout</b><span>Place orders with delivery details and available payment choices.</span></div>
                    <div class="tile"><b>Order updates</b><span>Keep track of each order directly inside the app.</span></div>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="wrap footer-content">
            <span>© {{ date('Y') }} {{ $businessName }}. All rights reserved.</span>
            <div class="footer-links">
                <a href="{{ route('privacy-policy') }}">Privacy Policy</a>
                <a href="{{ route('terms-of-service') }}">Terms of Service</a>
                <a href="{{ route('account-deletion') }}">Delete Account</a>
                <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a>
            </div>
        </div>
    </footer>
</body>
</html>
