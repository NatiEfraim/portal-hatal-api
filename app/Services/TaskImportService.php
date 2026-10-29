<?php

namespace App\Services;

use App\Enums\FileTypeEnum;
use App\Enums\HttpStatusEnum;
use App\Enums\ImportedFilePrefixEnum;
use App\Enums\TaskActorTypeEnum;
use App\Enums\TaskStatusEnum;
use App\Models\File;
use App\Models\Task;
use App\Models\TaskDueDateRequest;
use App\Models\TaskHistory;
use App\Models\TaskNote;
use App\Models\User;
use Aws\Exception\AwsException;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaskImportService
{
    // the mobile API runs in UTC, so the times in its export are UTC
    private const EXPORT_TIMEZONE = 'UTC';

    // an empty folder in S3 / MinIO disappears, so each import folder keeps this empty file
    private const FOLDER_PLACEHOLDER = '.keep';

    /** @var array<string, User> users resolved in the current task, by personal_id */
    private array $users = [];

    /** @var array<string, string> attachments uploaded to the import-files folder, by file uuid */
    private array $stagedFiles = [];

    private array $attachments = ['stored' => 0, 'missing' => []];

    /** @var array<int, array> ZIPs unpacked from the import-files folder in this run */
    private array $extracted = [];

    public function __construct(private StorageService $StorageService, private TaskArchiveService $TaskArchiveService) {}

    /**
     * Imports what is waiting in the bucket (the web import, the endpoint and the scheduled job all run this):
     * every tasks JSON in import-jsons, moved to loaded-jsons once all its tasks are loaded, and the attachments
     * in import-files (ZIPs are unpacked first), moved to loaded-files once linked to their task.
     * Tasks, notes, files and history are matched by uuid, so importing the same file twice is safe.
     */
    public function importFromBucket()
    {
        try {
            $this->ensureFolders();

            $paths = collect($this->filesIn($this->jsonsFolder()))
                ->filter(fn ($path) => str_ends_with(strtolower($path), '.json'))
                ->sort()
                ->values();

            $this->extractStagedZips();
            $this->stagedFiles = $this->listStagedFiles();
            if ($paths->isEmpty() && !$this->stagedFiles && !$this->extracted) {
                return HttpStatusEnum::NOT_FOUND;
            }

            $files = collect($paths->map(fn ($path) => $this->importFile($path)));
            $linked = $this->linkStaged();

            return [
                // the totals the web import dialog shows
                'imported' => $files->sum('created'),
                'skipped' => $files->sum('updated'),
                'errors' => $files->flatMap(fn ($file) => collect($file['errors'])->map(fn ($error) => [
                    'row' => $error['task'] ?? basename($file['file']),
                    'message' => $error['message'],
                ]))->values()->all(),
                'files' => $files->map(fn ($file) => collect($file)->except('task_uuids')->all())->all(),
                'linked' => $linked,
                'extracted' => $this->extracted,
                'tasks' => $this->summary($files->pluck('task_uuids')->flatten()->unique()->all()),
            ];
        } catch (\Exception $e) {
            Log::error($this->reason($e));
            return HttpStatusEnum::ERROR;
        }
    }

    /** Puts an uploaded tasks export in the import folder of the bucket, then imports the folder. */
    public function importUpload(UploadedFile $upload)
    {
        try {
            $name = preg_replace('/[^\w.\-]/', '_', basename(str_replace('\\', '/', $upload->getClientOriginalName())));
            $name = str_ends_with(strtolower($name), '.json') ? $name : 'tasks_' . now()->format('Y-m-d_H-i-s') . '.json';
            $this->StorageService->disk()->put($this->jsonsFolder() . '/' . $name, file_get_contents($upload->getRealPath()));
        } catch (\Exception $e) {
            Log::error($this->reason($e));
            return HttpStatusEnum::ERROR;
        }

        return $this->importFromBucket();
    }

    /** Puts an attachment named "<file uuid>.<extension>" in the import-files folder of the bucket. */
    public function stageFile(string $name, string $contents): bool
    {
        return (bool) $this->StorageService->disk()->put($this->filesFolder() . '/' . strtolower($name), $contents);
    }

    /** Links the attachments waiting in the import-files folder (see linkStaged). Returns how many were stored. */
    public function linkStagedFiles(): int
    {
        $this->extractStagedZips();

        return $this->linkStaged();
    }

    /**
     * Links the attachments still waiting in the import-files folder to files already imported from an
     * earlier JSON, and refreshes the archive entries of their tasks. Returns how many were stored.
     */
    private function linkStaged(): int
    {
        $this->stagedFiles = $this->listStagedFiles();
        $this->attachments = ['stored' => 0, 'missing' => []];
        if (!$this->stagedFiles) {
            return 0;
        }

        $tasks = [];
        $files = File::where('type', FileTypeEnum::TASK_NOTE_FILE->value)
            ->where('fileable_type', TaskNote::class)
            ->whereIn('uuid', array_keys($this->stagedFiles))
            ->with('fileable.task')
            ->get();

        foreach ($files as $file) {
            $note = $file->fileable;
            if (!$note?->task) {
                continue;
            }
            DB::transaction(fn () => $this->importNoteFile($note, [
                'uuid' => $file->uuid,
                'name' => $file->name,
                'mime_type' => $file->mime_type,
            ]));
            $tasks[$note->task->id] = $note->task;
        }

        foreach ($tasks as $task) {
            if ($task->status->isFinal()) {
                $this->TaskArchiveService->sync($task);
            }
        }

        return $this->attachments['stored'];
    }

    public function jsonsFolder(): string
    {
        return trim(config('filesystems.import_jsons_dir', 'import-jsons'), '/');
    }

    public function filesFolder(): string
    {
        return trim(config('filesystems.import_files_dir', 'import-files'), '/');
    }

    private function loadedJsonsFolder(): string
    {
        return trim(config('filesystems.loaded_jsons_dir', 'loaded-jsons'), '/');
    }

    public function loadedFilesFolder(): string
    {
        return trim(config('filesystems.loaded_files_dir', 'loaded-files'), '/');
    }

    // the four folders of the import always exist in the bucket, even when empty
    private function ensureFolders(): void
    {
        $disk = $this->StorageService->disk();
        foreach ([$this->jsonsFolder(), $this->filesFolder(), $this->loadedJsonsFolder(), $this->loadedFilesFolder()] as $folder) {
            $placeholder = "{$folder}/" . self::FOLDER_PLACEHOLDER;
            if (!$disk->exists($placeholder)) {
                $disk->put($placeholder, '');
            }
        }
    }

    // the files in a folder, without hidden files such as the folder placeholder
    private function filesIn(string $folder): array
    {
        return collect($this->StorageService->disk()->files($folder))
            ->reject(fn ($path) => str_starts_with(basename($path), '.'))
            ->values()
            ->all();
    }

    // moves a processed file out of its import folder, keeping it as a backup under a dated name
    // (never overwriting an earlier backup); a file pulled from FTP already has its dated name
    private function backup(string $path, string $folder): string
    {
        $disk = $this->StorageService->disk();
        $stamp = now()->format('Y-m-d_H-i-s');
        $target = $folder . '/' . (ImportedFilePrefixEnum::uuidIn(basename($path)) ? '' : "{$stamp}_") . basename($path);
        for ($copy = 2; $disk->exists($target); $copy++) {
            $target = "{$folder}/{$stamp}_{$copy}_" . basename($path);
        }
        $this->StorageService->moveFile($path, $target);

        return $target;
    }

    private function importFile(string $path): array
    {
        $result = ['file' => $path, 'created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => [], 'task_uuids' => [], 'backup' => null];
        $this->attachments = ['stored' => 0, 'missing' => []];

        $tasks = json_decode($this->StorageService->disk()->get($path), true)['tasks'] ?? null;
        if (!is_array($tasks)) {
            $result['errors'][] = ['task' => null, 'message' => 'the file is not a tasks export (missing "tasks" list)'];
            return $result;
        }

        foreach ($tasks as $index => $task) {
            try {
                $validator = Validator::make(is_array($task) ? $task : [], $this->rules());
                if ($validator->fails()) {
                    throw new \InvalidArgumentException($validator->errors()->first());
                }

                $result[$this->importTask($task)]++;
                $result['task_uuids'][] = $task['uuid'];
            } catch (\Exception $e) {
                $result['failed']++;
                $result['errors'][] = ['task' => $task['uuid'] ?? "#" . ($index + 1), 'message' => $this->reason($e)];
                Log::error("task import failed ({$path}): " . $this->reason($e));
            }
        }

        // a file with failed tasks stays in import-jsons, so it can be fixed and imported again
        if (!$result['failed']) {
            $result['backup'] = $this->backup($path, $this->loadedJsonsFolder());
        }

        return $result + ['attachments' => $this->attachments];
    }

    /** @return 'created'|'updated' */
    private function importTask(array $data): string
    {
        $this->users = [];

        return DB::transaction(function () use ($data) {
            $task = Task::withTrashed()->firstOrNew(['uuid' => $data['uuid']]);
            $status = $task->exists ? 'updated' : 'created';

            $this->saveAsIs($task, [
                'title' => $data['title'],
                'description' => $data['description'] ?? '',
                'status' => $data['status'],
                'due_at' => $this->time($data['due_at']),
                'closed_at' => $this->time($data['closed_at'] ?? null),
                'created_by' => $this->user($data['creator'] ?? null)?->id,
                'created_at' => $this->time($data['created_at'] ?? null) ?? now(),
                'updated_at' => $this->time($data['updated_at'] ?? null) ?? now(),
            ]);

            $task->assignees()->sync(collect($data['assignees'])->mapWithKeys(fn ($assignee) => [
                $this->user($assignee)->id => [
                    'assigned_at' => $this->time($assignee['assigned_at'] ?? null) ?? $task->created_at,
                    'finished_at' => $this->time($assignee['finished_at'] ?? null),
                ],
            ])->all());

            // an export without the "managers" list (an older app version) leaves the managers as they are
            if (isset($data['managers'])) {
                $task->managers()->sync(collect($data['managers'])->mapWithKeys(fn ($manager) => [
                    $this->user($manager)->id => [],
                ])->all());
            }

            foreach ($data['due_date_requests'] ?? [] as $requestData) {
                $request = TaskDueDateRequest::firstOrNew(['uuid' => $requestData['uuid']]);
                $this->saveAsIs($request, [
                    'task_id' => $task->id,
                    'requested_by' => $this->user($requestData['requester'] ?? null)?->id,
                    'reviewed_by' => $this->user($requestData['reviewer'] ?? null)?->id,
                    'status' => $requestData['status'],
                    'original_due_at' => $this->time($requestData['original_due_at']),
                    'requested_due_at' => $this->time($requestData['requested_due_at']),
                    'note' => $requestData['note'] ?? null,
                    'review_note' => $requestData['review_note'] ?? null,
                    'created_at' => $this->time($requestData['created_at'] ?? null) ?? $task->created_at,
                    'updated_at' => $this->time($requestData['updated_at'] ?? null) ?? $task->created_at,
                ]);
            }

            foreach ($data['notes'] ?? [] as $noteData) {
                $note = TaskNote::withTrashed()->firstOrNew(['uuid' => $noteData['uuid']]);
                $this->saveAsIs($note, [
                    'task_id' => $task->id,
                    'user_id' => $this->user($noteData['user'] ?? null)?->id,
                    'note' => $noteData['note'] ?? '',
                    'actor_type' => $noteData['actor_type'],
                    'created_at' => $this->time($noteData['created_at'] ?? null) ?? $task->created_at,
                    'updated_at' => $this->time($noteData['created_at'] ?? null) ?? $task->created_at,
                ]);

                foreach ($noteData['files'] ?? [] as $fileData) {
                    $this->importNoteFile($note, $fileData);
                }
            }

            foreach ($data['history'] ?? [] as $historyData) {
                $history = TaskHistory::firstOrNew(['uuid' => $historyData['uuid']]);
                $this->saveAsIs($history, [
                    'task_id' => $task->id,
                    'user_id' => $this->user($historyData['user'] ?? null)?->id,
                    'actor_type' => $historyData['actor_type'],
                    'changes' => $historyData['changes'],
                    'created_at' => $this->time($historyData['created_at'] ?? null) ?? $task->created_at,
                    'updated_at' => $this->time($historyData['created_at'] ?? null) ?? $task->created_at,
                ]);
            }

            if ($task->status->isFinal()) {
                $this->TaskArchiveService->sync($task);
            }

            return $status;
        });
    }

    // the attachment itself is uploaded to the import-files folder as "<file uuid>.<extension>";
    // when it is there it is moved to the loaded-files folder, otherwise it is reported as missing and
    // picked up by a later import
    private function importNoteFile(TaskNote $note, array $data): void
    {
        $disk = $this->StorageService->disk();
        $file = File::firstOrNew(['uuid' => $data['uuid']]);
        $staged = $this->stagedFiles[strtolower($data['uuid'])] ?? null;
        $mimeType = $data['mime_type'] ?? ($staged ? $disk->mimeType($staged) : null);

        $path = $staged
            ? $this->stagedTarget($data['uuid'], $staged)
            : ($file->path ?? $this->storedPath($data['uuid'], $data['name']));
        $stored = $disk->exists($path);
        if ($staged) {
            // the uploaded copy leaves import-files: moved to loaded-files, or dropped when already there
            $stored ? $disk->delete($staged) : $this->StorageService->moveFile($staged, $path);
            $stored = true;
        }

        $file->forceFill([
            'uuid' => $data['uuid'],
            'fileable_type' => TaskNote::class,
            'fileable_id' => $note->id,
            'disk' => $this->StorageService->diskName(),
            'path' => $path,
            'name' => $data['name'],
            'mime_type' => $mimeType,
            'type' => FileTypeEnum::TASK_NOTE_FILE->value,
        ])->save();

        if ($stored) {
            $this->attachments['stored']++;
        } else {
            $this->attachments['missing'][] = $data['name'];
        }
    }

    // an attachment pulled from FTP keeps its generated name in loaded-files
    private function stagedTarget(string $uuid, string $staged): string
    {
        return ImportedFilePrefixEnum::uuidIn(basename($staged))
            ? $this->loadedFilesFolder() . '/' . basename($staged)
            : $this->storedPath($uuid, $staged);
    }

    private function storedPath(string $uuid, string $nameWithExtension): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($nameWithExtension, PATHINFO_EXTENSION)));

        return $this->loadedFilesFolder() . "/{$uuid}" . ($extension ? ".{$extension}" : '');
    }

    /** @return array<string, string> file uuid => path in the import-files folder */
    private function listStagedFiles(): array
    {
        return collect($this->filesIn($this->filesFolder()))
            ->mapWithKeys(fn ($path) => [ImportedFilePrefixEnum::uuidIn(basename($path)) ?? strtolower(pathinfo($path, PATHINFO_FILENAME)) => $path])
            ->all();
    }

    // a ZIP uploaded to the import-files folder is unpacked next to it, then kept in loaded-files/zips
    private function extractStagedZips(): void
    {
        $this->extracted = [];
        $zips = collect($this->filesIn($this->filesFolder()))->filter(fn ($path) => str_ends_with(strtolower($path), '.zip'));

        foreach ($zips as $path) {
            try {
                $files = $this->extractZip($path);
                $this->backup($path, $this->loadedFilesFolder() . '/zips');
                $this->extracted[] = ['zip' => basename($path), 'files' => $files];
                Log::info("tasks import: {$files} files unpacked from " . basename($path));
            } catch (\Exception $e) {
                $this->extracted[] = ['zip' => basename($path), 'error' => $this->reason($e)];
                Log::error("extracting {$path} failed: " . $this->reason($e));
            }
        }
    }

    /** @return int how many files were taken out of the ZIP */
    private function extractZip(string $path): int
    {
        $disk = $this->StorageService->disk();
        $local = tempnam(sys_get_temp_dir(), 'import_zip_');

        try {
            $source = $disk->readStream($path);
            $target = fopen($local, 'w');
            stream_copy_to_stream($source, $target);
            fclose($target);
            fclose($source);

            $zip = new \ZipArchive();
            if ($zip->open($local) !== true) {
                throw new \RuntimeException('not a valid ZIP file');
            }

            $allowed = config('archive.allowed_extensions', []);
            $maxEntries = (int) config('archive.zip_max_entries', 5000);
            $maxBytes = (int) config('archive.file_max_kb', 102400) * 1024;
            $count = 0;

            for ($i = 0; $i < min($zip->numFiles, $maxEntries); $i++) {
                $stat = $zip->statIndex($i);
                $entry = str_replace('\\', '/', $stat['name'] ?? '');
                $name = basename($entry);
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

                // folders, macOS metadata, hidden, too large and unsupported files are skipped
                if ($name === '' || str_ends_with($entry, '/') || str_contains($entry, '__MACOSX') || str_starts_with($name, '.')
                    || ($stat['size'] ?? 0) > $maxBytes || !in_array($extension, $allowed, true)) {
                    continue;
                }

                $stream = $zip->getStream($stat['name']);
                $disk->put($this->filesFolder() . '/' . $name, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                $count++;
            }
            $zip->close();

            return $count;
        } finally {
            @unlink($local);
        }
    }

    // app users are matched by personal_id (ID number); missing ones are created without a
    // personal_number, so they cannot log in to the portal
    private function user(?array $data): ?User
    {
        $personalId = $data['personal_id'] ?? null;
        if (empty($personalId)) {
            return null;
        }

        return $this->users[$personalId] ??= User::where('personal_id', $personalId)->first()
            ?? $this->createUser($data);
    }

    private function createUser(array $data): User
    {
        $user = new User(['full_name' => $data['full_name'] ?? null, 'personal_id' => $data['personal_id']]);
        if (!empty($data['uuid']) && !User::where('uuid', $data['uuid'])->exists()) {
            $user->uuid = $data['uuid'];
        }
        $user->save();

        return $user;
    }

    // the storage error behind a failure (e.g. S3 "AccessDenied"), so the log says why and not only what
    private function reason(\Throwable $e): string
    {
        for ($previous = $e->getPrevious(); $previous; $previous = $previous->getPrevious()) {
            if ($previous instanceof AwsException) {
                return "{$e->getMessage()} ({$previous->getAwsErrorCode()}: {$previous->getAwsErrorMessage()})";
            }
        }

        return $e->getPrevious() ? "{$e->getMessage()} ({$e->getPrevious()->getMessage()})" : $e->getMessage();
    }

    private function time(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value, self::EXPORT_TIMEZONE)->setTimezone(config('app.timezone')) : null;
    }

    // keeps the timestamps from the export instead of the import time
    private function saveAsIs(Model $model, array $attributes): void
    {
        $model->forceFill($attributes);
        $model->timestamps = false;
        $model->save();
        $model->timestamps = true;
    }

    private function summary(array $taskUuids): array
    {
        return Task::withTrashed()
            ->whereIn('uuid', $taskUuids)
            ->with(['creator', 'assignees'])
            ->withCount(['notes', 'histories'])
            ->orderBy('created_at')
            ->get()
            ->map(fn (Task $task) => [
                'uuid' => $task->uuid,
                'title' => $task->title,
                'status' => $task->status->displayName(),
                'due_at' => $task->due_at?->toDateTimeString(),
                'closed_at' => $task->closed_at?->toDateTimeString(),
                'creator' => $task->creator?->full_name,
                'assignees' => $task->assignees->pluck('full_name')->all(),
                'notes' => $task->notes_count,
                'files' => File::where('fileable_type', TaskNote::class)
                    ->whereIn('fileable_id', $task->notes()->withTrashed()->select('id'))
                    ->count(),
                'history' => $task->histories_count,
            ])
            ->all();
    }

    private function rules(): array
    {
        $actorTypes = Rule::enum(TaskActorTypeEnum::class);

        return [
            'uuid' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status' => ['required', Rule::enum(TaskStatusEnum::class)],
            'due_at' => ['required', 'date'],
            'closed_at' => ['nullable', 'date'],
            'created_at' => ['nullable', 'date'],
            'updated_at' => ['nullable', 'date'],
            'creator' => ['nullable', 'array'],
            'creator.personal_id' => ['nullable', 'string'],
            'assignees' => ['present', 'array'],
            'assignees.*.personal_id' => ['required', 'string'],
            'assignees.*.assigned_at' => ['nullable', 'date'],
            'assignees.*.finished_at' => ['nullable', 'date'],
            'managers' => ['nullable', 'array'],
            'managers.*.personal_id' => ['required', 'string'],
            'due_date_requests' => ['nullable', 'array'],
            'due_date_requests.*.uuid' => ['required', 'uuid'],
            'due_date_requests.*.status' => ['required', 'string', 'max:255'],
            'due_date_requests.*.original_due_at' => ['required', 'date'],
            'due_date_requests.*.requested_due_at' => ['required', 'date'],
            'due_date_requests.*.note' => ['nullable', 'string'],
            'due_date_requests.*.review_note' => ['nullable', 'string'],
            'due_date_requests.*.requester.personal_id' => ['nullable', 'string'],
            'due_date_requests.*.reviewer.personal_id' => ['nullable', 'string'],
            'due_date_requests.*.created_at' => ['nullable', 'date'],
            'due_date_requests.*.updated_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'array'],
            'notes.*.uuid' => ['required', 'uuid'],
            'notes.*.note' => ['nullable', 'string'],
            'notes.*.actor_type' => ['required', $actorTypes],
            'notes.*.created_at' => ['nullable', 'date'],
            'notes.*.files' => ['nullable', 'array'],
            'notes.*.files.*.uuid' => ['required', 'uuid'],
            'notes.*.files.*.name' => ['required', 'string', 'max:255'],
            'history' => ['nullable', 'array'],
            'history.*.uuid' => ['required', 'uuid'],
            'history.*.actor_type' => ['required', $actorTypes],
            'history.*.changes' => ['present', 'array'],
            'history.*.created_at' => ['nullable', 'date'],
        ];
    }
}
