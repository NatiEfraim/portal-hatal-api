<?php

namespace App\Services;

use App\Enums\FileTypeEnum;
use App\Enums\HttpStatusEnum;
use App\Enums\ImportedFilePrefixEnum;
use App\Enums\TaskActorTypeEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TicketStatusEnum;
use App\Models\File;
use App\Models\Task;
use App\Models\TaskDueDateRequest;
use App\Models\TaskHistory;
use App\Models\TaskNote;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Services\Traits\ImportsChatNotes;
use Aws\Exception\AwsException;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Imports the app's exports: the tasks JSON, the tickets JSON and the files sent in their chats. */
class TaskImportService
{
    use ImportsChatNotes;

    private const FOLDER_PLACEHOLDER = '.keep';

    /** The list a JSON export holds, which tells a tasks export from a tickets export (their file names look the same). */
    private const TASKS = 'tasks';
    private const TICKETS = 'tickets';

    /** @var array<string, User> by personal_id */
    private array $users = [];

    /** @var array<string, string> import-files paths, by file uuid */
    private array $stagedFiles = [];

    private array $attachments = ['stored' => 0, 'missing' => []];

    /** @var array<int, array> ZIPs unpacked in this run */
    private array $extracted = [];

    public function __construct(
        private StorageService $StorageService,
        private TaskArchiveService $TaskArchiveService,
        private TicketArchiveService $TicketArchiveService,
    ) {}

