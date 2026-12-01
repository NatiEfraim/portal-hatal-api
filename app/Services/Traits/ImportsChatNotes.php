<?php

namespace App\Services\Traits;

use App\Enums\FileTypeEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Saves the chat messages of an imported task or ticket; both arrive in the same format.
 * The service using it supplies user(), time(), saveAsIs() and importNoteFile().
 */
trait ImportsChatNotes
{
    /**
     * @param  class-string<Model>  $noteClass  TaskNote or TicketNote
     * @param  string  $parentKey  the note's column pointing to its task or ticket
     */
    private function importNotes(Model $parent, array $notes, string $noteClass, string $parentKey, FileTypeEnum $fileType): void
    {
        $saved = [];

        foreach ($notes as $noteData) {
            $note = $noteClass::withTrashed()->firstOrNew(['uuid' => $noteData['uuid']]);
            $createdAt = $this->time($noteData['created_at'] ?? null) ?? $parent->created_at;

            $this->saveAsIs($note, [
                $parentKey => $parent->id,
                'user_id' => $this->user($noteData['user'] ?? null)?->id,
                'note' => $noteData['note'] ?? '',
                'actor_type' => $noteData['actor_type'],
                'edited_at' => $this->time($noteData['edited_at'] ?? null),
                'mentions_all' => (bool) ($noteData['mentions_all'] ?? false),
                'deleted_at' => $this->time($noteData['deleted_at'] ?? null),
                'deleted_by' => $this->user($noteData['deleted_by'] ?? null)?->id,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $saved[$noteData['uuid']] = $note;
        }

        // second pass, once every message has an id: a reply can only point to a saved message
        foreach ($notes as $noteData) {
            $note = $saved[$noteData['uuid']];
            $replyToId = ($saved[$noteData['reply_to'] ?? ''] ?? null)?->id;

            if ($note->reply_to_id !== $replyToId) {
                $this->saveAsIs($note, ['reply_to_id' => $replyToId]);
            }

            $this->syncReactions($note, $noteData['reactions'] ?? []);
            $this->syncMentions($note, $noteData['mentions'] ?? []);

            foreach ($noteData['files'] ?? [] as $fileData) {
                $this->importNoteFile($note, $fileData, $fileType);
            }
        }
    }

    /** The export holds all the reactions of the message, so they replace the ones saved before. */
    private function syncReactions(Model $note, array $reactions): void
    {
        $note->reactions()->delete();

        foreach ($reactions as $reaction) {
            $note->reactions()->create([
                'user_id' => $this->user($reaction['user'] ?? null)?->id,
                'emoji' => $reaction['emoji'],
            ]);
        }
    }

    /** The export holds all the mentions of the message, so they replace the ones saved before. */
    private function syncMentions(Model $note, array $mentions): void
    {
        $note->mentions()->delete();

        $userIds = collect($mentions)
            ->map(fn ($mention) => $this->user($mention)?->id)
            ->filter()
            ->unique();

        foreach ($userIds as $userId) {
            $note->mentions()->create(['user_id' => $userId]);
        }
    }
}
