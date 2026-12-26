@extends('legal.layout')

@section('title', 'Privacy Policy')
@section('heading', 'Privacy Policy')

@section('content')
    <p>This Privacy Policy explains how {{ $businessName }} collects, uses, shares, stores, and deletes information when you use our mobile application and related ordering services.</p>

    <h2>Information we collect</h2>
    <p>When you create and use an account, we may collect your name, mobile number, optional email address, delivery name, delivery phone number, delivery address, city and area. We also keep your order and purchase history, account notifications, and a device or installation identifier used to deliver service notifications and protect account access.</p>
    <p>Your account profile also stores the area you select and any shop or business name or profile photo you choose to add. We use these details to display your customer profile and help our staff identify your account when providing support. You can view your photo when signed in, and authorized staff can see it in the admin panel.</p>

    <h2>How we use information</h2>
    <p>We use this information to create and secure your account, process and deliver orders, provide customer support, show order updates, prevent misuse, meet legal obligations, and improve the reliability of our service.</p>

    <h2>Payments and sharing</h2>
    <p>If you select an online payment method, payment is handled by the selected payment provider, such as JazzCash or Easypaisa. We do not ask you to enter or store your payment-card details in the app. We share only the information necessary to complete the transaction. We may also use trusted hosting, delivery, and technical service providers that process data only to provide our service.</p>

    <h2>Retention and deletion</h2>
    <p>You can delete your account in the app: sign in, open <strong>Account</strong>, and select <strong>Delete Account</strong>. This deletes your profile, saved addresses, cart, notifications, device registrations, active sessions, and sign-in access.</p>
    <p>Completed order and payment records may be retained only where required for accounting, tax, fraud prevention, dispute handling, or other legal obligations. Those records are no longer available through the deleted account.</p>

    <h2>Security</h2>
    <p>We use reasonable technical and organisational measures to protect information in transit and at rest. No internet service can guarantee absolute security.</p>

    <h2>Your choices and contact</h2>
    <p>You may update your profile and addresses in the app, or request help with your personal information by emailing <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a>.</p>

    <div class="notice">
        <strong>Account deletion:</strong> Visit our <a href="{{ route('account-deletion') }}">Account Deletion page</a> for the in-app and web-request deletion options.
    </div>
@endsection
