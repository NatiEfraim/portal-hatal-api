<?php

namespace App\Console\Commands\Archive\Traits;

use App\Services\ArchiveService;

trait ImportTasksTrait
{
    protected function triggerTasksImport(): bool
    {
        return app(ArchiveService::class)->queueTasksImport();
    }
}
