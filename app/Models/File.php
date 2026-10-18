<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;

class File extends Model
{
    use HasUuid;

    protected $fillable = [
        'disk',
        'path',
        'name',
        'mime_type',
        'type',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::deleting(function (File $file) {
            if (Storage::disk($file->disk)->exists($file->path)) {
                Storage::disk($file->disk)->delete($file->path);
            }
        });
    }

    public function fileable(): MorphTo
    {
        return $this->morphTo();
    }
}
