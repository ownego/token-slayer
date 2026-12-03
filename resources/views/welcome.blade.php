@extends('layouts.app')

@section('content')
    <main class="min-h-screen flex flex-col items-center justify-center gap-6 bg-gray-50 px-4">
        @if (session('error'))
            <p role="alert" class="max-w-[90vw] rounded-lg border border-red-500/40 bg-red-950/85 px-4 py-2 text-center text-xs font-medium text-red-200">
                {{ session('error') }}
            </p>
        @endif
        <a
            href="{{ route('slack.login') }}"
            x-data="{ loading: false }"
            @click="loading = true"
            :aria-busy="loading"
            :class="loading && 'opacity-75 cursor-wait'"
            class="inline-flex items-center gap-4 rounded-2xl bg-[#4A154B] px-12 py-8 text-2xl font-semibold text-white shadow-xl transition hover:bg-[#611f64] focus:outline-none focus:ring-4 focus:ring-purple-300"
        >
            <svg x-show="!loading" class="h-10 w-10" viewBox="0 0 122.8 122.8" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path d="M25.8 77.6c0 7.1-5.8 12.9-12.9 12.9S0 84.7 0 77.6s5.8-12.9 12.9-12.9h12.9zm6.5 0c0-7.1 5.8-12.9 12.9-12.9s12.9 5.8 12.9 12.9v32.3c0 7.1-5.8 12.9-12.9 12.9s-12.9-5.8-12.9-12.9z" fill="#e01e5a"/>
                <path d="M45.2 25.8c-7.1 0-12.9-5.8-12.9-12.9S38.1 0 45.2 0s12.9 5.8 12.9 12.9v12.9zm0 6.5c7.1 0 12.9 5.8 12.9 12.9s-5.8 12.9-12.9 12.9H12.9C5.8 58.1 0 52.3 0 45.2s5.8-12.9 12.9-12.9z" fill="#36c5f0"/>
                <path d="M97 45.2c0-7.1 5.8-12.9 12.9-12.9s12.9 5.8 12.9 12.9-5.8 12.9-12.9 12.9H97zm-6.5 0c0 7.1-5.8 12.9-12.9 12.9s-12.9-5.8-12.9-12.9V12.9C64.7 5.8 70.5 0 77.6 0s12.9 5.8 12.9 12.9z" fill="#2eb67d"/>
                <path d="M77.6 97c7.1 0 12.9 5.8 12.9 12.9s-5.8 12.9-12.9 12.9-12.9-5.8-12.9-12.9V97zm0-6.5c-7.1 0-12.9-5.8-12.9-12.9s5.8-12.9 12.9-12.9h32.3c7.1 0 12.9 5.8 12.9 12.9s-5.8 12.9-12.9 12.9z" fill="#ecb22e"/>
            </svg>
            <svg x-show="loading" x-cloak class="h-10 w-10 animate-spin" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-opacity="0.25" stroke-width="3"/>
                <path d="M22 12a10 10 0 0 1-10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
            </svg>
            <span x-text="loading ? 'Connecting…' : 'Sign in with Slack'">Sign in with Slack</span>
        </a>
    </main>
@endsection
