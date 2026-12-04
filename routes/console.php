<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly database retention cleanup. Requires the standard Laravel cron entry
// (`* * * * * cd <app> && php artisan schedule:run`), see
// docs/deployment/data-retention-ubuntu.md. Switch off with
// DATA_RETENTION_SCHEDULE_ENABLED=false without touching anything else.
Schedule::command('retention:cleanup')
    ->dailyAt('02:00')
    ->withoutOverlapping(120)
    ->when(fn(): bool => (bool)config('delivery_note_processor.retention_schedule_enabled'));
