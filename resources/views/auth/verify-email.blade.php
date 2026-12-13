@extends('auth.layout')
@section('title', 'Verify your email')
@section('content')
<div class="auth-card">
    <h2>Verify your email</h2>
    <p class="text-secondary mb-4">We sent a verification link to the email address you registered. Verify it before signing in.</p>
    @include('partials.alerts')
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="email">Email address</label>
            <input id="email" type="email" name="email" value="{{ old('email', session('verification_email')) }}" class="form-control" autocomplete="email" required>
        </div>
        <button class="btn btn-primary w-100 py-2" type="submit">Send a new verification link</button>
    </form>
    <p class="text-center text-secondary mt-4 mb-0"><a href="{{ route('login') }}">Back to sign in</a></p>
</div>
@endsection
