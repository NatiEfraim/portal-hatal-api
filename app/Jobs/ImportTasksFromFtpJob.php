<?php

namespace App\Jobs;

use App\Enums\HttpStatusEnum;
use App\Services\FtpImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Imports the files waiting on the FTP server; one import runs at a time and a failed one is retried. */
class ImportTasksFromFtpJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function handle(FtpImportService $ftpImportService): void
    {
        $result = $ftpImportService->importFromFtp();

        if ($result === HttpStatusEnum::ERROR) {
            throw new RuntimeException('Importing the files from the FTP server failed');
        }

        if ($result === HttpStatusEnum::MISSING) {
            Log::warning('ftp import skipped: the FTP connection is not configured (FTP_HOST)');
            return;
        }

        if ($result === HttpStatusEnum::NOT_FOUND) {
            return;
        }

        $import = $result['import'] ?? [];
        Log::info('ftp import', [
            'pulled' => $result['ftp']['staged'] + $result['ftp']['stored'],
            'imported' => $import['imported'] ?? 0,
            'updated' => $import['skipped'] ?? 0,
            'ftp errors' => $result['ftp']['errors'],
            'errors' => $import['errors'] ?? [],
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error($exception->getMessage());
    }
}
