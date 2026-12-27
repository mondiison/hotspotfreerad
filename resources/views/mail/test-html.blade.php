<x-email.layout :title="config('app.name').' mail test'">
    <h1 style="margin:0 0 10px; font-size:20px; color:#18181b;">Email is working</h1>
    <p style="margin:0; font-size:14px; line-height:22px; color:#52525b;">
        If you can read this, {{ config('app.name') }} can send email from this server.
    </p>
</x-email.layout>
