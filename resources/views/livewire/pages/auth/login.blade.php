<?php

use App\Livewire\Forms\LoginForm;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public LoginForm $form;
    public bool $showPassword = false;

    public function login(): void
    {
        try {
            $this->validate();
            $this->form->authenticate();
        } catch (ValidationException $e) {
            $this->dispatch('login-failed');  // the button leaves "Signing in…"
            throw $e;
        }

        Session::regenerate();

        $this->redirectIntended(default: route('dashboard', absolute: false));
    }
}; ?>

<div class="space-y-8">
    <header class="space-y-2">
        <h2 class="text-3xl font-semibold tracking-tight text-slate-900">
            {{ __('Welcome back') }}
        </h2>
        <p class="text-sm text-slate-500">
            {{ __('Sign in to continue refining your edge.') }}
        </p>
    </header>

    @if (session('status'))
        <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
            </svg>
            <span>{{ session('status') }}</span>
        </div>
    @endif

    {{-- "Signing in…" stays until the next page opens (owner 20 Nov: the button went back to "Sign in" while the dashboard
         loaded, so it looked as if nothing happened, and a second tap cancelled it); a wrong password brings it back. --}}
    <form wire:submit="login" class="space-y-5" x-data="{ going: false }" x-on:submit="going = true"
          x-on:login-failed.window="going = false">
        {{-- Email --}}
        <div class="space-y-1.5">
            <label for="email" class="block text-sm font-medium text-slate-700">{{ __('Email address') }}</label>
            <div class="relative">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-slate-400">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5">
                        <path d="M3 4a2 2 0 00-2 2v1.161l8.441 4.221a2 2 0 001.788 0L19.67 7.16V6a2 2 0 00-2-2H3z" />
                        <path d="M19.67 9.397l-7.547 3.773a4 4 0 01-3.578 0L1 9.397V14a2 2 0 002 2h14a2 2 0 002-2V9.397z" />
                    </svg>
                </span>
                <input
                    wire:model="form.email"
                    id="email"
                    name="email"
                    type="email"
                    required
                    autofocus
                    autocomplete="username"
                    placeholder="you@firm.com"
                    class="block w-full rounded-xl border-slate-200 bg-white pl-11 pr-3.5 py-3 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('form.email') border-danger focus:border-danger focus:ring-danger/20 @enderror"
                />
            </div>
            @error('form.email')
                <p class="text-xs text-danger">{{ $message }}</p>
            @enderror
        </div>

        {{-- Password --}}
        <div class="space-y-1.5">
            <div class="flex items-center justify-between">
                <label for="password" class="block text-sm font-medium text-slate-700">{{ __('Password') }}</label>
                @if (Route::has('password.request'))
                    <a href="{{ route('password.request') }}" wire:navigate class="text-xs font-medium text-primary-600 hover:text-primary-700">
                        {{ __('Forgot password?') }}
                    </a>
                @endif
            </div>
            <div class="relative" x-data="{ show: false }">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-slate-400">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5">
                        <path fill-rule="evenodd" d="M10 1a4.5 4.5 0 00-4.5 4.5V9H5a2 2 0 00-2 2v6a2 2 0 002 2h10a2 2 0 002-2v-6a2 2 0 00-2-2h-.5V5.5A4.5 4.5 0 0010 1zm3 8V5.5a3 3 0 10-6 0V9h6z" clip-rule="evenodd" />
                    </svg>
                </span>
                <input
                    wire:model="form.password"
                    :type="show ? 'text' : 'password'"
                    id="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                    class="block w-full rounded-xl border-slate-200 bg-white pl-11 pr-11 py-3 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('form.password') border-danger focus:border-danger focus:ring-danger/20 @enderror"
                />
                <button
                    type="button"
                    x-on:click="show = !show"
                    class="absolute inset-y-0 right-0 flex items-center pr-3.5 text-slate-400 hover:text-slate-600 focus:outline-none"
                    :aria-label="show ? 'Hide password' : 'Show password'"
                >
                    <svg x-show="!show" viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5">
                        <path d="M10 12a2 2 0 100-4 2 2 0 000 4z" />
                        <path fill-rule="evenodd" d="M.458 10C1.732 5.943 5.522 3 10 3s8.268 2.943 9.542 7c-1.274 4.057-5.064 7-9.542 7S1.732 14.057.458 10zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd" />
                    </svg>
                    <svg x-show="show" x-cloak viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5">
                        <path fill-rule="evenodd" d="M3.28 2.22a.75.75 0 00-1.06 1.06l14.5 14.5a.75.75 0 101.06-1.06l-1.745-1.745A10.029 10.029 0 0019.542 10C18.268 5.943 14.478 3 10 3a9.958 9.958 0 00-4.512 1.074L3.28 2.22zM7.752 6.69l1.092 1.092a2 2 0 012.374 2.374l1.091 1.092a4 4 0 00-4.557-4.558z" clip-rule="evenodd" />
                        <path d="M10.748 13.93l2.523 2.523a9.987 9.987 0 01-3.27.547c-4.478 0-8.268-2.943-9.542-7a10.025 10.025 0 012.45-3.882l3.273 3.273a4 4 0 004.566 4.539z" />
                    </svg>
                </button>
            </div>
            @error('form.password')
                <p class="text-xs text-danger">{{ $message }}</p>
            @enderror
        </div>

        {{-- Remember --}}
        <label for="remember" class="flex select-none items-center gap-2.5 text-sm text-slate-600">
            <input
                wire:model="form.remember"
                id="remember"
                name="remember"
                type="checkbox"
                class="h-4 w-4 rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500"
            >
            <span>{{ __('Keep me signed in for 30 days') }}</span>
        </label>

        {{-- Submit --}}
        <button
            type="submit"
            x-bind:disabled="going"
            class="group relative inline-flex w-full items-center justify-center gap-2 rounded-xl bg-primary-600 px-4 py-3 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-70"
        >
            <span x-show="!going">{{ __('Sign in') }}</span>
            <svg x-show="!going" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 transition group-hover:translate-x-0.5">
                <path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd" />
            </svg>
            <svg x-show="going" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
            </svg>
            <span x-show="going" x-cloak>{{ __('Signing in…') }}</span>
        </button>
    </form>

    {{-- Divider --}}
    <div class="relative">
        <div class="absolute inset-0 flex items-center" aria-hidden="true">
            <div class="w-full border-t border-slate-200"></div>
        </div>
        <div class="relative flex justify-center">
            <span class="bg-slate-50 px-3 text-xs uppercase tracking-wider text-slate-400">{{ __('or') }}</span>
        </div>
    </div>

    {{-- Register CTA --}}
    <p class="text-center text-sm text-slate-600">
        {{ __("Don't have an account?") }}
        @if (Route::has('register'))
            <a href="{{ route('register') }}" wire:navigate class="font-semibold text-primary-600 hover:text-primary-700">
                {{ __('Create one now') }}
            </a>
        @endif
    </p>
</div>
