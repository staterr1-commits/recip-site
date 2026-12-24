<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Support\Contact\ContactNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Contact-form messages, for administrators only (EnsureAdmin: noindex,
 * no-store). Read-only apart from "mark as read" and "send the e-mail again";
 * nothing is deleted here (model:prune does that after the retention period).
 */
class MessageController extends Controller
{
    public function index(): View
    {
        return view('admin.messages.index', [
            'messages' => ContactMessage::query()->latest('id')->paginate(50),
            'unread' => ContactMessage::query()->whereNull('read_at')->count(),
            'unsent' => ContactMessage::query()->whereNull('notified_at')->count(),
            'recipientSet' => ContactNotifier::recipient() !== null,
        ]);
    }

    public function show(int $message): View
    {
        $m = ContactMessage::query()->findOrFail($message);
        if ($m->read_at === null) {
            $m->forceFill(['read_at' => now()])->save();
        }

        return view('admin.messages.show', ['message' => $m]);
    }

    public function resend(int $message, ContactNotifier $notifier): RedirectResponse
    {
        $m = ContactMessage::query()->findOrFail($message);
        $m->forceFill(['notified_at' => null])->save();
        $ok = $notifier->send($m);

        return redirect()->route('admin.messages.show', $m->id)->with('status', $ok ? 'The e-mail was sent.' : 'The e-mail could not be sent (see the log). The message is kept and will be retried.');
    }
}
