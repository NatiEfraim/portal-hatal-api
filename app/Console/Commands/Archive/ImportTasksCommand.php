<?php

namespace App\Console\Commands\Archive;

use App\Console\Commands\Archive\Traits\ImportTasksTrait;
use Illuminate\Console\Command;

class ImportTasksCommand extends Command
{
    use ImportTasksTrait;

    protected $signature = 'archive:import-tasks';

    protected $description = 'Queue the import of the tasks JSON and attachments waiting in the bucket';

    public function handle(): int
    {
        if (!$this->triggerTasksImport()) {
            $this->error('Could not queue the tasks import.');
            return self::FAILURE;
        }

        $this->info('Tasks import queued.');
        return self::SUCCESS;
    }
}