    /** Imports the tasks / tickets JSON and attachments waiting in the bucket, then moves them to the loaded folders. */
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
                'imported' => $files->sum('created'),
                'skipped' => $files->sum('updated'),
                'errors' => $files->flatMap(fn ($file) => collect($file['errors'])->map(fn ($error) => [
                    'row' => $error['task'] ?? basename($file['file']),
                    'message' => $error['message'],
                ]))->values()->all(),
                'files' => $files->map(fn ($file) => collect($file)->except(['task_uuids', 'ticket_uuids'])->all())->all(),
                'linked' => $linked,
                'extracted' => $this->extracted,
                'tasks' => $this->summary($files->pluck('task_uuids')->flatten()->unique()->all()),
                'tickets' => $this->ticketSummary($files->pluck('ticket_uuids')->flatten()->unique()->all()),
            ];
        } catch (\Exception $e) {
            Log::error($this->reason($e));
            return HttpStatusEnum::ERROR;
        }
    }

    /** Puts an uploaded tasks or tickets export in the import folder of the bucket, then imports the folder. */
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

    /** Unpacks any ZIP and links the attachments waiting in import-files; returns how many were stored. */
    public function linkStagedFiles(): int
    {
        $this->extractStagedZips();

        return $this->linkStaged();
    }

    /** Links the waiting attachments to their messages and refreshes the archive entries; returns how many were stored. */
    private function linkStaged(): int
    {
        $this->stagedFiles = $this->listStagedFiles();
        $this->attachments = ['stored' => 0, 'missing' => []];
        if (!$this->stagedFiles) {
            return 0;
        }

        $chats = [];
        $files = File::whereIn('type', [FileTypeEnum::TASK_NOTE_FILE->value, FileTypeEnum::TICKET_NOTE_FILE->value])
            ->whereIn('uuid', array_keys($this->stagedFiles))
            ->with('fileable')
            ->get();

        foreach ($files as $file) {
            $note = $file->fileable;
            $chat = $note?->chat;
            if (!$chat) {
                continue;
            }
            DB::transaction(fn () => $this->importNoteFile($note, [
                'uuid' => $file->uuid,
                'name' => $file->name,
                'mime_type' => $file->mime_type,
                'duration' => $file->duration,
            ], FileTypeEnum::from($file->type)));
            $chats[$chat::class . ':' . $chat->id] = $chat;
        }

        foreach ($chats as $chat) {
            $this->syncArchive($chat);
        }

        return $this->attachments['stored'];
    }

    /** Refreshes the archive entry of a closed task or a closed ticket; an open one has no entry. */
    private function syncArchive(Task|Ticket $chat): void
    {
        if ($chat instanceof Task && $chat->status->isFinal()) {
            $this->TaskArchiveService->sync($chat);
        }

        if ($chat instanceof Ticket && $chat->status === TicketStatusEnum::CLOSED) {
            $this->TicketArchiveService->sync($chat);
        }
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

    private function rejectedJsonsFolder(): string
    {
        return trim(config('filesystems.rejected_jsons_dir', 'rejected-jsons'), '/');
    }

    /** Creates the four import folders; each keeps a placeholder file because an empty S3 / MinIO folder vanishes. */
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

    /** The files in a folder, without hidden files such as the placeholder. */
    private function filesIn(string $folder): array
    {
        return collect($this->StorageService->disk()->files($folder))
            ->reject(fn ($path) => str_starts_with(basename($path), '.'))
            ->values()
            ->all();
    }

    /** Moves a processed file to a loaded folder as a dated backup, never overwriting an earlier one. */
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

    /** Moves a JSON that can never be imported to rejected-jsons, so later runs do not read it again; null when the move failed. */
    private function reject(string $path): ?string
    {
        try {
            return $this->backup($path, $this->rejectedJsonsFolder());
        } catch (\Throwable $e) {
            Log::error("moving {$path} to " . $this->rejectedJsonsFolder() . ' failed: ' . $this->reason($e));
            return null;
        }
    }

    /** Imports one tasks / tickets JSON; moved to loaded-jsons when every row loaded, to rejected-jsons when it is no export. */
    private function importFile(string $path): array
    {
        $result = ['file' => $path, 'kind' => null, 'created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => [], 'task_uuids' => [], 'ticket_uuids' => [], 'backup' => null, 'rejected' => null];
        $this->attachments = ['stored' => 0, 'missing' => []];

        $document = json_decode($this->StorageService->disk()->get($path), true);
        $kind = collect([self::TASKS, self::TICKETS])->first(fn ($kind) => is_array($document[$kind] ?? null));
        if (!$kind) {
            $result['rejected'] = $this->reject($path);
            $result['errors'][] = ['task' => null, 'message' => 'the file is not a tasks or tickets export (missing "tasks" / "tickets" list)'
                . ($result['rejected'] ? ', moved to ' . $this->rejectedJsonsFolder() : '')];
            return $result;
        }

        $result['kind'] = $kind;
        $isTasks = $kind === self::TASKS;

        foreach ($document[$kind] as $index => $row) {
            try {
                $validator = Validator::make(is_array($row) ? $row : [], $isTasks ? $this->rules() : $this->ticketRules());
                if ($validator->fails()) {
                    throw new \InvalidArgumentException($validator->errors()->first());
                }

                $result[$isTasks ? $this->importTask($row) : $this->importTicket($row)]++;
                $result[$isTasks ? 'task_uuids' : 'ticket_uuids'][] = $row['uuid'];
            } catch (\Throwable $e) {
                $result['failed']++;
                $result['errors'][] = ['task' => $row['uuid'] ?? "#" . ($index + 1), 'message' => $this->reason($e)];
                Log::error("{$kind} import failed ({$path}): " . $this->reason($e));
            }
        }

        if (!$result['failed']) {
            $result['backup'] = $this->backup($path, $this->loadedJsonsFolder());
        }

        return $result + ['attachments' => $this->attachments];
    }

    /** Saves one task with its people, requests, notes and history; returns 'created' or 'updated'. */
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

            $this->importNotes($task, $data['notes'] ?? [], TaskNote::class, 'task_id', FileTypeEnum::TASK_NOTE_FILE);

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

    /** Saves a ticket with its chat, returns 'created' or 'updated'; the export replaces the saved ticket. */
    private function importTicket(array $data): string
    {
        $this->users = [];

        return DB::transaction(function () use ($data) {
            $ticket = Ticket::firstOrNew(['uuid' => $data['uuid']]);
            $status = $ticket->exists ? 'updated' : 'created';

            $this->saveAsIs($ticket, [
                'serial_number' => $data['serial_number'] ?? null,
                'user_id' => $this->user($data['user'] ?? null)?->id,
                'status' => $data['status'],
                'closed_at' => $this->time($data['closed_at'] ?? null),
                'created_at' => $this->time($data['created_at'] ?? null) ?? now(),
                'updated_at' => $this->time($data['updated_at'] ?? null) ?? now(),
            ]);

            $this->importNotes($ticket, $data['notes'] ?? [], TicketNote::class, 'ticket_id', FileTypeEnum::TICKET_NOTE_FILE);

            $this->syncArchive($ticket);

            return $status;
        });
    }

    /** Links an attachment to its message: moves it to loaded-files, or reports it missing for a later import. */
    private function importNoteFile(TaskNote|TicketNote $note, array $data, FileTypeEnum $type): void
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
            $stored ? $disk->delete($staged) : $this->StorageService->moveFile($staged, $path);
            $stored = true;
        }

        $file->forceFill([
            'uuid' => $data['uuid'],
            'fileable_type' => $note->getMorphClass(),
            'fileable_id' => $note->id,
            'disk' => $this->StorageService->diskName(),
            'path' => $path,
            'name' => $data['name'],
            'mime_type' => $mimeType,
            'type' => $type->value,
            'duration' => $data['duration'] ?? null,
        ])->save();

        if ($stored) {
            $this->attachments['stored']++;
        } else {
            $this->attachments['missing'][] = $data['name'];
        }
    }

    /** An attachment pulled from FTP keeps its generated name in loaded-files; any other is stored as "<uuid>.<extension>". */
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

    /** The attachments waiting in import-files, as file uuid => path. */
    private function listStagedFiles(): array
    {
        return collect($this->filesIn($this->filesFolder()))
            ->mapWithKeys(fn ($path) => [ImportedFilePrefixEnum::uuidIn(basename($path)) ?? strtolower(pathinfo($path, PATHINFO_FILENAME)) => $path])
            ->all();
    }

    /** Unpacks each ZIP in import-files next to it, then keeps the ZIP in loaded-files/zips. */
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

    /** Copies the supported files of a ZIP into import-files; returns how many were taken out. */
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

    /** Finds the app user by personal_id, creating one without a personal_number (so it cannot log in) when missing. */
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

    /** The message of a failure with the storage error behind it (e.g. S3 "AccessDenied"), so the log says why. */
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
        return $value ? Carbon::parse($value, config('archive.export_timezone', 'UTC'))->setTimezone(config('app.timezone')) : null;
    }

    /** Saves a model keeping the timestamps from the export instead of the import time. */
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

    private function ticketSummary(array $ticketUuids): array
    {
        return Ticket::whereIn('uuid', $ticketUuids)
            ->with('user')
            ->withCount(['notes' => fn ($query) => $query->withTrashed()])
            ->orderBy('created_at')
            ->get()
            ->map(fn (Ticket $ticket) => [
                'uuid' => $ticket->uuid,
                'serial_number' => $ticket->serial_number,
                'status' => $ticket->status->displayName(),
                'closed_at' => $ticket->closed_at?->toDateTimeString(),
                'user' => $ticket->user?->full_name,
                'notes' => $ticket->notes_count,
                'files' => File::where('fileable_type', (new TicketNote())->getMorphClass())
                    ->whereIn('fileable_id', $ticket->notes()->withTrashed()->select('id'))
                    ->count(),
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
            ...$this->noteRules(),
            'history' => ['nullable', 'array'],
            'history.*.uuid' => ['required', 'uuid'],
            'history.*.actor_type' => ['required', $actorTypes],
            'history.*.changes' => ['present', 'array'],
            'history.*.created_at' => ['nullable', 'date'],
        ];
    }

    private function ticketRules(): array
    {
        return [
            'uuid' => ['required', 'uuid'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::enum(TicketStatusEnum::class)],
            'closed_at' => ['nullable', 'date'],
            'created_at' => ['nullable', 'date'],
            'updated_at' => ['nullable', 'date'],
            'user' => ['nullable', 'array'],
            'user.personal_id' => ['nullable', 'string'],
            ...$this->noteRules(),
        ];
    }

    /** The chat messages, the same in a task and in a ticket. */
    private function noteRules(): array
    {
        return [
            'notes' => ['nullable', 'array'],
            'notes.*.uuid' => ['required', 'uuid'],
            'notes.*.note' => ['nullable', 'string'],
            'notes.*.actor_type' => ['required', Rule::enum(TaskActorTypeEnum::class)],
            'notes.*.user' => ['nullable', 'array'],
            'notes.*.user.personal_id' => ['nullable', 'string'],
            'notes.*.reply_to' => ['nullable', 'uuid'],
            'notes.*.edited_at' => ['nullable', 'date'],
            'notes.*.deleted_at' => ['nullable', 'date'],
            'notes.*.deleted_by' => ['nullable', 'array'],
            'notes.*.deleted_by.personal_id' => ['nullable', 'string'],
            'notes.*.reactions' => ['nullable', 'array'],
            'notes.*.reactions.*.emoji' => ['required', 'string', 'max:255'],
            'notes.*.reactions.*.user' => ['nullable', 'array'],
            'notes.*.reactions.*.user.personal_id' => ['nullable', 'string'],
            'notes.*.mentions' => ['nullable', 'array'],
            'notes.*.mentions.*.personal_id' => ['nullable', 'string'],
            'notes.*.mentions_all' => ['nullable', 'boolean'],
            'notes.*.files' => ['nullable', 'array'],
            'notes.*.files.*.uuid' => ['required', 'uuid'],
            'notes.*.files.*.name' => ['required', 'string', 'max:255'],
            'notes.*.files.*.mime_type' => ['nullable', 'string', 'max:255'],
            'notes.*.files.*.duration' => ['nullable', 'integer', 'min:0'],
            'notes.*.created_at' => ['nullable', 'date'],
        ];
    }
}
