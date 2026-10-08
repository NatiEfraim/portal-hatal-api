<?php

namespace Database\Seeders\Concerns;

use App\Models\Image;
use App\Services\StorageService;

trait SeedsImages
{
    /**
     * Upload one of the sample images in storage/app/public/images to the
     * configured storage (minio / s3) and create its Image row with the saved path.
     * An upload failure stops the seeding, so a row never points to a missing file.
     *
     * Every row gets its own object ("seed_<key>_<file>") so deleting one image
     * never removes a file another row uses, and re-seeding overwrites instead
     * of leaving orphans in the bucket.
     */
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
