<?php

use App\Console\Commands\Archive\ImportFtpCommand;
use App\Console\Commands\Archive\ImportTasksCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// every two minutes while testing
Schedule::command(ImportTasksCommand::class)->everyTwoMinutes()->withoutOverlapping();

// pulls the files waiting on the FTP server and imports them, every five minutes
Schedule::command(ImportFtpCommand::class)->everyFiveMinutes()->withoutOverlapping();
