<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;

class ArchiveItem extends Model
{
    use HasFactory;

    public const SOURCE_WEB = 'web';
    public const SOURCE_APP = 'app';

    public const REASON_DELETED = 'deleted';
    public const REASON_CLOSED = 'closed';

    /** Types recorded automatically by the web portal itself. */
    public const WEB_TYPES = ['website', 'header_icon', 'admin'];

    public const TYPES = [
        'task', 'ticket', 'post', 'announcement', 'info', 'category', 'user',
        'website', 'header_icon', 'admin',
    ];

    /** Types that can arrive in the monthly import from the app. */
    public const APP_TYPES = ['task', 'ticket', 'post', 'announcement', 'info', 'category', 'user'];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Uuid::uuid4();
            }
            if (empty($model->archived_at)) {
                $model->archived_at = now();
            }
        });
    }

    protected $fillable = [
        'source',
        'type',
        'reason',
        'original_uuid',
        'title',
        'description',
        'payload',
        'performed_by_name',
        'performed_by_personal_number',
        'archived_at',
        'imported_at',
    ];

    protected $hidden = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'payload' => 'array',
        'archived_at' => 'datetime',
        'imported_at' => 'datetime',
    ];
}
