<?php

use App\Services\SuperPdp\Emission\SandboxOutgoingStatusBatchRun;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('superpdp:sync-invoices --scheduled')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->when(fn () => config('services.superpdp.reception_schedule_enabled') === true);

Schedule::command('superpdp:sync-outgoing-statuses --env=sandbox')
    ->cron(SandboxOutgoingStatusBatchRun::CRON)
    ->when(fn () => app()->environment('sandbox') && SandboxOutgoingStatusBatchRun::enabled());
