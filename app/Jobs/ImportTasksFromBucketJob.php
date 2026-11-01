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

/** Imports the tasks JSON and attachments waiting in the bucket; one import runs at a time and a failed one is retried. */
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

        if ($result === HttpStatusEnum::NOT_FOUND) {
            return;
        }

        $attachments = collect($result['files'])->sum(fn ($file) => $file['attachments']['stored'] ?? 0) + $result['linked'];
        if ($result['imported'] || $result['skipped'] || $attachments || $result['errors']) {
            Log::info('tasks import', [
                'imported' => $result['imported'],
                'updated' => $result['skipped'],
                'attachments stored' => $attachments,
                'errors' => $result['errors'],
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('tasks import failed after all retries: ' . $exception->getMessage());
    }
}
