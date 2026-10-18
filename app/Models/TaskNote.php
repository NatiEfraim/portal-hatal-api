<?php

namespace App\Models;

use App\Enums\FileTypeEnum;
use App\Enums\TaskActorTypeEnum;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TaskNote extends Model
{
    use HasUuid, SoftDeletes;

    protected $fillable = ['uuid', 'task_id', 'user_id', 'note', 'actor_type'];

    protected $casts = ['actor_type' => TaskActorTypeEnum::class];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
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
