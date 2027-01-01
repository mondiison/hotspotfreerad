<x-email.layout :title="__('Your :app code', ['app' => config('app.name')])">
    <h1 style="margin:0 0 10px; font-size:20px; color:#18181b;">{{ __('Your verification code') }}</h1>
    <p style="margin:0 0 22px; font-size:14px; line-height:22px; color:#52525b;">
        {{ __('Enter this code in the app to continue. It expires in 10 minutes.') }}
    </p>
    <div style="text-align:center; padding:18px; background-color:#f0fdfa; border:1px solid #ccfbf1; border-radius:12px; font-size:30px; font-weight:700; letter-spacing:8px; color:#0f766e; font-family: 'Courier New', monospace;">
        {{ $code }}
    </div>
    <p style="margin:22px 0 0; font-size:12px; line-height:18px; color:#a1a1aa;">
        {{ __('If you didn\'t request this, you can safely ignore this email.') }}
    </p>
</x-email.layout>
