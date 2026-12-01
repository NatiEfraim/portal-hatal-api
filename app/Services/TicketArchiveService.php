<?php

namespace App\Services;

use App\Enums\ChatEmojiEnum;
use App\Enums\TaskActorTypeEnum;
use App\Models\ArchiveItem;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Traits\BuildsChatArchive;
use Illuminate\Support\Str;

/** Keeps the archive entry of a closed ticket, in the payload format the web archive page shows. */
class TicketArchiveService
{
    use BuildsChatArchive;

    public const TYPE = 'ticket';

    private const DESCRIPTION_LENGTH = 500;

    /** Creates or refreshes the archive entry of a ticket; an entry that did not change keeps its import date. */
    public function sync(Ticket $ticket): ArchiveItem
    {
        $ticket->load(['user', ...$this->chatRelations()]);

        $item = ArchiveItem::firstOrNew(['type' => self::TYPE, 'original_uuid' => $ticket->uuid]);
        $item->fill([
            'source' => ArchiveItem::SOURCE_APP,
            'reason' => ArchiveItem::REASON_CLOSED,
            'title' => $this->title($ticket),
            'description' => $this->description($ticket),
            'payload' => [
                'serial_number' => $ticket->serial_number,
                'status' => $ticket->status->value,
                'user' => $ticket->user?->full_name,
                'opened_at' => $ticket->created_at?->toIso8601String(),
                'closed_at' => $ticket->closed_at?->toIso8601String(),
                'chat' => $this->chatEntries($ticket->notes),
            ],
            // the export does not say who closed the ticket
            'performed_by_name' => null,
            'performed_by_personal_number' => null,
            'archived_at' => $ticket->closed_at ?? $ticket->updated_at,
        ]);

        if (!$item->exists || $item->isDirty()) {
            $item->imported_at = now();
            $item->save();
        }

        return $item;
    }

    private function title(Ticket $ticket): string
    {
        $title = trim("פנייה {$ticket->serial_number}");

        return $ticket->user?->full_name ? "{$title} - {$ticket->user->full_name}" : $title;
    }

    /** The first message a user wrote, so the archive list and its search show what the ticket is about. */
    private function description(Ticket $ticket): ?string
    {
        $first = $ticket->notes->first(fn (TicketNote $note) => $note->actor_type === TaskActorTypeEnum::USER
            && !$note->trashed()
            && filled($note->note));

        return $first ? Str::limit(ChatEmojiEnum::fromHatchText($first->note), self::DESCRIPTION_LENGTH) : null;
    }
}
