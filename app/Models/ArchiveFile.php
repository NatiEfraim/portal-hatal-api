<?php

namespace App\Models;

use App\Services\StorageService;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;

class ArchiveFile extends Model
{
    protected $fillable = ['original_name', 'path', 'mime', 'size'];

    protected $hidden = ['id'];

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Uuid::uuid4();
            }
        });
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    public function url(): ?string
    {
        return app(StorageService::class)->url($this->path);
    }
}
