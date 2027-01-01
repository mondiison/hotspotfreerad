<x-mail::message>
# {{ $name ? __('Hello :name,', ['name' => $name]) : __('Hello,') }}

{{ __('Thank you for running your hotspot with :app. Would you share a few words about your experience? It takes about a minute, and it helps other businesses decide.', ['app' => config('app.name')]) }}

<x-mail::button :url="$url">
{{ __('Write a testimonial') }}
</x-mail::button>

{{ $expiresAt
    ? __('You choose whether we may show it on our website. The link works once and expires on :date.', ['date' => $expiresAt->displayTz()->format('d M Y')])
    : __('You choose whether we may show it on our website. The link works once.') }}

{{ __('Thank you,') }}<br>
{{ config('app.name') }}
</x-mail::message>
