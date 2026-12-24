@extends('layouts.admin')
@section('title', 'Messages')
@section('content')
    <h1>Contact messages</h1>
    <p>{{ number_format($messages->total()) }} stored · {{ number_format($unread) }} unread · {{ number_format($unsent) }} not e-mailed.
        @unless ($recipientSet) <strong>No notification address is set (MACFOOD_CONTACT_NOTIFY_TO): messages are only kept here.</strong> @endunless
        Messages are deleted automatically {{ \App\Models\ContactMessage::retentionDays() }} days after they were received.</p>
    <table tabindex="0">
        <thead><tr><th>Received (UTC)</th><th>From</th><th>Subject</th><th>Read</th><th>E-mailed</th></tr></thead>
        <tbody>
            @forelse ($messages as $m)
                <tr>
                    <td>{{ $m->created_at?->format('Y-m-d H:i') }}</td>
                    <td>{{ $m->name }}</td>
                    <td><a href="{{ route('admin.messages.show', $m->id) }}">{{ $m->subject ?: '(no subject)' }}</a></td>
                    <td>{{ $m->read_at ? 'yes' : 'new' }}</td>
                    <td>{{ $m->notified_at ? 'yes' : 'no' }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No messages.</td></tr>
            @endforelse
        </tbody>
    </table>
    {{ $messages->links() }}
@endsection
