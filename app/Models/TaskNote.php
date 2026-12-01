<?php

namespace App\Models;

use App\Enums\FileTypeEnum;
use App\Enums\TaskActorTypeEnum;
use App\Models\Traits\HasUuid;
use App\Models\Traits\IsChatNote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class TaskNote extends Model
{
    use HasUuid, IsChatNote;

    protected $fillable = ['uuid', 'task_id', 'user_id', 'note', 'actor_type'];

    protected $casts = ['actor_type' => TaskActorTypeEnum::class];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** The task this message belongs to, under the name it shares with a ticket message. */
    public function chat(): BelongsTo
    {
        return $this->task();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function files(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('type', FileTypeEnum::TASK_NOTE_FILE->value);
    }

    public function reads(): HasMany
    {
        return $this->hasMany(TaskNoteRead::class);
    }
}
