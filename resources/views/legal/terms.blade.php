@php
    $app = config('app.name', 'MMS Radius');
    $contact = config('mail.from.address');
@endphp
<x-layouts.legal title="Terms of Service" updated="27 December 2026">
    <p>These terms apply when you use {{ $app }}: our website, web dashboard, the {{ $app }} Business app and the {{ $app }} Wi-Fi app. By using {{ $app }} you agree to them. If you use it for a business, you agree on behalf of that business.</p>

    <h2>1. The service</h2>
    <p>{{ $app }} lets Wi-Fi businesses ("operators") sell internet access through MikroTik routers, take payments, print vouchers, manage staff and monitor their network. People who buy Wi-Fi from an operator ("customers") can use the {{ $app }} Wi-Fi app or the operator's sign-in page to buy plans and use vouchers.</p>

    <h2>2. Accounts</h2>
    <ul>
        <li>Give accurate details and keep them up to date.</li>
        <li>Keep your password, PIN and devices secure. You are responsible for activity on your account and your staff's accounts.</li>
        <li>Tell us straight away at <a href="mailto:{{ $contact }}">{{ $contact }}</a> if you think your account has been misused.</li>
    </ul>

    <h2>3. For operators</h2>
    <ul>
        <li><strong>Plans and fees.</strong> Your subscription plan, its price and its limits are shown when you choose or change it. Fees are charged in advance and are not refundable except where the law requires. If payment lapses, some features (such as selling or activating vouchers) may stop until you renew.</li>
        <li><strong>Your customers.</strong> You set your own prices and are responsible for the service you sell to your customers, including refunds, support and any licences you need to provide internet access where you operate.</li>
        <li><strong>Customer data.</strong> You must collect and use your customers' information lawfully and tell them how it is used. We process it on your behalf as described in our <a href="{{ route('privacy') }}">Privacy Policy</a>.</li>
        <li><strong>Payments.</strong> Payments go through the gateway you choose (your own account, or our wallet where available) and are also subject to that provider's terms. Wallet balances and withdrawals follow the fees shown in your dashboard.</li>
        <li><strong>Your routers.</strong> You are responsible for your hardware and your internet connection. Setting up a router changes its configuration; keep your own backups.</li>
    </ul>

    <h2>4. For Wi-Fi customers</h2>
    <ul>
        <li>Plans and vouchers are sold by the operator, who sets the price, speed, data and time limits.</li>
        <li>A plan's time and data are used up as shown in the app or on the sign-in page. Vouchers are for one use unless stated otherwise.</li>
        <li>For problems with a purchase, contact the operator first. Their contact details are shown on their sign-in page and in the app.</li>
    </ul>

    <h2>5. Acceptable use</h2>
    <p>You must not use {{ $app }} or Wi-Fi bought through it to break the law, send spam, spread malware, attack other networks or systems, try to get around limits or security, or resell access you are not allowed to resell. We may suspend accounts that do.</p>

    <h2>6. Availability</h2>
    <p>We work to keep {{ $app }} running, but we cannot promise it will always be available or free of errors. Internet access also depends on the operator's router and connection, which we do not control. We may change or improve features over time.</p>

    <h2>7. Our content</h2>
    <p>The {{ $app }} software, name and logo belong to us. You may use them only as part of using the service. You keep ownership of the content and data you put into {{ $app }}.</p>

    <h2>8. Ending use</h2>
    <p>You can stop using {{ $app }} at any time. We may suspend or close an account that breaks these terms or does not pay, and will give notice where we reasonably can.</p>

    <h2>9. Liability</h2>
    <p>To the extent the law allows, {{ $app }} is provided "as is", and we are not liable for indirect or consequential losses, lost profits or lost data. Our total liability to an operator is limited to the fees that operator paid us in the 3 months before the claim. Nothing in these terms limits rights you have under consumer protection law that cannot be excluded.</p>

    <h2>10. Changes</h2>
    <p>We may update these terms. We will change the date at the top and tell account holders about important changes. Continuing to use {{ $app }} after a change means you accept the updated terms.</p>

    <h2>11. Law</h2>
    <p>These terms are governed by the laws of the Federal Republic of Nigeria.</p>

    <h2>12. Contact</h2>
    <p>Questions about these terms: <a href="mailto:{{ $contact }}">{{ $contact }}</a>.</p>
</x-layouts.legal>
