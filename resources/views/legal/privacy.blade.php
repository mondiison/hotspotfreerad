@php
    $app = config('app.name', 'MMS Radius');
    $contact = config('mail.from.address');
@endphp
<x-layouts.legal title="Privacy Policy" updated="27 December 2026">
    <p>This policy explains what information {{ $app }} collects, why, and what you can do about it. It covers our website, the web dashboard, the {{ $app }} Business app (for Wi-Fi operators and their staff) and the {{ $app }} Wi-Fi app (for people who buy Wi-Fi from those operators).</p>

    <h2>Who we are</h2>
    <p>{{ $app }} is a platform that Wi-Fi businesses ("operators") use to sell internet access, take payments and manage their MikroTik routers. Questions about this policy can be sent to <a href="mailto:{{ $contact }}">{{ $contact }}</a>.</p>
    <p>When you buy Wi-Fi from an operator, that operator decides how your information is used for their business, and we process it on their behalf. When you create an account with us directly (for example as an operator), we are responsible for your information.</p>

    <h2>What we collect</h2>
    <h3>Operator and staff accounts</h3>
    <ul>
        <li>Name, email address, business name and contact details.</li>
        <li>Your password (stored only as a secure hash) and, if you turn them on, two-factor and passkey details.</li>
        <li>Settings you save, such as shops, plans, prices, router details and payment gateway keys (stored encrypted).</li>
        <li>A record of important account activity, such as sign-ins and changes to security settings.</li>
    </ul>
    <h3>Wi-Fi customers</h3>
    <ul>
        <li>Your device's MAC address, which is needed for the router to recognise your device and give it internet access.</li>
        <li>The plan or voucher you bought, when it started and ends, and how much data and time you have used.</li>
        <li>A phone number or email address, if the operator asks for one at checkout or you create an account in the Wi-Fi app.</li>
        <li>In the Wi-Fi app: your phone number, name (optional), email, and your PIN (stored only as a secure hash).</li>
    </ul>
    <h3>Payments</h3>
    <p>Card and bank payments are handled by payment providers such as Flutterwave, Paystack, Monnify, Squad and Stripe. We do not see or store your card number. We keep the payment reference, amount, status and time so we can confirm your purchase and show it in sales records.</p>
    <h3>Apps and devices</h3>
    <ul>
        <li>A notification token for your phone, so we can send alerts you have asked for. You can turn these off in the app.</li>
        <li>Basic technical information such as app version and device type, used to keep the service working and secure.</li>
    </ul>
    <h3>Routers</h3>
    <p>For operators' routers we collect technical data such as online status, CPU and memory use, and connected sessions, so operators can monitor their network.</p>

    <h2>How we use information</h2>
    <ul>
        <li>To give devices internet access and keep track of plans, vouchers and balances.</li>
        <li>To process payments and send receipts, reminders and account emails.</li>
        <li>To let operators run their business: sales reports, customer lists and router monitoring.</li>
        <li>To keep the service secure, prevent fraud and fix problems.</li>
        <li>To meet legal and accounting obligations.</li>
    </ul>
    <p>We do not sell your personal information, and we do not use it for advertising.</p>

    <h2>Who we share it with</h2>
    <ul>
        <li><strong>The operator</strong> whose Wi-Fi you use or buy from. They can see your device, plan, payments and any contact details you gave at checkout.</li>
        <li><strong>Payment providers</strong>, to process and confirm payments.</li>
        <li><strong>Service providers</strong> that help us run the platform, such as hosting, email delivery and push notifications (Google Firebase). They may only use the information to provide that service.</li>
        <li><strong>Authorities</strong>, when the law requires it.</li>
    </ul>

    <h2>How long we keep it</h2>
    <p>We keep account information while your account is active. Payment and sales records are kept as long as needed for accounting and legal purposes. Usage and router monitoring data is kept for a limited time (for example, router statistics for about 90 days) and then deleted. Operators can delete customer and device records from their dashboard.</p>

    <h2>Security</h2>
    <p>Information is sent over encrypted connections. Passwords and PINs are stored as secure hashes, payment gateway keys are encrypted, and access to data is limited by account role. No system is perfectly secure, so please keep your password and PIN private.</p>

    <h2>Your rights</h2>
    <p>Under Nigeria's data protection law and similar laws elsewhere, you can ask to see, correct or delete your personal information, object to how it is used, or ask for a copy. For Wi-Fi purchases, contact the operator first, as they manage those records; you can also email us at <a href="mailto:{{ $contact }}">{{ $contact }}</a> and we will help. You can also complain to the Nigeria Data Protection Commission.</p>

    <h2>Children</h2>
    <p>{{ $app }} accounts are not intended for children under 13, and we do not knowingly collect their information.</p>

    <h2>Changes to this policy</h2>
    <p>We may update this policy from time to time. We will change the date at the top, and tell account holders about important changes by email or in the app.</p>

    <h2>Contact</h2>
    <p>Email <a href="mailto:{{ $contact }}">{{ $contact }}</a> with any question about your information or this policy.</p>
</x-layouts.legal>
