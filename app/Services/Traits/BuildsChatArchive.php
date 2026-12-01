<?php

namespace App\Services\Traits;

use App\Enums\ChatEmojiEnum;
use App\Enums\TaskActorTypeEnum;
use App\Models\ChatMention;
use App\Models\ChatReaction;
use App\Models\File;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Builds the "chat" list of an archive entry from the messages of a task or a ticket. */
trait BuildsChatArchive
{
    private const SYSTEM = 'המערכת';
    private const UNKNOWN_USER = 'משתמש לא מוכר';
    private const REPLY_PREVIEW_LENGTH = 120;

    /** The messages, oldest first and with the deleted ones, and everything a chat entry shows. */
    private function chatRelations(): array
    {
        return [
            'notes' => fn ($query) => $query->withTrashed()->orderBy('created_at')->orderBy('id'),
            'notes.user',
            'notes.deleter',
            'notes.files',
            'notes.replyTo.user',
            'notes.reactions.user',
            'notes.mentions.user',
        ];
    }

    private function chatEntries(Collection $notes): array
    {
        return $notes->map(fn (Model $note) => [
            'uuid' => $note->uuid,
            'who' => $this->who($note->user, $note->actor_type),
            'system' => $note->actor_type === TaskActorTypeEnum::SYSTEM,
            'at' => $note->created_at?->toIso8601String(),
            'text' => ChatEmojiEnum::fromHatchText($note->note),
            'reply_to' => $note->replyTo ? [
                'uuid' => $note->replyTo->uuid,
                'who' => $this->who($note->replyTo->user, $note->replyTo->actor_type),
                'text' => Str::limit((string) ChatEmojiEnum::fromHatchText($note->replyTo->note), self::REPLY_PREVIEW_LENGTH),
            ] : null,
            'edited_at' => $note->edited_at?->toIso8601String(),
            'deleted_at' => $note->deleted_at?->toIso8601String(),
            'deleted_by' => $note->trashed() ? $note->deleter?->full_name : null,
            'reactions' => $note->reactions
                ->sortBy('id')
                ->map(fn (ChatReaction $reaction) => [
                    'emoji' => ChatEmojiEnum::fromHatchText($reaction->emoji),
                    'who' => $reaction->user?->full_name ?? self::UNKNOWN_USER,
                ])
                ->values()
                ->all(),
            'mentions' => $note->mentions
                ->map(fn (ChatMention $mention) => $mention->user?->full_name)
                ->filter()
                ->values()
                ->all(),
            'mentions_all' => (bool) $note->mentions_all,
            'attachments' => $note->files->map(fn (File $file) => [
                'uuid' => $file->uuid,
                'name' => $file->name,
                'mime_type' => $file->mime_type,
                'duration' => $file->duration,
                'path' => $file->path,
                'stored' => Storage::disk($file->disk)->exists($file->path),
            ])->all(),
        ])->values()->all();
    }

    private function who(?User $user, ?TaskActorTypeEnum $actor): string
    {
        if ($actor === TaskActorTypeEnum::SYSTEM) {
            return self::SYSTEM;
        }

        return $user?->full_name ?? self::UNKNOWN_USER;
    }
}
