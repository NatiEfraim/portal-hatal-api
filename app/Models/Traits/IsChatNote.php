<?php

namespace App\Models\Traits;

use App\Models\ChatMention;
use App\Models\ChatReaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What a task message and a ticket message share. A message deleted for everyone in the app arrives with
 * deleted_at, so it is kept soft deleted here and the archive shows it as a deleted message.
 * The model itself defines chat() (its task or ticket) and files().
 */
trait IsChatNote
{
    use SoftDeletes;

    public function initializeIsChatNote(): void
    {
        $this->mergeFillable(['reply_to_id', 'edited_at', 'mentions_all', 'deleted_by']);
        $this->mergeCasts([
            'edited_at' => 'datetime',
            'mentions_all' => 'boolean',
        ]);
    }

    /** The quoted message, also when it was deleted. */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(static::class, 'reply_to_id')->withTrashed();
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function reactions(): MorphMany
    {
        return $this->morphMany(ChatReaction::class, 'reactable');
    }

    public function mentions(): MorphMany
    {
        return $this->morphMany(ChatMention::class, 'mentionable');
    }
}
