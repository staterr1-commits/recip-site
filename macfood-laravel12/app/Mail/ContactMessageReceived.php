<?php

namespace App\Mail;

use App\Models\ContactMessage;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the owner that the contact form received a message. Plain text
 * only; the visitor's address is the Reply-To, so "Reply" answers them.
 */
class ContactMessageReceived extends Mailable
{
    public function __construct(public ContactMessage $contact) {}

    public function envelope(): Envelope
    {
        $subject = trim((string) $this->contact->subject) !== '' ? $this->contact->subject : 'New message';

        return new Envelope(
            replyTo: [new Address($this->contact->email, $this->contact->name)],
            subject: '[MacFood contact] '.mb_substr(preg_replace('/[\r\n]+/', ' ', $subject), 0, 120),
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.contact-received');
    }
}
