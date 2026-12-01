<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A user mentioned (@name) in a task or ticket message. */
class ChatMention extends Model
{
    protected $fillable = ['mentionable_type', 'mentionable_id', 'user_id'];

    public function mentionable(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
