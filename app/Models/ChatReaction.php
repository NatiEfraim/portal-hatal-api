<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** An emoji reaction to a task or ticket message; emoji holds the exported token, e.g. "[לב]". */
class ChatReaction extends Model
{
    use HasUuid;

    protected $fillable = ['uuid', 'reactable_type', 'reactable_id', 'user_id', 'emoji'];

    public function reactable(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
