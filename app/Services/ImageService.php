<?php

namespace App\Services;

use App\Enums\HttpStatusEnum;
use App\Models\Image;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;


class ImageService
{
    private const STORAGE_DIR = "public";
    public function uploadImage(UploadedFile $image)
    {
        try {
            $extension = $image->getClientOriginalExtension();
            $randomFileName = uniqid() . '_' . Str::random(10) . '.' . $extension;
            $diskName = config('filesystems.storage_service', 'minio');
            $imagePath = self::STORAGE_DIR . '/' . $randomFileName;
            Storage::disk(name: $diskName)->put($imagePath, contents: file_get_contents($image->getPathname()));

            return Image::create([
                'image_name' => $randomFileName,
                'image_path' => $imagePath,
                'image_type' => $image->getMimeType(),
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

            $extension = $newImage->getClientOriginalExtension();
            $randomFileName = uniqid() . '_' . Str::random(10) . '.' . $extension;
            $diskName = config('filesystems.storage_service', 'minio');
            $newImagePath = self::STORAGE_DIR . '/' . $randomFileName;

            Storage::disk($diskName)->put($newImagePath, file_get_contents($newImage->getPathname()));

            Log::info('New image uploaded', [
                'path' => $newImagePath,
                'filename' => $randomFileName
            ]);

            if (!empty($oldImage->image_path)) {
                $this->deleteImage($oldImage->image_name); 
                Log::info('Old image deleted', ['old' => $oldImage->image_name]);
            }

            $oldImage->image_name = $randomFileName;
            $oldImage->image_path = $newImagePath;
            $oldImage->image_type = $newImage->getMimeType();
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
            if (Storage::disk(config('filesystems.storage_service'))->exists(self::STORAGE_DIR . '/' . $image_name)) {
                Storage::disk(config('filesystems.storage_service'))->delete(self::STORAGE_DIR . '/' . $image_name);
            } else {
                Log::info("image was not found ${$image_name}");
            }
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
}
