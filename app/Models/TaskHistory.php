<?php

namespace App\Models;

use App\Enums\TaskActorTypeEnum;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskHistory extends Model
{
    use HasUuid;

    protected $fillable = [
        'uuid',
        'task_id',
        'user_id',
        'actor_type',
        'changes',
    ];

    protected $casts = [
        'actor_type' => TaskActorTypeEnum::class,
        'changes' => 'array',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
