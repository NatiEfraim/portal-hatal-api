<?php

namespace App\Models;

use App\Enums\TaskStatusEnum;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Task extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'uuid',
        'title',
        'description',
        'due_at',
        'status',
        'created_by',
        'closed_at',
    ];

    protected $casts = [
        'due_at' => 'datetime',
        'closed_at' => 'datetime',
        'status' => TaskStatusEnum::class,
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_assignees')
            ->using(TaskAssignee::class)
            ->withPivot(['assigned_at', 'finished_at'])
            ->withTimestamps();
    }

    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_managers')
            ->using(TaskManager::class)
            ->withTimestamps();
    }

    public function dueDateRequests(): HasMany
    {
        return $this->hasMany(TaskDueDateRequest::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(TaskNote::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(TaskHistory::class);
    }
}
