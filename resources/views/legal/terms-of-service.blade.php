@extends('legal.layout')

@section('title', 'Terms of Service')
@section('heading', 'Terms of Service')

@section('content')
    <p>These Terms govern your use of the {{ $businessName }} mobile application and ordering service. By creating an account or placing an order, you agree to these Terms.</p>

    <h2>Accounts</h2>
    <p>You are responsible for providing accurate account and delivery information and for keeping your sign-in details confidential. Do not use another person's account without permission.</p>
    <p>Accounts are either shop accounts or customer accounts. You need an account to place an order; guests can browse but cannot order.</p>

    <h2>Shop and customer pricing</h2>
    <p>We have separate shop prices and customer prices. Shop prices are available only to shop accounts whose shop verification we have approved. Everyone else, including guests and shops that are not yet approved, sees customer prices. Some products and offers may be available to only one of these groups.</p>
    <p>A shop account can place orders only after its shop has been approved. A customer account can apply for shop verification, and becomes a shop account if approved.</p>

    <h2>Products, prices, and availability</h2>
    <p>Product availability, prices, offers, and delivery availability can change. We may correct an obvious pricing or stock error before an order is accepted. Images are illustrative unless stated otherwise.</p>

    <h2>Orders and payments</h2>
    <p>Submitting an order is a request to purchase. We may contact you to confirm availability, delivery details, or a payment issue. Online payments are processed by the payment option you choose and are also subject to that provider's terms.</p>

    <p>Customer accounts need a delivery address with a location inside one of our delivery areas. Minimum order amounts and delivery charges may differ between shop and customer accounts.</p>
    <p>Cash on delivery is available to customer accounts only up to a maximum order amount. For a larger order, choose another available payment method or reduce the order.</p>

    <h2>Acceptable use</h2>
    <p>You must not misuse the app, attempt to access another user's information, interfere with the service, or use the service for an unlawful purpose.</p>

    <h2>Changes and support</h2>
    <p>We may update these Terms or the service when needed. For questions, contact <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a>.</p>
@endsection
