<?php

namespace App\Services;

use App\Enums\FileTypeEnum;
use App\Enums\HttpStatusEnum;
use App\Enums\TaskActorTypeEnum;
use App\Enums\TaskStatusEnum;
use App\Models\File;
use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\TaskNote;
use App\Models\User;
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

    /** @var array<string, User> users resolved in the current task, by personal_id */
    private array $users = [];

    /** @var array<string, string> attachments uploaded to the import-files folder, by file uuid */
    private array $stagedFiles = [];

    private array $attachments = ['stored' => 0, 'missing' => []];

    public function __construct(private StorageService $StorageService, private TaskArchiveService $TaskArchiveService) {}

    /**
     * Imports every JSON file in the import folder of the bucket (the mobile app's "tasks" export).
     * Tasks, notes, files and history are matched by uuid, so importing the same file twice is safe.
     */
    public function importFromBucket()
    {
        try {
            $paths = collect($this->StorageService->disk()->files($this->tasksFolder()))
                ->filter(fn ($path) => str_ends_with(strtolower($path), '.json'))
                ->sort()
                ->values();

            if ($paths->isEmpty()) {
                return HttpStatusEnum::NOT_FOUND;
            }

            $this->stagedFiles = $this->stagedFiles();
            $files = collect($paths->map(fn ($path) => $this->importFile($path)));

            return [
                // the totals the web import dialog shows
                'imported' => $files->sum('created'),
                'skipped' => $files->sum('updated'),
                'errors' => $files->flatMap(fn ($file) => collect($file['errors'])->map(fn ($error) => [
                    'row' => $error['task'] ?? basename($file['file']),
                    'message' => $error['message'],
                ]))->values()->all(),
                'files' => $files->map(fn ($file) => collect($file)->except('task_uuids')->all())->all(),
                'tasks' => $this->summary($files->pluck('task_uuids')->flatten()->unique()->all()),
            ];
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    /** Puts an uploaded tasks export in the import folder of the bucket, then imports the folder. */
    public function importUpload(UploadedFile $upload)
    {
        try {
            $name = preg_replace('/[^\w.\-]/', '_', basename(str_replace('\\', '/', $upload->getClientOriginalName())));
            $name = str_ends_with(strtolower($name), '.json') ? $name : 'tasks_' . now()->format('Y-m-d_H-i-s') . '.json';
            $this->StorageService->disk()->put($this->tasksFolder() . '/' . $name, file_get_contents($upload->getRealPath()));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }

        return $this->importFromBucket();
    }

    /** Puts an attachment named "<file uuid>.<extension>" in the import-files folder of the bucket. */
    public function stageFile(string $name, string $contents): bool
    {
        return (bool) $this->StorageService->disk()->put($this->filesFolder() . '/' . strtolower($name), $contents);
    }

    /**
     * Links the attachments waiting in the import-files folder to the files already imported from the JSON,
     * and refreshes the archive entries of their tasks. Returns how many files are now stored.
     */
    public function linkStagedFiles(): int
    {
        $this->stagedFiles = $this->stagedFiles();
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

    private function tasksFolder(): string
    {
        return trim(config('filesystems.import_tasks_dir', 'import-tasks'), '/');
    }

    private function filesFolder(): string
    {
        return trim(config('filesystems.import_files_dir', 'import-files'), '/');
    }

    private function importFile(string $path): array
    {
        $result = ['file' => $path, 'created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => [], 'task_uuids' => []];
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
                $result['errors'][] = ['task' => $task['uuid'] ?? "#" . ($index + 1), 'message' => $e->getMessage()];
                Log::error("task import failed ({$path}): " . $e->getMessage());
            }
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
    // when it is there it is copied to the files folder, otherwise it is reported as missing and
    // picked up by a later import
    private function importNoteFile(TaskNote $note, array $data): void
    {
        $disk = $this->StorageService->disk();
        $file = File::firstOrNew(['uuid' => $data['uuid']]);
        $staged = $this->stagedFiles[strtolower($data['uuid'])] ?? null;

        $path = $staged
            ? $this->storedPath($data['uuid'], $staged)
            : ($file->path ?? $this->storedPath($data['uuid'], $data['name']));
        $stored = $disk->exists($path);
        if (!$stored && $staged) {
            $disk->copy($staged, $path);
            $stored = true;
        }

        $file->forceFill([
            'uuid' => $data['uuid'],
            'fileable_type' => TaskNote::class,
            'fileable_id' => $note->id,
            'disk' => $this->StorageService->diskName(),
            'path' => $path,
            'name' => $data['name'],
            'mime_type' => $data['mime_type'] ?? ($staged ? $disk->mimeType($staged) : null),
            'type' => FileTypeEnum::TASK_NOTE_FILE->value,
        ])->save();

        if ($stored) {
            $this->attachments['stored']++;
        } else {
            $this->attachments['missing'][] = $data['name'];
        }
    }

    private function storedPath(string $uuid, string $nameWithExtension): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($nameWithExtension, PATHINFO_EXTENSION)));
        $folder = trim(config('filesystems.task_files_dir', 'files'), '/');

        return "{$folder}/{$uuid}" . ($extension ? ".{$extension}" : '');
    }

    /** @return array<string, string> file uuid => path in the import-files folder */
    private function stagedFiles(): array
    {
        return collect($this->StorageService->disk()->files($this->filesFolder()))
            ->mapWithKeys(fn ($path) => [strtolower(pathinfo($path, PATHINFO_FILENAME)) => $path])
            ->all();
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
