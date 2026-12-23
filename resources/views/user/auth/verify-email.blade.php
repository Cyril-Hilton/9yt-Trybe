@extends('layouts.auth')
@section('title', 'Verify Your Email - 9YT !TRYBE°')
@section('content')
<div class="w-full max-w-md mx-auto">
    <section class="lunar-panel p-6 sm:p-8" aria-labelledby="verification-title">
        <p class="text-xs tracking-widest mb-5">MEMBER ACCESS / ONE LAST STEP</p>
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" class="mb-5"><path d="M3 6h18v12H3zM3 6l9 7 9-7" stroke-linejoin="round"/></svg>
        <h2 id="verification-title" class="text-3xl font-bold mb-4">Verify your email</h2>
        @if(session('success'))
        <p role="status" class="lunar-panel p-4 mb-5 text-sm">{{ session('success') }}</p>
        @endif
        <p class="mb-4">Open the verification link in your email to finish setting up your account.</p>
        <p class="text-sm mb-6">Can’t find it? Check your spam folder, or request a new link below.</p>
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <button type="submit" class="glass-btn-primary w-full min-h-12 px-4 py-3">Resend verification email</button>
        </form>
        <form method="POST" action="{{ route('user.logout') }}" class="mt-4">
            @csrf
            <button type="submit" class="glass-btn-secondary w-full min-h-12 px-4 py-3">Log out</button>
        </form>
    </section>
</div>
@endsection
