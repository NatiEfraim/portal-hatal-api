<?php


namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class WebsiteResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'uuid' => $this->uuid,
            'position' => $this->position,
            'name' => $this->name,
            'description' => $this->description,
            'link' => $this->link,
            'image' => $this->image?->url,
        ];
    }
}
