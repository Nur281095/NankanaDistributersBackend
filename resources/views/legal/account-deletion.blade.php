@extends('legal.layout')

@section('title', 'Account Deletion')
@section('heading', 'Delete Your Account')

@section('content')
    <p>You can request deletion of your {{ $businessName }} account without contacting support.</p>

    <h2>Delete in the app</h2>
    <ol>
        <li>Open the {{ $businessName }} app and sign in.</li>
        <li>Open the <strong>Account</strong> tab.</li>
        <li>Select <strong>Delete Account</strong>.</li>
        <li>Read the confirmation and select <strong>Delete account</strong>.</li>
    </ol>

    <h2>What is deleted</h2>
    <p>The deletion process removes your account profile, saved delivery addresses, cart, account notifications, device registrations, active sessions, and sign-in access.</p>

    <h2>Information we retain</h2>
    <p>Completed order and payment records may be retained only for accounting, tax, fraud prevention, dispute resolution, or other legal obligations. They are not available in a deleted account.</p>

    <h2>If you cannot sign in</h2>
    <p>Email <a href="mailto:{{ $supportEmail }}?subject=Account%20deletion%20request">{{ $supportEmail }}</a> from the email address linked to your account, or include the mobile number registered to the account. We may ask for enough information to verify that the request is yours before acting on it.</p>
@endsection
