<?php

use App\Models\ContactMessage;
use App\Seo\Audit\SeoAuditor;
use App\Seo\Intel\IntelAnalyzer;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Contact messages are deleted 90 days after they were received (Privacy Policy).
Schedule::command('model:prune', ['--model' => [ContactMessage::class]])
    ->daily();

// Contact messages whose e-mail to the owner failed are sent again.
Schedule::command('macfood:contact-notify')->everyTenMinutes()->withoutOverlapping();

// Expired sessions are removed (database session driver). Laravel's own
// lottery also does this, but not reliably when crawlers open many sessions.
Schedule::call(function () {
    if (config('session.driver') === 'database') {
        DB::table(config('session.table', 'sessions'))->where('last_activity', '<', now()->subMinutes((int) config('session.lifetime', 120))->getTimestamp())->delete();
    }
})->name('sessions:prune')->hourly()->withoutOverlapping();

// SEO: a full technical audit every Monday night, then the recommendations
// built from it (each only when switched on: SEO_AI_AUDIT_ENABLED,
// SEO_AI_INTEL_ENABLED). Results: admin → SEO.
Schedule::command('seo:audit')->weeklyOn(1, '02:37')->withoutOverlapping(360)->when(fn () => SeoAuditor::enabled());
Schedule::command('seo:intel:analyze')->weeklyOn(1, '06:47')->withoutOverlapping()->when(fn () => IntelAnalyzer::enabled());
