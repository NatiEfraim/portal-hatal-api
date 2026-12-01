<?php

namespace App\Http\Resources;

use App\Services\StorageService;
use Illuminate\Http\Resources\Json\JsonResource;

class ArchiveItemResource extends JsonResource
{
    /** Imported chat files (name => ArchiveFile), filled by ArchiveService before serializing */
    public static array $files = [];

    public function toArray($request)
    {
        $payload = $this->payload ?? [];

        // chat attachments: add the link to the imported file (or mark that it was not imported yet)
        if (!empty($payload['chat']) && is_array($payload['chat'])) {
            foreach ($payload['chat'] as $m => $message) {
                foreach (($message['attachments'] ?? []) as $a => $attachment) {
                    // task attachments imported into the tasks folder (see TaskArchiveService)
                    if (is_array($attachment) && !empty($attachment['stored']) && !empty($attachment['path'])) {
                        $payload['chat'][$m]['attachments'][$a] = [
                            'name' => $attachment['name'] ?? '',
                            'url' => app(StorageService::class)->url($attachment['path']),
                            'is_image' => str_starts_with((string) ($attachment['mime_type'] ?? ''), 'image/'),
                            'is_voice' => ($attachment['duration'] ?? null) !== null,
                            'mime_type' => $attachment['mime_type'] ?? null,
                            'duration' => $attachment['duration'] ?? null,
                            'size' => null,
                            'imported' => true,
                        ];
                        continue;
                    }
                    $name = is_array($attachment) ? ($attachment['name'] ?? '') : (string) $attachment;
                    $file = static::$files[basename($name)] ?? null;
                    $payload['chat'][$m]['attachments'][$a] = [
                        'name' => $name,
                        'url' => $file?->url(),
                        'is_image' => $file ? $file->isImage() : (bool) preg_match('/\.(jpe?g|png|gif|webp|heic|bmp)$/i', $name),
                        'is_voice' => is_array($attachment) && ($attachment['duration'] ?? null) !== null,
                        'mime_type' => is_array($attachment) ? ($attachment['mime_type'] ?? null) : null,
                        'duration' => is_array($attachment) ? ($attachment['duration'] ?? null) : null,
                        'size' => $file?->size,
                        'imported' => (bool) $file,
                    ];
                }
            }
        }

        if (!empty($payload['archived_image_path'])) {
            $payload['image'] = app(StorageService::class)->url($payload['archived_image_path']);
        }
        unset($payload['archived_image_path']);

        return [
            'uuid' => $this->uuid,
            'source' => $this->source,
            'type' => $this->type,
            'reason' => $this->reason,
            'original_uuid' => $this->original_uuid,
            'title' => $this->title,
            'description' => $this->description,
            'payload' => $payload,
            'performed_by' => [
                'full_name' => $this->performed_by_name,
                'personal_number' => $this->performed_by_personal_number,
            ],
            'archived_at' => $this->archived_at?->toIso8601String(),
            'imported_at' => $this->imported_at?->toIso8601String(),
        ];
    }
}
