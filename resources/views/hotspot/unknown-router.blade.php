<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Wi-Fi not ready') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-zinc-950 text-white antialiased">
    <main class="mx-auto flex min-h-screen w-full max-w-2xl flex-col justify-center px-5 py-8">
        <section class="rounded-lg border border-white/10 bg-white p-6 text-zinc-950">
            <h1 class="text-2xl font-semibold">{{ __('This Wi-Fi isn\'t ready yet') }}</h1>
            <p class="mt-2 text-zinc-600">{{ __('Please tell the shop staff so they can finish setting it up. You haven\'t been charged.') }}</p>
            <details class="mt-5 text-sm">
            <summary class="cursor-pointer text-zinc-500">{{ __('Details for the shop') }}</summary>
            <p class="mt-3 text-xs font-medium text-red-600">{{ __('Router not registered') }}</p>
            <dl class="mt-3 space-y-3 text-sm">
                <div>
                    <dt class="text-zinc-500">{{ __('Received NAS ID') }}</dt>
                    <dd class="font-mono font-medium">{{ $nasIdentifier }}</dd>
                </div>
                <div>
                    <dt class="text-zinc-500">{{ __('Device MAC') }}</dt>
                    <dd class="font-mono font-medium">{{ $macAddress }}</dd>
                </div>
            </dl>
            <p class="mt-4 rounded-md bg-zinc-100 p-3 text-zinc-700">{{ __('This router isn\'t added to your account yet, or its name doesn\'t match. Check the router\'s name under Routers in :app.', ['app' => config('app.name')]) }}</p>
            </details>
        </section>
    </main>
</body>
</html>
