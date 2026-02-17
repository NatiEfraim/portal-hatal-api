<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class HeroResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'uuid' => $this->uuid,
            'full_name' => $this->full_name,
            'image' => $this->image
                ? Storage::disk(config('filesystems.storage_service'))
                    ->url($this->image->image_path)
                : null,
        ];
    }
}
