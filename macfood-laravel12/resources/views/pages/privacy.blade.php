@extends('layouts.page')

@section('title', 'Privacy Policy')
@section('description', 'How '.config('app.name').' collects, uses and protects information, including cookies and Google AdSense advertising.')
@section('heading', 'Privacy Policy')
@section('updated', 'December 12, 2026')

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
        <li><strong>Advertising cookies</strong> — set by Google and its partners when ads are shown (see below).</li>
    </ul>
    <p>You can block or delete cookies in your browser settings. Blocking essential cookies may stop the contact form from working.</p>

    <h2>Advertising and Google AdSense</h2>
    <p>We use Google AdSense to show advertisements on the Site. In connection with this:</p>
    <ul>
        <li>Third-party vendors, including Google, use cookies to serve ads based on your previous visits to this website or other websites.</li>
        <li>Google’s use of advertising cookies enables it and its partners to serve ads to you based on your visits to this Site and/or other sites on the Internet.</li>
        <li>You may opt out of personalised advertising by visiting <a href="https://adssettings.google.com" rel="nofollow noopener" target="_blank">Google Ads Settings</a>. You can also opt out of some third-party vendors’ use of cookies for personalised advertising at <a href="https://www.aboutads.info/choices/" rel="nofollow noopener" target="_blank">www.aboutads.info</a> or, in Europe, <a href="https://www.youronlinechoices.eu/" rel="nofollow noopener" target="_blank">www.youronlinechoices.eu</a>.</li>
        <li>Learn more about <a href="https://policies.google.com/technologies/partner-sites" rel="nofollow noopener" target="_blank">how Google uses information from sites that use its services</a>.</li>
    </ul>
    <p>Where the law requires it (for example in the European Economic Area, the United Kingdom and Switzerland), we ask for your consent before personalised advertising cookies are used, and you can change your choice at any time.</p>

    <h2>How we use information</h2>
    <ul>
        <li>to operate, maintain and improve the Site;</li>
        <li>to respond to messages you send us;</li>
        <li>to show advertising that helps keep the Site free;</li>
        <li>to protect the Site against abuse and comply with legal obligations.</li>
    </ul>
    <p>We do not sell your personal information.</p>

    <h2>Legal bases (EEA and UK visitors)</h2>
    <p>We process personal data on the basis of your consent (advertising cookies), our legitimate interests (running and securing the Site, answering enquiries) and legal obligations.</p>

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
