<?php

namespace App\Console\Commands\Archive;

use App\Console\Commands\Archive\Traits\ImportFtpTrait;
use Illuminate\Console\Command;

class ImportFtpCommand extends Command
{
    use ImportFtpTrait;

    protected $signature = 'archive:import-ftp';

    protected $description = 'Queue the import of the tasks JSON, images and PDFs waiting on the FTP server';

    public function handle(): int
    {
        if (!$this->triggerFtpImport()) {
            $this->error('Could not queue the FTP import.');
            return self::FAILURE;
        }

        $this->info('FTP import queued.');
        return self::SUCCESS;
    }
}
