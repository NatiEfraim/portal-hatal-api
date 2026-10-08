<?php

namespace App\Models;

use App\Services\StorageService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Image extends Model
{
    use HasFactory;

    public function website()
    {
        return $this->belongsTo(Website::class);
    }
    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($image) {
            app(StorageService::class)->deleteImage($image->image_name);
        });
    }
    /**
     * Link of the stored image, built from the saved image_path ($image->url).
     */
    public function getUrlAttribute(): ?string
    {
        return app(StorageService::class)->url($this->image_path);
    }

    protected $fillable = [
        'image_name',
        'image_type',
        'image_path',
    ];
    protected $hidden = [
        'created_at',
        'updated_at',
        'is_deleted',
        'id'
    ];
}
