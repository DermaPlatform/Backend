<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| withoutOverlapping matters here: the command walks an unbounded set in
| chunks, so a slow run under load would otherwise have a second copy start
| on top of it five minutes later and rewrite the same rows.
|
*/

Schedule::command('appointments:release-expired-holds')
    ->everyFiveMinutes()
    ->withoutOverlapping();

/*
 * The clinic runs itself between visits: finished visits close, patients are
 * reminded, and doctors are told before their subscription runs out.
 */
Schedule::command('appointments:complete-finished')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('appointments:send-reminders')
    ->everyTenMinutes()
    ->withoutOverlapping();

/*
 * With no secretary at the desk, the doctor is asked in the evening who did
 * not come, before the day's visits close on their own after midnight.
 */
Schedule::command('appointments:send-daily-summaries')
    ->dailyAt(config('beauty.automation.daily_summary_at'))
    ->timezone(config('beauty.clinic_timezone'))
    ->withoutOverlapping();

Schedule::command('subscriptions:send-reminders')
    ->dailyAt('09:00')
    ->timezone(config('beauty.clinic_timezone'))
    ->withoutOverlapping();

/*
 * Expired tokens no longer authenticate, but the rows stay until pruned.
 */
Schedule::command('sanctum:prune-expired --hours=24')->daily();
