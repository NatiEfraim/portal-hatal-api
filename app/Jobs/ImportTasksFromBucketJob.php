<?php

namespace App\Jobs;

use App\Enums\HttpStatusEnum;
use App\Services\TaskImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Imports the tasks JSON waiting in the bucket (import-tasks) with their attachments (import-files).
 * One import runs at a time, and a failed import is retried.
 */
class ImportTasksFromBucketJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function handle(TaskImportService $taskImportService): void
    {
        $result = $taskImportService->importFromBucket();

        if ($result === HttpStatusEnum::ERROR) {
            throw new RuntimeException('Importing the tasks from the bucket failed');
        }

        // no JSON waiting: attachments uploaded after their JSON can still be linked
        if ($result === HttpStatusEnum::NOT_FOUND) {
            $linked = $taskImportService->linkStagedFiles();
            if ($linked) {
                Log::info("tasks import: {$linked} attachments linked");
            }
            return;
        }

        if ($result['imported'] || $result['errors']) {
            Log::info('tasks import', [
                'imported' => $result['imported'],
                'updated' => $result['skipped'],
                'errors' => $result['errors'],
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('tasks import failed after all retries: ' . $exception->getMessage());
    }
}
