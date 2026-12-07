<?php

use Illuminate\Console\Scheduling\Schedule as ScheduleClass;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Also sweeps stale subagent_dispatches rows in the same pass — see
// SweepIdleFighters's own docblock for why it isn't a separate schedule entry.
Schedule::command('fighters:sweep-idle')->everyMinute();

// A fighter a player built, previewed and forgot keeps its staged files until this removes the draft.
Schedule::command('custom-characters:prune-drafts')->dailyAt('04:00')->withoutOverlapping();
Schedule::command('custom-characters:prune-orphans')->dailyAt('04:30')->withoutOverlapping()->onOneServer();

// The usage ledger only needs to remember a message while a transcript can still send it again.
Schedule::command('usage-ledger:prune-messages')->dailyAt('04:15')->withoutOverlapping()->onOneServer();

// Keeps the install-script/wheel digests warm so POST /api/events never
// resolves a GitHub release inline: that call has an 8s timeout while the
// client's curl gives up after 3s.
Schedule::command('client-artifacts:refresh')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('battlefield:recap daily')
    ->dailyAt('09:00')
    ->timezone('Asia/Ho_Chi_Minh');

Schedule::command('battlefield:recap weekly')
    ->weeklyOn(ScheduleClass::MONDAY, '09:00')
    ->timezone('Asia/Ho_Chi_Minh');

Schedule::command('battlefield:recap monthly')
    ->monthlyOn(1, '09:00')
    ->timezone('Asia/Ho_Chi_Minh');

Schedule::command('battlefield:recap yearly')
    ->yearlyOn(1, 1, '09:00')
    ->timezone('Asia/Ho_Chi_Minh');

Schedule::command('accounts:probe')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Anchor each account's rolling 5h Anthropic window at fixed clock times
// (03:45 and 08:45 UTC+7) with a one-token message. No retry/catch-up — a late
// run would start the window off-schedule.
Schedule::command('accounts:anchor-sessions')
    ->twiceDailyAt(3, 8, 45)
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping();

Schedule::command('accounts:sync-profiles')
    ->daily()
    ->withoutOverlapping();

// Model list prices for event costs. Daily always; hourly only while a model first seen in the last
// token_slayer.model_prices.hourly_window_hours has no price, so a new model is priced within the hour.
Schedule::command('model-prices:sync')
    ->dailyAt('06:00')
    ->timezone('Asia/Ho_Chi_Minh')
    ->withoutOverlapping();

Schedule::command('model-prices:sync --if-missing')
    ->hourly()
    ->withoutOverlapping();
