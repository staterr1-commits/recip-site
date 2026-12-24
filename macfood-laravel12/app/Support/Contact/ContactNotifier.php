<?php

namespace App\Support\Contact;

use App\Mail\ContactMessageReceived;
use App\Models\ContactMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the owner the e-mail for a contact message and records when. A failed
 * send never loses the message: it stays stored (and visible in the admin
 * area) with notified_at null, and macfood:contact-notify (scheduled every
 * ten minutes) tries again.
 */
final class ContactNotifier
{
    public static function recipient(): ?string
    {
        $to = trim((string) config('macfood.contact_notify_to'));

        return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : null;
    }

    public function send(ContactMessage $message): bool
    {
        $to = self::recipient();
        if ($to === null || $message->notified_at !== null) {
            return false;
        }

        try {
            Mail::to($to)->send(new ContactMessageReceived($message));
        } catch (Throwable $e) {
            // The class only: a mail transport error can name hosts or users.
            Log::error('contact: notification mail failed', ['message_id' => $message->id, 'exception' => $e::class]);

            return false;
        }

        $message->forceFill(['notified_at' => now()])->save();

        return true;
    }
}
