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

    public function updateImage($associatedImageId, UploadedFile $newImage = null)
    {
        try {
            Log::info('updateImage started...', [
                'associatedImageId' => $associatedImageId,
                'hasNewImage' => $newImage !== null
            ]);

            if (is_null($associatedImageId) && is_null($newImage)) {
                Log::info('No old image and no new image. Nothing to update.');
                return null;
            }

            if (is_null($associatedImageId)) {
                Log::info('Old image does not exist — uploading new image instead.');
                return $this->uploadImage($newImage);
            }

            $oldImage = Image::find($associatedImageId);
            Log::info('Existing image loaded', ['oldImage' => $oldImage]);

            if (!$oldImage) {
                Log::warning('Image record not found — uploading new image instead.');
                return $this->uploadImage($newImage);
            }

            if (is_null($newImage)) {
                Log::info('No new image sent — keeping old image as is.');
                return $oldImage;
            }

            $uploaded = $this->StorageService->uploadImage($newImage);

            Log::info('New image uploaded', [
                'path' => $uploaded['path'],
                'filename' => $uploaded['name']
            ]);

            if (!empty($oldImage->image_path)) {
                $this->deleteImage($oldImage->image_name);
                Log::info('Old image deleted', ['old' => $oldImage->image_name]);
            }

            $oldImage->image_name = $uploaded['name'];
            $oldImage->image_path = $uploaded['path'];
            $oldImage->image_type = $uploaded['type'];
            $oldImage->save();

            Log::info('Image updated successfully', ['updated' => $oldImage]);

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
