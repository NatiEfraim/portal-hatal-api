<?php

namespace App\Services;

use App\Enums\HttpStatusEnum;
use App\Enums\ImportedFilePrefixEnum;
use App\Models\DigitalHatchFetchedFile;
use App\Models\File;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pulls the tasks JSON, images and PDFs from the FTP server into the bucket, then runs the regular import
 * (TaskImportService::importFromBucket). Files are stored as PrtlHatal_<uuid>_<day>_<H>_<M>_<S>.<extension>.
 * Each file read is recorded in digital_hatch_fetched_files and never read again.
 */
class FtpImportService
{
    public function __construct(private StorageService $StorageService, private TaskImportService $TaskImportService) {}

    /** @return array{ftp: array, import: array|null}|HttpStatusEnum */
    public function importFromFtp()
    {
        try {
            $diskName = config('services.digital-hatch.disk', 'digital-hatch');
            if (config("filesystems.disks.{$diskName}.driver") === 'ftp' && blank(config("filesystems.disks.{$diskName}.host"))) {
                return HttpStatusEnum::MISSING;
            }

            $summary = $this->pull(Storage::disk($diskName));
            $import = $this->TaskImportService->importFromBucket();

            if ($import === HttpStatusEnum::ERROR) {
                return HttpStatusEnum::ERROR;
            }
            if ($import === HttpStatusEnum::NOT_FOUND) {
                if (!$summary['found']) {
                    return HttpStatusEnum::NOT_FOUND;
                }
                $import = null;
            }

            return ['ftp' => $summary, 'import' => $import];
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    /** Copies the importable files of the FTP folder into the bucket. */
    private function pull(FilesystemAdapter $ftp): array
    {
        $bucket = $this->StorageService->disk();
        $attachments = config('archive.allowed_extensions', []);
        $maxBytes = (int) config('archive.file_max_kb', 102400) * 1024;
        $summary = ['found' => 0, 'staged' => 0, 'stored' => 0, 'skipped' => [], 'errors' => [], 'files' => []];
        $seen = [];

        foreach ($this->listing($ftp) as $path) {
            $name = basename($path);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $isJson = $extension === 'json';

            if (str_starts_with($name, '.')) {
                continue;
            }
            if (!$isJson && !in_array($extension, $attachments, true)) {
                $summary['skipped'][] = ['file' => $name, 'message' => 'unsupported file type'];
                continue;
            }

            // already read in an earlier run
            if (DigitalHatchFetchedFile::where('file_name', $name)->exists()) {
                $summary['skipped'][] = ['file' => $name, 'message' => 'already read'];
                $this->release($ftp, $path);
                continue;
            }
            $summary['found']++;

            try {
                if ($ftp->size($path) > $maxBytes) {
                    throw new RuntimeException('the file is too large');
                }

                // the uuid in the name links an attachment to its task; other names get a generated one
                $generated = ImportedFilePrefixEnum::uuidIn($name);
                $fileUuid = $generated ?? strtolower(pathinfo($name, PATHINFO_FILENAME));
                $linkable = !$isJson && ($generated || Str::isUuid($fileUuid));

                if ($linkable) {
                    if (isset($seen[$fileUuid]) || $this->alreadyStored($bucket, $fileUuid)) {
                        $summary['skipped'][] = ['file' => $name, 'message' => 'already in the bucket'];
                        $this->release($ftp, $path);
                        continue;
                    }
                    $seen[$fileUuid] = true;
                }

                $folder = $isJson ? $this->TaskImportService->jsonsFolder()
                    : ($linkable ? $this->TaskImportService->filesFolder() : $this->TaskImportService->loadedFilesFolder());
                $target = $folder . '/' . ($generated
                    ? $name
                    : ImportedFilePrefixEnum::PRTL_HATAL->fileName($linkable ? $fileUuid : Str::uuid()->toString(), $extension));

                $this->upload($ftp, $bucket, $path, $target);
                DigitalHatchFetchedFile::firstOrCreate(['file_name' => $name]);
                $this->release($ftp, $path);

                $summary[$linkable || $isJson ? 'staged' : 'stored']++;
                $summary['files'][] = ['file' => $name, 'bucket_path' => $target];
            } catch (\Exception $e) {
                $summary['errors'][] = ['file' => $name, 'message' => $e->getMessage()];
                Log::error($e->getMessage());
            }
        }

        return $summary;
    }

    /** The JSON files of HATCH_IMPORT_PATH and the other files of HATCH_IMPORT_FILES_PATH (all of one shared folder). */
    private function listing(FilesystemAdapter $ftp): array
    {
        $jsonFolder = trim(config('services.digital-hatch.import_path', ''), '/');
        $filesFolder = trim(config('services.digital-hatch.import_files_path', ''), '/');
        $isJson = fn ($path) => strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json';

        if ($jsonFolder === $filesFolder) {
            return $ftp->files($jsonFolder);
        }

        return [
            ...array_filter($ftp->files($jsonFolder), $isJson),
            ...array_filter($ftp->files($filesFolder), fn ($path) => !$isJson($path)),
        ];
    }

    private function upload(FilesystemAdapter $ftp, FilesystemAdapter $bucket, string $from, string $to): void
    {
        $stream = $ftp->readStream($from);
        if (!is_resource($stream)) {
            throw new RuntimeException('could not read the file from the FTP server');
        }

        try {
            $stored = $bucket->put($to, $stream);
        } finally {
            fclose($stream);
        }

        if (!$stored || !$bucket->exists($to)) {
            throw new RuntimeException("could not upload the file to the bucket: {$to}");
        }
    }

    // an attachment already linked and stored needs no second copy
    private function alreadyStored(FilesystemAdapter $bucket, string $uuid): bool
    {
        $file = File::where('uuid', $uuid)->first();

        return $file && $bucket->exists($file->path);
    }

    private function release(FilesystemAdapter $ftp, string $path): void
    {
        if (config('services.digital-hatch.delete_after_import', true)) {
            $ftp->delete($path);
        }
    }
}
