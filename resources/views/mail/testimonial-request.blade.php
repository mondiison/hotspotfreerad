<x-mail::message>
# Hello{{ $name ? ' '.$name : '' }},

Thank you for running your hotspot with {{ config('app.name') }}. Would you share a few words about your experience? It takes about a minute, and it helps other businesses decide.

<x-mail::button :url="$url">
Write a testimonial
</x-mail::button>

You choose whether we may show it on our website. The link works once@if ($expiresAt) and expires on {{ $expiresAt->displayTz()->format('d M Y') }}@endif.

Thank you,<br>
{{ config('app.name') }}
</x-mail::message>
