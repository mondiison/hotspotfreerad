<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Password - {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
</head>
<body class="min-h-screen bg-zinc-100 dark:bg-zinc-950 text-zinc-950 dark:text-zinc-100 antialiased">
    <main class="flex min-h-screen items-center justify-center px-5 py-10">
        <section class="grid w-full max-w-5xl overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm lg:grid-cols-[0.9fr_1.1fr]">
            <div class="hidden bg-zinc-950 p-10 text-white lg:flex lg:flex-col lg:justify-between">
                <div class="flex items-center gap-3">
                    <span class="grid h-10 w-10 place-items-center rounded-lg bg-emerald-700 text-sm font-semibold">HF</span>
                    <div>
                        <p class="font-semibold">{{ config('app.name') }}</p>
                        <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">Account recovery</p>
                    </div>
                </div>

                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-300">Secure reset</p>
                    <h1 class="mt-4 text-4xl font-semibold leading-tight">Recover admin access without exposing account details.</h1>
                    <p class="mt-5 text-sm leading-6 text-zinc-300 dark:text-zinc-600">If the email exists, the app sends a reset link using your configured mail transport.</p>
                </div>

                <p class="text-xs text-zinc-500 dark:text-zinc-400">Use <code>php artisan hotspot:test-mail you@example.com</code> to verify SMTP delivery.</p>
            </div>

            <div class="flex items-center justify-center px-5 py-10 sm:px-8 lg:px-12">
                <div class="w-full max-w-md">
                    <div class="mb-8">
                        <p class="text-sm font-medium text-emerald-700">{{ config('app.name') }}</p>
                        <h1 class="mt-2 text-3xl font-semibold">Reset your password</h1>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">Enter your admin email and we will send a secure reset link if the account exists.</p>
                    </div>

                    @if (session('status'))
                        <div class="mb-5 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                            {{ session('status') }}
                        </div>
                    @endif

                    <form method="POST" action="{{ route('password.email') }}" class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-6">
                        @csrf

                        <label class="block">
                            <span class="text-sm font-medium">Email</span>
                            <input type="email" name="email" value="{{ old('email') }}" class="mt-1 w-full rounded-md border border-zinc-300 dark:border-zinc-600 px-3 py-2" required autofocus>
                            @error('email') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                        </label>

                        <button class="mt-6 w-full rounded-md bg-zinc-950 dark:bg-zinc-100 px-4 py-2.5 text-sm font-medium text-white dark:text-zinc-900">Send reset link</button>
                    </form>

                    <a href="{{ route('login') }}" class="mt-5 inline-flex text-sm font-medium text-zinc-700 dark:text-zinc-300 hover:text-zinc-950 dark:hover:text-zinc-100">Back to sign in</a>
                </div>
            </div>
        </section>
    </main>
</body>
</html>
