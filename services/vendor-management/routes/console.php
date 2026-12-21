<?php

use App\Console\Commands\SyncSermsReimbursementsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hourly pull fail-safe for SERMS reimbursements when webhook delivery is unavailable.
Schedule::command(SyncSermsReimbursementsCommand::class)->hourly()->withoutOverlapping();
