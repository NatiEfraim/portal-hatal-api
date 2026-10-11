<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class RunAllCommands extends Command
{
    protected $signature = 'run:all';

    protected $description = 'Run multiple Artisan commands in sequence';

    public function handle()
    {
        $this->call('migrate:fresh', ['--seed' => true]);
        $this->call('passport:client', [
            '--personal' => true,
            '--name' => config('auth.access_token_name'),
        ]);
        // $this->call('l5-swagger:generate');
        $this->call('optimize');
        $this->call('serve');
    }
}
