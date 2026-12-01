<?php

namespace App\Models;

use App\Enums\FileTypeEnum;
use App\Enums\TaskActorTypeEnum;
use App\Models\Traits\HasUuid;
use App\Models\Traits\IsChatNote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** A message in a ticket's chat; the app exports the actor as "user" or "system" only, the same as a task message. */
class TicketNote extends Model
{
    use HasUuid, IsChatNote;

    protected $fillable = ['uuid', 'ticket_id', 'user_id', 'note', 'actor_type'];

    protected $casts = ['actor_type' => TaskActorTypeEnum::class];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** The ticket this message belongs to, under the name it shares with a task message. */
    public function chat(): BelongsTo
    {
        return $this->ticket();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function files(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('type', FileTypeEnum::TICKET_NOTE_FILE->value);
    }
}
