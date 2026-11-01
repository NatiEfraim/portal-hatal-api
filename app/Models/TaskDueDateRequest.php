<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to change a task's due date; the status stays a plain string so a status the portal does not know yet is not lost. */
class TaskDueDateRequest extends Model
{
    use HasUuid;

    protected $fillable = [
        'uuid',
        'task_id',
        'requested_by',
        'reviewed_by',
        'status',
        'original_due_at',
        'requested_due_at',
        'note',
        'review_note',
    ];

    protected $casts = [
        'original_due_at' => 'datetime',
        'requested_due_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
