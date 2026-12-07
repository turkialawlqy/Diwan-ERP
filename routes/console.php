<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Contracts: activate, renew, expire and remind.
Schedule::command('erp:work-orders')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('erp:bookings')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('erp:contracts')->dailyAt('00:50')->withoutOverlapping()->onOneServer();

// Customer subscriptions: before the recurring-invoice run below so plan changes and non-renewals apply first.
Schedule::command('erp:subscriptions')->dailyAt('01:00')->withoutOverlapping()->onOneServer();

// Support tickets: flag missed SLA deadlines.
Schedule::command('erp:support-sla')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

// Cash forecast: keep each Monday's 13-week forecast to measure its accuracy later.
Schedule::command('erp:cash-snapshot')->weeklyOn(1, '05:10')->withoutOverlapping()->onOneServer();

// Accounting automation (requires the scheduler: `* * * * * php artisan schedule:run`).
Schedule::command('erp:accounting-schedules recurring')->dailyAt('01:10')->withoutOverlapping()->onOneServer();
Schedule::command('erp:accounting-schedules depreciation')->monthlyOn(1, '02:10')->withoutOverlapping()->onOneServer();

// ZATCA: re-queue clearance / reporting that did not go through.
Schedule::command('erp:zatca-submit')->everyTenMinutes()->withoutOverlapping()->onOneServer();

// HR: end-of-service provision at the start of each month for the previous month end.
Schedule::command('erp:hr-provision')->monthlyOn(1, '03:10')->withoutOverlapping()->onOneServer();

// Contracting: revenue recognition and loss provision of the projects, for the previous month end.
Schedule::command('erp:project-revenue')->monthlyOn(1, '03:25')->withoutOverlapping()->onOneServer();

// Daily business alerts (overdue invoices, expiring documents, approvals...).
Schedule::command('erp:purge-recycle-bin')->dailyAt('03:40')->withoutOverlapping()->onOneServer();
Schedule::command('erp:alerts')->dailyAt('06:50')->withoutOverlapping()->onOneServer();

// Encrypted backups: daily at 02:40, restore test every Sunday.
Schedule::command('erp:backup')->dailyAt('02:40')->withoutOverlapping()->onOneServer();
Schedule::command('erp:backup --verify')->weeklyOn(0, '04:20')->withoutOverlapping()->onOneServer();

// AI assistant: Telegram pull mode and messages left unprocessed.
Schedule::command('erp:assistant')->everyMinute()->withoutOverlapping(10)->onOneServer();

// Heartbeat read by /health and erp:preflight: proves the scheduler is running.
Schedule::call(fn () => Cache::put('scheduler:heartbeat', now()->timestamp, 3600))->everyMinute()->name('scheduler-heartbeat')->onOneServer();

Schedule::command('attachments:prune-staged')->hourly()->withoutOverlapping();

// Offline branches: a round with the head office every minute (a dropped link just ends the round), and a daily prune of the feed.
if (in_array(config('sync-node.role'), ['branch', 'hub'], true)) {
    if (config('sync-node.role') === 'branch') {
        Schedule::command('sync:run')->everyMinute()->withoutOverlapping(10);
    }
    Schedule::command('sync:prune')->dailyAt('03:20')->withoutOverlapping();
}
// The head office's totals are rebuilt from the books, not copied from the branches: account / branch / cash-flow balances and the
// customer and supplier balances (the branches keep their own figures; see SyncEngine::NODE_LOCAL).
if (config('sync-node.role') === 'hub') {
    Schedule::command('erp:accounting rebuild-balances')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
    Schedule::command('erp:accounting reconcile-parties --fix')->dailyAt('03:45')->withoutOverlapping()->onOneServer();
}
