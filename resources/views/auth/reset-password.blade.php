<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose New Password - {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @include('partials.brand-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
</head>
<body class="min-h-screen bg-zinc-100 dark:bg-zinc-950 text-zinc-950 dark:text-zinc-100 antialiased">
    <main class="flex min-h-screen items-center justify-center px-5 py-10">
        <section class="grid w-full max-w-5xl overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm lg:grid-cols-[0.9fr_1.1fr]">
            <div class="hidden bg-zinc-950 p-10 text-white lg:flex lg:flex-col lg:justify-between">
                <a href="{{ route('home') }}" class="flex w-fit items-center gap-3">
                    <x-brand.symbol variant="on-dark" class="h-10 w-10" />
                    <div>
                        <x-brand.wordmark class="block tracking-[0.08em]" />
                        <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">Password update</p>
                    </div>
                </a>

                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-300">Account security</p>
                    <h1 class="mt-4 text-4xl font-semibold leading-tight">Set a new password for your admin workspace.</h1>
                    <p class="mt-5 text-sm leading-6 text-zinc-300 dark:text-zinc-600">After the reset succeeds, sign in again with the updated credentials.</p>
                </div>

                <p class="text-xs text-zinc-500 dark:text-zinc-400">Use a unique password for production admin accounts.</p>
            </div>

            <div class="flex items-center justify-center px-5 py-10 sm:px-8 lg:px-12">
                <div class="w-full max-w-md">
                    <x-brand.auth-mark class="lg:hidden" />
                    <div class="mb-8">
                        <p class="text-sm font-medium text-emerald-700">{{ config('app.name') }}</p>
                        <h1 class="mt-2 text-3xl font-semibold">Choose a new password</h1>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">Use at least 8 characters.</p>
                    </div>

                    <form method="POST" action="{{ route('password.update') }}" class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-6">
                        @csrf
                        <input type="hidden" name="token" value="{{ $token }}">

                        <div class="space-y-5">
                            <label class="block">
                                <span class="text-sm font-medium">Email</span>
                                <input type="email" name="email" value="{{ old('email', $email) }}" class="mt-1 w-full rounded-md border border-zinc-300 dark:border-zinc-600 px-3 py-2" required autofocus>
                                @error('email') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                            </label>

                            <label class="block">
                                <span class="text-sm font-medium">New password</span>
                                <input type="password" name="password" class="mt-1 w-full rounded-md border border-zinc-300 dark:border-zinc-600 px-3 py-2" required>
                                @error('password') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                            </label>

                            <label class="block">
                                <span class="text-sm font-medium">Confirm password</span>
                                <input type="password" name="password_confirmation" class="mt-1 w-full rounded-md border border-zinc-300 dark:border-zinc-600 px-3 py-2" required>
                            </label>
                        </div>

                        <button class="mt-6 w-full rounded-md bg-zinc-950 dark:bg-zinc-100 px-4 py-2.5 text-sm font-medium text-white dark:text-zinc-900">Update password</button>
                    </form>
                </div>
            </div>
        </section>
    </main>
</body>
</html>
