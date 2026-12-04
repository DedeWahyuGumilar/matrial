<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| cPanel Background Queue Worker Schedule
|--------------------------------------------------------------------------
| Configure cPanel Cron Job (every minute):
| * * * * * /usr/local/bin/php /home/user/toko_core/artisan schedule:run >> /dev/null 2>&1
*/
Schedule::command('queue:work --stop-when-empty --max-time=50')
    ->everyMinute()
    ->withoutOverlapping();
