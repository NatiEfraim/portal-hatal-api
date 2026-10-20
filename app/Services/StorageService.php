<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Single place that talks to the image storage.
 * The disk is chosen by STORAGE_SERVICE: "minio" on local, "s3" on production.
 */
class StorageService
{
    public function diskName(): string
    {
        return config('filesystems.storage_service', 'minio');
    }

    public function disk(): FilesystemAdapter
    {
        return Storage::disk($this->diskName());
    }

    /**
     * Object key of an image inside the bucket, e.g. "public/abc.png".
     */
    public function path(string $imageName): string
    {
        return trim(config('filesystems.storage_dir', 'public'), '/') . '/' . $imageName;
    }

    /**
     * Upload a request image under a random name.
     *
     * @return array{name: string, path: string, type: string|null}
     * @throws RuntimeException when the upload fails
     */
    public function uploadImage(UploadedFile $image): array
    {
        $name = uniqid() . '_' . Str::random(10) . '.' . $image->getClientOriginalExtension();

        return [
            'name' => $name,
            'path' => $this->putFile($image->getPathname(), $name),
            'type' => $image->getMimeType(),
        ];
    }

    /**
     * Upload a local file under the given name. Returns the object key.
     *
     * @throws RuntimeException when the upload fails
     */
    public function putFile(string $localPath, string $imageName): string
    {
        $path = $this->path($imageName);
        $stream = fopen($localPath, 'r');

        try {
            if (!$this->disk()->put($path, $stream)) {
                throw new RuntimeException("Failed to upload image to {$this->diskName()}: {$path}");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $path;
    }

    /**
     * Copies by reading and uploading again: the disk's copy() asks S3 for the ACL first, which DEV S3 refuses.
     *
     * @throws RuntimeException when the upload fails
     */
    public function copyFile(string $from, string $to): void
    {
        $source = $this->disk()->readStream($from);
        $buffer = fopen('php://temp', 'w+b');

        try {
            stream_copy_to_stream($source, $buffer);
            rewind($buffer);
            if (!$this->disk()->put($to, $buffer)) {
                throw new RuntimeException("Failed to copy {$from} to {$to} on {$this->diskName()}");
            }
        } finally {
            foreach ([$source, $buffer] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
    }

    /** Moves a file inside the bucket (see copyFile). */
    public function moveFile(string $from, string $to): void
    {
        $this->copyFile($from, $to);
        $this->disk()->delete($from);
    }

    public function deleteImage(?string $imageName): void
    {
        if ($imageName) {
            $this->disk()->delete($this->path($imageName));
        }
    }

    /**
     * Public URL of a stored image. The local minio bucket is private, so it
     * gets a signed URL that expires; s3 returns its plain URL.
     */
    public function url(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        if ($this->diskName() === 'minio') {
            return $this->disk()->temporaryUrl($path, now()->addMinutes(config('filesystems.temp_url_lifetime', 30)));
        }

        return $this->disk()->url($path);
    }
}
