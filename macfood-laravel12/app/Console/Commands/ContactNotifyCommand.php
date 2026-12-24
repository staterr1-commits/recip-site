<?php

namespace App\Console\Commands;

use App\Models\ContactMessage;
use App\Support\Contact\ContactNotifier;
use Illuminate\Console\Command;

/** Sends the owner the e-mails of contact messages that were not sent yet. */
class ContactNotifyCommand extends Command
{
    protected $signature = 'macfood:contact-notify {--limit=50}';

    protected $description = 'E-mail the owner every stored contact message that was not e-mailed yet (retry)';

    public function handle(ContactNotifier $notifier): int
    {
        if (ContactNotifier::recipient() === null) {
            $this->warn('MACFOOD_CONTACT_NOTIFY_TO is not set: messages are only kept in the admin area.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        ContactMessage::query()->whereNull('notified_at')->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get()
            ->each(function (ContactMessage $m) use ($notifier, &$sent, &$failed) {
                $notifier->send($m) ? $sent++ : $failed++;
            });

        $this->info("Sent: {$sent}. Failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
