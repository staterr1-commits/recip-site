New message from the MacFood contact form.

From:    {{ $contact->name }} <{{ $contact->email }}>
Subject: {{ $contact->subject ?: '(none)' }}
Sent:    {{ $contact->created_at?->toDateTimeString() }} UTC

{{ $contact->message }}

--
Reply to this e-mail to answer the visitor. The message is also kept in the
admin area (Messages) and deleted automatically {{ \App\Models\ContactMessage::retentionDays() }} days after it was received.
@if ($url = route('admin.messages.show', $contact->id, true))
{{ $url }}
@endif
