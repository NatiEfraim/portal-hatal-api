<?php

namespace App\Services;

use App\Enums\TaskActorTypeEnum;
use App\Enums\TaskDueDateRequestStatusEnum;
use App\Enums\TaskHistoryKeyEnum;
use App\Enums\TaskStatusEnum;
use App\Models\ArchiveItem;
use App\Models\File;
use App\Models\Task;
use App\Models\TaskDueDateRequest;
use App\Models\TaskHistory;
use App\Models\TaskNote;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

/** Keeps the archive entry of a closed task, in the payload format the web archive page shows. */
class TaskArchiveService
{
    private const SYSTEM = 'המערכת';
    private const UNKNOWN_USER = 'משתמש לא מוכר';

    /** Creates or refreshes the archive entry of a task; an entry that did not change keeps its import date. */
    public function sync(Task $task): ArchiveItem
    {
        $task->load([
            'creator',
            'assignees',
            'managers',
            'dueDateRequests' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
            'dueDateRequests.requester',
            'dueDateRequests.reviewer',
            'notes' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
            'notes.user',
            'notes.files',
            'histories' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
            'histories.user',
        ]);

        $names = $this->assigneeNames($task);

        $item = ArchiveItem::firstOrNew(['type' => 'task', 'original_uuid' => $task->uuid]);
        $item->fill([
            'source' => ArchiveItem::SOURCE_APP,
            'reason' => ArchiveItem::REASON_CLOSED,
            'title' => $task->title,
            'description' => $task->description,
            'payload' => [
                'status' => $task->status->value,
                'creator' => $task->creator?->full_name,
                'opened_at' => $task->created_at?->toIso8601String(),
                'due_at' => $task->due_at?->toIso8601String(),
                'closed_at' => $task->closed_at?->toIso8601String(),
                'assignees' => $task->assignees->pluck('full_name')->filter()->values()->all(),
                'managers' => $task->managers->pluck('full_name')->filter()->values()->all(),
                'due_date_requests' => $task->dueDateRequests->map(fn (TaskDueDateRequest $request) => $this->dueDateRequestEntry($request))->all(),
                'chat' => $task->notes->map(fn (TaskNote $note) => [
                    'who' => $this->who($note->user, $note->actor_type),
                    'at' => $note->created_at?->toIso8601String(),
                    'text' => $note->note,
                    'attachments' => $note->files->map(fn (File $file) => [
                        'uuid' => $file->uuid,
                        'name' => $file->name,
                        'mime_type' => $file->mime_type,
                        'path' => $file->path,
                        'stored' => Storage::disk($file->disk)->exists($file->path),
                    ])->all(),
                ])->all(),
                'history' => $task->histories->map(fn (TaskHistory $history) => $this->historyEntry($history, $names))->all(),
            ],
            'performed_by_name' => $this->closedBy($task),
            'performed_by_personal_number' => null,
            'archived_at' => $task->closed_at ?? $task->updated_at,
        ]);

        if (!$item->exists || $item->isDirty()) {
            $item->imported_at = now();
            $item->save();
        }

        return $item;
    }

    private function dueDateRequestEntry(TaskDueDateRequest $request): array
    {
        return [
            'requested_by' => $request->requester?->full_name ?? self::UNKNOWN_USER,
            'reviewed_by' => $request->reviewer?->full_name,
            'status' => TaskDueDateRequestStatusEnum::tryFrom($request->status)?->displayName() ?? $request->status,
            'original_due_at' => $request->original_due_at?->toIso8601String(),
            'requested_due_at' => $request->requested_due_at?->toIso8601String(),
            'note' => $request->note,
            'review_note' => $request->review_note,
            'at' => $request->created_at?->toIso8601String(),
        ];
    }

    private function historyEntry(TaskHistory $history, array $names): array
    {
        $changes = collect($history->changes);
        $created = $changes->contains(fn ($change) => ($change['key'] ?? null) === TaskHistoryKeyEnum::STATUS->value
            && ($change['old_value'] ?? null) === null);

        return [
            'what' => $created
                ? 'המשימה נוצרה'
                : $changes->map(fn ($change) => TaskHistoryKeyEnum::tryFrom($change['key'] ?? '')?->label() ?? ($change['key'] ?? ''))->implode(', '),
            'detail' => $created ? null : $changes->map(fn ($change) => $this->describe($change, $names))->implode(' · '),
            'who' => $this->who($history->user, $history->actor_type),
            'at' => $history->created_at?->toIso8601String(),
        ];
    }

    private function describe(array $change, array $names): string
    {
        $key = TaskHistoryKeyEnum::tryFrom($change['key'] ?? '');
        $label = $key?->label() ?? ($change['key'] ?? '');
        $new = $this->format($key, $change['new_value'] ?? null, $names);

        if ($key === TaskHistoryKeyEnum::NOTE) {
            return "{$label}: {$new}";
        }

        return "{$label}: " . $this->format($key, $change['old_value'] ?? null, $names) . " ← {$new}";
    }

    private function format(?TaskHistoryKeyEnum $key, mixed $value, array $names): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }

        return match ($key) {
            TaskHistoryKeyEnum::STATUS => TaskStatusEnum::tryFrom((string) $value)?->displayName() ?? (string) $value,
            TaskHistoryKeyEnum::DUE_AT, TaskHistoryKeyEnum::REQUESTED_DUE_AT => rescue(
                fn () => Carbon::parse($value)->setTimezone(config('app.timezone'))->format('d/m/Y'),
                (string) $value,
                false
            ),
            TaskHistoryKeyEnum::DUE_DATE_REQUEST_STATUS => TaskDueDateRequestStatusEnum::tryFrom((string) $value)?->displayName() ?? (string) $value,
            TaskHistoryKeyEnum::ASSIGNEES => collect((array) $value)->map(fn ($uuid) => $names[$uuid] ?? self::UNKNOWN_USER)->implode(', '),
            default => is_array($value) ? implode(', ', $value) : (string) $value,
        };
    }

    /** Names by uuid of the assignees mentioned in the history, which stores them as user uuids. */
    private function assigneeNames(Task $task): array
    {
        $uuids = $task->histories
            ->flatMap(fn (TaskHistory $history) => collect($history->changes)
                ->where('key', TaskHistoryKeyEnum::ASSIGNEES->value)
                ->flatMap(fn ($change) => [...(array) ($change['old_value'] ?? []), ...(array) ($change['new_value'] ?? [])]))
            ->unique()
            ->values();

        return $uuids->isEmpty() ? [] : User::whereIn('uuid', $uuids)->pluck('full_name', 'uuid')->all();
    }

    /** The name of the user who moved the task to its final status. */
    private function closedBy(Task $task): ?string
    {
        $closing = $task->histories->reverse()->first(fn (TaskHistory $history) => collect($history->changes)->contains(
            fn ($change) => ($change['key'] ?? null) === TaskHistoryKeyEnum::STATUS->value
                && TaskStatusEnum::tryFrom((string) ($change['new_value'] ?? ''))?->isFinal()
        ));

        if ($closing?->actor_type === TaskActorTypeEnum::SYSTEM) {
            return null;
        }

        return $closing?->user?->full_name ?? $task->creator?->full_name;
    }

    private function who(?User $user, ?TaskActorTypeEnum $actor): string
    {
        if ($actor === TaskActorTypeEnum::SYSTEM) {
            return self::SYSTEM;
        }

        return $user?->full_name ?? self::UNKNOWN_USER;
    }
}
