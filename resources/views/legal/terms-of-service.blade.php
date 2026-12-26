@extends('legal.layout')

@section('title', 'Terms of Service')
@section('heading', 'Terms of Service')

@section('content')
    <p>These Terms govern your use of the {{ $businessName }} mobile application and ordering service. By creating an account or placing an order, you agree to these Terms.</p>

    <h2>Accounts</h2>
    <p>You are responsible for providing accurate account and delivery information and for keeping your sign-in details confidential. Do not use another person's account without permission.</p>

    <h2>Products, prices, and availability</h2>
    <p>Product availability, prices, offers, and delivery availability can change. We may correct an obvious pricing or stock error before an order is accepted. Images are illustrative unless stated otherwise.</p>

    <h2>Orders and payments</h2>
    <p>Submitting an order is a request to purchase. We may contact you to confirm availability, delivery details, or a payment issue. Online payments are processed by the payment option you choose and are also subject to that provider's terms.</p>

    <h2>Acceptable use</h2>
    <p>You must not misuse the app, attempt to access another user's information, interfere with the service, or use the service for an unlawful purpose.</p>

    <h2>Changes and support</h2>
    <p>We may update these Terms or the service when needed. For questions, contact <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a>.</p>
@endsection
