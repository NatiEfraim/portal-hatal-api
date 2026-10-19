<?php

use App\Console\Commands\Archive\ImportTasksCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Artisan::command('inspire', function () {
//     $this->comment(Inspiring::quote());
// })->purpose('Display an inspiring quote')->hourly();

// every two minutes while testing
Schedule::command(ImportTasksCommand::class)->everyTwoMinutes()->withoutOverlapping();
