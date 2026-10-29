<?php

namespace App\Console\Commands\Archive\Traits;

use App\Services\ArchiveService;

trait ImportFtpTrait
{
    protected function triggerFtpImport(): bool
    {
        return app(ArchiveService::class)->queueFtpImport();
    }
}
