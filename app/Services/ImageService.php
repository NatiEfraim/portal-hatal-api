<?php

namespace App\Services;

use App\Enums\HttpStatusEnum;
use App\Models\Image;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class ImageService
{
    public function __construct(private StorageService $StorageService) {}

    public function uploadImage(UploadedFile $image)
    {
        try {
            $uploaded = $this->StorageService->uploadImage($image);

            return Image::create([
                'image_name' => $uploaded['name'],
                'image_path' => $uploaded['path'],
                'image_type' => $uploaded['type'],
            ]);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    /**
     * Replaces the file behind an existing Image row (the row keeps its id, so everything
     * that points to it stays valid). Falls back to a plain upload when there is no row yet.
     */
    public function updateImage($associatedImageId, ?UploadedFile $newImage = null)
    {
        try {
            if (is_null($associatedImageId) && is_null($newImage)) {
                return null;
            }
            if (is_null($associatedImageId)) {
                return $this->uploadImage($newImage);
            }

            $oldImage = Image::find($associatedImageId);
            if (!$oldImage) {
                Log::warning('Image record not found — uploading new image instead.', ['id' => $associatedImageId]);
                return $this->uploadImage($newImage);
            }
            if (is_null($newImage)) {
                return $oldImage;
            }

            $uploaded = $this->StorageService->uploadImage($newImage);

            if (!empty($oldImage->image_path)) {
                $this->deleteImage($oldImage->image_name);
            }

            $oldImage->image_name = $uploaded['name'];
            $oldImage->image_path = $uploaded['path'];
            $oldImage->image_type = $uploaded['type'];
            $oldImage->save();

            return $oldImage;
        } catch (\Exception $e) {
            Log::error('updateImage error: ' . $e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function deleteImage($image_name)
    {
        try {
            $this->StorageService->deleteImage($image_name);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
}
