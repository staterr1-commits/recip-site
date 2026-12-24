@extends('layouts.admin')
@section('title', 'Message')
@section('content')
    <p><a href="{{ route('admin.messages.index') }}">← All messages</a></p>
    <h1>{{ $message->subject ?: '(no subject)' }}</h1>
    <dl class="box">
        <dt>From</dt><dd>{{ $message->name }} &lt;<a href="mailto:{{ rawurlencode($message->email) }}">{{ $message->email }}</a>&gt;</dd>
        <dt>Received (UTC)</dt><dd>{{ $message->created_at?->format('Y-m-d H:i') }}</dd>
        <dt>E-mailed to the owner</dt><dd>{{ $message->notified_at?->format('Y-m-d H:i') ?? 'not yet' }}</dd>
    </dl>
    <div class="box" style="white-space:pre-wrap">{{ $message->message }}</div>
    <form method="post" action="{{ route('admin.messages.resend', $message->id) }}">@csrf<button>Send the e-mail again</button></form>
@endsection
