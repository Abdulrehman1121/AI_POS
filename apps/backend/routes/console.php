<?php

use App\Services\StockExpiryService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('inventory:expiry-alerts', function (StockExpiryService $expiry) {
    $this->info($expiry->scan().' stock expiry alerts created.');
})->purpose('Notify branch staff about expiring or expired stock that remains on hand');

Schedule::command('inventory:expiry-alerts')->hourly()->withoutOverlapping();
