<?php

namespace App\Services;

use App\Enums\HttpStatusEnum;
use App\Http\Resources\ArchiveItemResource;
use App\Jobs\ImportTasksFromBucketJob;
use App\Jobs\ImportTasksFromFtpJob;
use App\Models\ArchiveItem;
use App\Models\Image;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ArchiveService
{
    public function __construct(private StorageService $StorageService, private TaskImportService $TaskImportService, private FtpImportService $FtpImportService) {}

    private function isAdmin(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        return (bool) $user?->hasRole(\App\Enums\Role::ADMIN->value);
    }

    /* ------------------------------------------------------------------ */
    /* Reading                                                             */
    /* ------------------------------------------------------------------ */

    public function getItems(array $filters)
    {
        try {
            $query = ArchiveItem::query();

            // archive viewers (not admins) see the tasks archive only
            $tasksOnly = !$this->isAdmin();
            if ($tasksOnly) {
                $query->where('type', 'task');
            }

            if (!empty($filters['type'])) {
                $query->whereIn('type', (array) $filters['type']);
            }
            if (!empty($filters['reason'])) {
                $query->where('reason', $filters['reason']);
            }
            if (!empty($filters['source'])) {
                $query->where('source', $filters['source']);
            }
            if (!empty($filters['q'])) {
                $q = '%' . trim($filters['q']) . '%';
                $query->where(function ($sub) use ($q) {
                    $sub->where('title', 'like', $q)
                        ->orWhere('description', 'like', $q)
                        ->orWhere('performed_by_name', 'like', $q);
                });
            }
            if (!empty($filters['from'])) {
                $query->whereDate('archived_at', '>=', $filters['from']);
            }
            if (!empty($filters['to'])) {
                $query->whereDate('archived_at', '<=', $filters['to']);
            }

            $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
            $page = $query->orderByDesc('archived_at')->paginate($perPage);

            $counts = ArchiveItem::query()
                ->when($tasksOnly, fn ($q) => $q->where('type', 'task'))
                ->select('type', DB::raw('count(*) as total'))
                ->groupBy('type')
                ->pluck('total', 'type');

            ArchiveItemResource::$files = ArchiveFileService::filesFor($page->items());

            return [
                'data' => ArchiveItemResource::collection($page->items()),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
                'counts' => $counts,
            ];
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function getItem(string $uuid)
    {
        try {
            $item = ArchiveItem::where('uuid', $uuid)
                ->when(!$this->isAdmin(), fn ($q) => $q->where('type', 'task'))
                ->first();
            if (!$item) {
                return HttpStatusEnum::NOT_FOUND;
            }
            ArchiveItemResource::$files = ArchiveFileService::filesFor([$item]);
            return new ArchiveItemResource($item);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Writing                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Called by the portal's own services right before they delete something.
     * Never throws: a failure to archive must not block the original action.
     */
    public function record(string $type, string $title, array $payload = [], ?string $originalUuid = null, ?string $description = null, string $reason = ArchiveItem::REASON_DELETED): void
    {
        try {
            $user = Auth::user();
            ArchiveItem::create([
                'source' => ArchiveItem::SOURCE_WEB,
                'type' => $type,
                'reason' => $reason,
                'original_uuid' => $originalUuid,
                'title' => $title,
                'description' => $description,
                'payload' => $payload,
                'performed_by_name' => $user?->full_name,
                'performed_by_personal_number' => $user?->personal_number,
            ]);
        } catch (\Exception $e) {
            Log::error('archive record failed: ' . $e->getMessage());
        }
    }

    /**
     * Monthly import of what was closed or deleted in the mobile app:
     * - no file: imports the tasks JSON waiting in the bucket (import-jsons) and their attachments (import-files);
     *   once loaded they are kept in loaded-jsons and loaded-files
     * - the app's tasks export ({"tasks": [...]}): put in the bucket's import-jsons folder, then imported the same way
     * - a JSON list of archive items (or {"items": [...]}): items already in the archive
     *   (same type + original_uuid + reason) are skipped, so importing the same file twice is safe
     */
    public function import($file = null)
    {
        if (!$file) {
            return $this->TaskImportService->importFromBucket();
        }

        try {
            $decoded = json_decode(file_get_contents($file->getPathname()), true);
            if (!is_array($decoded)) {
                return HttpStatusEnum::INVALID;
            }
            if (is_array($decoded['tasks'] ?? null)) {
                return $this->TaskImportService->importUpload($file);
            }
            $rows = array_is_list($decoded) ? $decoded : ($decoded['items'] ?? null);
            if (!is_array($rows) || !count($rows)) {
                return HttpStatusEnum::INVALID;
            }

            $rules = [
                'type' => ['required', 'string', Rule::in(ArchiveItem::APP_TYPES)],
                'reason' => ['required', Rule::in([ArchiveItem::REASON_DELETED, ArchiveItem::REASON_CLOSED])],
                'title' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
                'original_uuid' => ['nullable', 'string', 'max:255'],
                'payload' => ['nullable', 'array'],
                'performed_by.full_name' => ['nullable', 'string', 'max:255'],
                'performed_by.personal_number' => ['nullable', 'string', 'max:50'],
                'archived_at' => ['nullable', 'date'],
            ];

            $imported = 0;
            $skipped = 0;
            $errors = [];
            $now = now();

            DB::beginTransaction();
            foreach ($rows as $index => $row) {
                $validator = Validator::make(is_array($row) ? $row : [], $rules);
                if ($validator->fails()) {
                    $errors[] = ['row' => $index + 1, 'message' => $validator->errors()->first()];
                    continue;
                }
                $data = $validator->validated();

                if (!empty($data['original_uuid']) && ArchiveItem::where('type', $data['type'])
                    ->where('original_uuid', $data['original_uuid'])
                    ->where('reason', $data['reason'])->exists()) {
                    $skipped++;
                    continue;
                }

                ArchiveItem::create([
                    'source' => ArchiveItem::SOURCE_APP,
                    'type' => $data['type'],
                    'reason' => $data['reason'],
                    'original_uuid' => $data['original_uuid'] ?? null,
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'payload' => $data['payload'] ?? null,
                    'performed_by_name' => $data['performed_by']['full_name'] ?? null,
                    'performed_by_personal_number' => $data['performed_by']['personal_number'] ?? null,
                    'archived_at' => $data['archived_at'] ?? $now,
                    'imported_at' => $now,
                ]);
                $imported++;
            }
            DB::commit();

            return ['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    /** Queues the import of the tasks waiting in the bucket; skipped while an import is already queued or running. */
    public function queueTasksImport(): bool
    {
        try {
            ImportTasksFromBucketJob::dispatch();
            return true;
        } catch (\Exception $e) {
            Log::error('queueing the tasks import failed: ' . $e->getMessage());
            return false;
        }
    }

    /** Queues the import of the files waiting on the FTP server. */
    public function queueFtpImport(): bool
    {
        try {
            ImportTasksFromFtpJob::dispatch();
            return true;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return false;
        }
    }

    /** Pulls the files waiting on the FTP server into the bucket and imports them. */
    public function importFromFtp()
    {
        return $this->FtpImportService->importFromFtp();
    }

    /** Keeps a copy of an image that is about to be deleted (shown in the archive). Returns the copy's path, or null. */
    public function keepImageCopy(?Image $image): ?string
    {
        try {
            if (!$image || empty($image->image_name)) {
                return null;
            }
            $disk = $this->StorageService->disk();
            $from = $this->StorageService->path($image->image_name);
            if (!$disk->exists($from)) {
                return null;
            }
            $to = trim(config('archive.images_dir', 'archive'), '/') . '/' . $image->image_name;
            $this->StorageService->copyFile($from, $to);
            return $to;
        } catch (\Exception $e) {
            Log::error('archive image copy failed: ' . $e->getMessage());
            return null;
        }
    }
}
