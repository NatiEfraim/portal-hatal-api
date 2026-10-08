<?php

namespace App\Services;

use App\Enums\HttpStatusEnum;
use App\Models\ArchiveFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/*
 * Monthly import of the files sent in the tasks' chat (images, documents).
 * Accepts single files and ZIP archives. A file whose name is already in the archive is skipped,
 * so importing the same month twice is safe. Names must match the names in the data export.
 */
class ArchiveFileService
{
    public function __construct(private StorageService $StorageService) {}

    public function import(array $uploads)
    {
        try {
            $result = ['imported' => 0, 'skipped' => 0, 'errors' => []];
            foreach ($uploads as $upload) {
                if (!$upload instanceof UploadedFile || !$upload->isValid()) {
                    $result['errors'][] = ['file' => $upload?->getClientOriginalName() ?? '', 'message' => 'הקובץ לא הועלה כראוי'];
                    continue;
                }
                if (strtolower($upload->getClientOriginalExtension()) === 'zip') {
                    $this->importZip($upload, $result);
                } else {
                    $this->storeOne($upload->getClientOriginalName(), file_get_contents($upload->getRealPath()), $upload->getMimeType(), $result);
                }
            }
            return $result;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    private function importZip(UploadedFile $upload, array &$result): void
    {
        $name = $upload->getClientOriginalName();
        if (!class_exists(\ZipArchive::class)) {
            $result['errors'][] = ['file' => $name, 'message' => 'השרת אינו תומך בקבצי ZIP'];
            return;
        }
        $zip = new \ZipArchive();
        if ($zip->open($upload->getRealPath()) !== true) {
            $result['errors'][] = ['file' => $name, 'message' => 'לא ניתן לפתוח את קובץ ה־ZIP'];
            return;
        }
        $max = (int) config('archive.zip_max_entries', 5000);
        $maxBytes = (int) config('archive.file_max_kb', 102400) * 1024;
        for ($i = 0; $i < min($zip->numFiles, $max); $i++) {
            $stat = $zip->statIndex($i);
            $entry = $stat['name'] ?? '';
            // folders, macOS metadata and hidden files are not chat files
            if ($entry === '' || str_ends_with($entry, '/') || str_contains($entry, '__MACOSX') || str_starts_with(basename($entry), '.')) {
                continue;
            }
            if (($stat['size'] ?? 0) > $maxBytes) {
                $result['errors'][] = ['file' => basename($entry), 'message' => 'הקובץ גדול מדי'];
                continue;
            }
            $contents = $zip->getFromIndex($i);
            if ($contents === false) {
                $result['errors'][] = ['file' => basename($entry), 'message' => 'לא ניתן לקרוא את הקובץ'];
                continue;
            }
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $this->storeOne(basename($entry), $contents, $finfo->buffer($contents) ?: null, $result);
        }
        if ($zip->numFiles > $max) {
            $result['errors'][] = ['file' => $name, 'message' => "ה־ZIP מכיל יותר מ־{$max} קבצים; נקלטו הראשונים בלבד"];
        }
        $zip->close();
    }

    private function storeOne(string $originalName, string $contents, ?string $mime, array &$result): void
    {
        // only the file name is kept (never a path from the upload or the ZIP)
        $originalName = trim(basename(str_replace('\\', '/', $originalName)));
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($originalName === '' || !in_array($extension, config('archive.allowed_extensions', []), true)) {
            $result['errors'][] = ['file' => $originalName, 'message' => 'סוג הקובץ אינו נתמך'];
            return;
        }
        if (ArchiveFile::where('original_name', $originalName)->exists()) {
            $result['skipped']++;
            return;
        }
        $path = rtrim(config('archive.files_dir', 'archive/files'), '/') . '/' . Uuid::uuid4() . '.' . $extension;
        if (!$this->StorageService->disk()->put($path, $contents)) {
            $result['errors'][] = ['file' => $originalName, 'message' => 'שמירת הקובץ נכשלה'];
            return;
        }
        ArchiveFile::create([
            'original_name' => $originalName,
            'path' => $path,
            'mime' => $mime,
            'size' => strlen($contents),
        ]);
        $result['imported']++;
    }

    /** name => file, for every attachment mentioned in the given archive items */
    public static function filesFor(iterable $items): array
    {
        $names = [];
        foreach ($items as $item) {
            foreach (($item->payload['chat'] ?? []) as $message) {
                foreach (($message['attachments'] ?? []) as $attachment) {
                    $name = is_array($attachment) ? ($attachment['name'] ?? null) : $attachment;
                    if (is_string($name) && $name !== '') {
                        $names[] = basename($name);
                    }
                }
            }
        }
        if (!$names) {
            return [];
        }
        return ArchiveFile::whereIn('original_name', array_unique($names))->get()->keyBy('original_name')->all();
    }
}
