@extends('layouts.page')

@section('title', 'Terms of Use')
@section('description', 'The terms that apply when you use '.config('app.name').': using the recipes, the sources we credit, your contributions and our limits of liability.')
@section('heading', 'Terms of Use')
@section('updated', 'December 21, 2026')

@section('body')
    @php $site = config('app.name'); @endphp

    <p>By using {{ $site }} (the “Site”) you agree to these Terms of Use. If you do not agree, please do not use the Site.</p>

    <h2>Use of the Site</h2>
    <ul>
        <li>You may browse, print and save recipes for your own personal, non-commercial use.</li>
        <li>You may not copy, republish or redistribute content from the Site in bulk, or use automated tools to scrape it, without our written permission.</li>
        <li>You agree not to misuse the Site, interfere with its operation or attempt to access it by unauthorised means.</li>
    </ul>

    <h2>Recipes and food safety</h2>
    <p>Recipes are provided for general information. Results depend on ingredients, equipment and technique. Always follow safe food-handling practices, cook food to safe temperatures, and check ingredients for allergens. Nothing on the Site is medical, dietary or nutritional advice.</p>

    <h2>Intellectual property</h2>
    <p>The Site’s design, text and other materials are protected by copyright and other laws. Recipe content may come from third-party sources, which are credited where known. If you believe content on the Site infringes your rights, please <a href="{{ route('contact') }}">contact us</a> and we will review it promptly.</p>

    <h2>Advertising and third-party links</h2>
    <p>The Site does not currently show advertisements. Google AdSense is not enabled. If we decide to introduce advertising in the future, we will first update these Terms and our <a href="{{ route('privacy') }}">Privacy Policy</a> and inform users on the Site before any advertising is enabled.</p>
    <p>The Site may link to third-party websites. We do not control and are not responsible for third-party content, products or services.</p>

    <h2>Disclaimer</h2>
    <p>The Site is provided “as is” and “as available”, without warranties of any kind. We do not guarantee that the Site will be uninterrupted or error-free, or that its content is complete or accurate.</p>

    <h2>Limitation of liability</h2>
    <p>To the fullest extent permitted by law, {{ $site }} is not liable for any indirect, incidental or consequential damages arising from your use of the Site or its content.</p>

    <h2>Changes</h2>
    <p>We may change these Terms at any time. Continued use of the Site after changes are posted means you accept the updated Terms.</p>

    <h2>Contact</h2>
    <p>Questions about these Terms? Visit our <a href="{{ route('contact') }}">contact page</a>.</p>
@endsection
