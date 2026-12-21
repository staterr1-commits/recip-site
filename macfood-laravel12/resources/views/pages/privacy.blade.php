@extends('layouts.page')

@section('title', 'Privacy Policy')
@section('description', 'How '.config('app.name').' collects, uses and protects information, including cookies. The Site currently shows no advertising.')
@section('heading', 'Privacy Policy')
@section('updated', 'December 21, 2026')

@section('body')
    @php $site = config('app.name'); $email = config('macfood.contact_email'); @endphp

    <p>This Privacy Policy explains what information {{ $site }} (“we”, “us”) collects when you visit {{ url('/') }} (the “Site”), how we use it, and the choices you have.</p>

    <h2>Information we collect</h2>
    <ul>
        <li><strong>Information you send us.</strong> If you use our contact form, we receive your name, e-mail address, subject and message. We use them only to answer you.</li>
        <li><strong>Technical information.</strong> Like most websites, our servers automatically record data such as your IP address, browser type, referring page and the time of your visit. We use it to keep the Site secure and working.</li>
        <li>We do not require you to create an account, and we do not knowingly collect sensitive personal data.</li>
    </ul>

    <h2>Cookies</h2>
    <p>Cookies are small text files stored on your device. The Site uses:</p>
    <ul>
        <li><strong>Essential cookies</strong> — a session cookie and a security (CSRF) token that keep forms such as the contact form working and protected. They do not track you across other websites.</li>
    </ul>
    <p>The Site does not currently use advertising cookies.</p>
    <p>You can block or delete cookies in your browser settings. Blocking essential cookies may stop the contact form from working.</p>

    <h2>Advertising</h2>
    <p>The Site does not currently show advertisements. Google AdSense is not enabled, no advertising code is loaded, and no advertising cookies are set.</p>
    <p>We may decide to introduce advertising, for example Google AdSense, in the future. Before any advertising is enabled, we will update this policy to name the advertising providers, describe the cookies they use and explain your choices. We will also update our <a href="{{ route('terms') }}">Terms of Use</a> and inform users on the Site before any advertising is enabled. Where the law requires it (for example in the European Economic Area, the United Kingdom and Switzerland), we will ask for your consent before any advertising cookies are used.</p>

    <h2>How we use information</h2>
    <ul>
        <li>to operate, maintain and improve the Site;</li>
        <li>to respond to messages you send us;</li>
        <li>to protect the Site against abuse and comply with legal obligations.</li>
    </ul>
    <p>We do not sell your personal information.</p>

    <h2>Legal bases (EEA and UK visitors)</h2>
    <p>We process personal data on the basis of our legitimate interests (running and securing the Site, answering enquiries) and legal obligations. If we later introduce processing that relies on your consent, such as advertising cookies, we will ask for that consent first.</p>

    <h2>How long we keep information</h2>
    <p>Contact messages are deleted automatically {{ \App\Models\ContactMessage::retentionDays() }} days after we receive them. Server logs are kept for a limited period for security purposes.</p>

    <h2>Your rights</h2>
    <p>Depending on where you live, you may have the right to access, correct or delete your personal data, to object to or restrict its processing, to withdraw consent, and to complain to a data-protection authority. Residents of some US states, including California, may have similar rights. To make a request, contact us using the details below.</p>

    <h2>Children</h2>
    <p>The Site is not directed at children under 13 (or under 16 in the EEA), and we do not knowingly collect their personal information.</p>

    <h2>Third-party links</h2>
    <p>The Site may link to other websites. We are not responsible for their privacy practices.</p>

    <h2>Changes to this policy</h2>
    <p>We may update this policy from time to time. The date at the top shows when it was last changed.</p>

    <h2>Contact</h2>
    <p>
        Questions about this policy? Use our <a href="{{ route('contact') }}">contact page</a>@if ($email) or e-mail <a href="mailto:{{ $email }}">{{ $email }}</a>@endif.
    </p>
@endsection
