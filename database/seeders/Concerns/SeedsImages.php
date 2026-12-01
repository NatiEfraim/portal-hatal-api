<?php

namespace Database\Seeders\Concerns;

use App\Models\Image;
use App\Services\StorageService;

trait SeedsImages
{
    /** Uploads a sample image from storage/app/public/images as "seed_<key>_<file>" and creates its Image row. */
    protected function seedImage(string $fileName, string $key): Image
    {
        $localPath = storage_path('app/public/images/' . $fileName);
        $imageName = "seed_{$key}_{$fileName}";

        $path = app(StorageService::class)->putFile($localPath, $imageName);

        return Image::create([
            'image_name' => $imageName,
            'image_type' => mime_content_type($localPath),
            'image_path' => $path,
        ]);
    }
}
