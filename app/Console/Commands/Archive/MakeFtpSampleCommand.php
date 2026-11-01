<?php

namespace App\Console\Commands\Archive;

use App\Enums\ImportedFilePrefixEnum;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Testing only: leaves a random tasks JSON and the image its chat refers to in the FTP folder, named like the mobile
 * app names them (PrtlHatal_<uuid>_<day>_<H>_<M>_<S>.json and PrtlHatalFiles_<uuid>_<day>_<H>_<M>_<S>.png).
 */
class MakeFtpSampleCommand extends Command
{
    protected $signature = 'archive:make-ftp-sample';

    protected $description = 'Put a random tasks JSON and an image in the FTP folder, to test the FTP import';

    public function handle(): int
    {
        $disk = Storage::disk(config('services.digital-hatch.disk', 'digital-hatch'));
        $jsonFolder = trim(config('services.digital-hatch.import_path', ''), '/');
        $filesFolder = trim(config('services.digital-hatch.import_files_path', ''), '/');
        $at = now();

        $imageUuid = (string) Str::uuid();
        $image = ImportedFilePrefixEnum::PRTL_HATAL_FILES->fileName($imageUuid, 'png', $at);
        $json = ImportedFilePrefixEnum::PRTL_HATAL->fileName((string) Str::uuid(), 'json', $at);

        $disk->put(ltrim("{$filesFolder}/{$image}", '/'), $this->image($imageUuid));
        $disk->put(ltrim("{$jsonFolder}/{$json}", '/'), json_encode(['tasks' => [$this->task($imageUuid)]], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $this->info("Created {$json}");
        $this->info("Created {$image}");

        return self::SUCCESS;
    }

    private function task(string $imageUuid): array
    {
        $creator = $this->person('יוצר');
        $assignee = $this->person('מבצע');
        $opened = now()->subHours(3)->utc();
        $closed = now()->utc();
        $time = fn ($minutes) => $opened->copy()->addMinutes($minutes)->format('Y-m-d H:i:s');

        return [
            'uuid' => (string) Str::uuid(),
            'title' => 'משימת בדיקה FTP ' . random_int(1000, 9999),
            'description' => 'משימה אקראית שנוצרה לבדיקת הייבוא משרת ה-FTP',
            'status' => 'done',
            'due_at' => $closed->copy()->addDays(2)->format('Y-m-d H:i:s'),
            'closed_at' => $closed->format('Y-m-d H:i:s'),
            'created_at' => $time(0),
            'updated_at' => $closed->format('Y-m-d H:i:s'),
            'creator' => $creator,
            'assignees' => [$assignee + ['assigned_at' => $time(1), 'finished_at' => $closed->format('Y-m-d H:i:s')]],
            'managers' => [],
            'due_date_requests' => [],
            'notes' => [
                ['uuid' => (string) Str::uuid(), 'note' => 'המשימה נוצרה.', 'actor_type' => 'user', 'user' => $creator, 'files' => [], 'created_at' => $time(0)],
                ['uuid' => (string) Str::uuid(), 'note' => 'מצורפת תמונה', 'actor_type' => 'user', 'user' => $assignee, 'files' => [
                    ['uuid' => $imageUuid, 'name' => 'photo.png', 'mime_type' => 'image/png'],
                ], 'created_at' => $time(60)],
                ['uuid' => (string) Str::uuid(), 'note' => 'המשימה הסתיימה.', 'actor_type' => 'system', 'user' => null, 'files' => [], 'created_at' => $time(170)],
            ],
            'history' => [
                ['uuid' => (string) Str::uuid(), 'actor_type' => 'user', 'user' => $creator, 'changes' => [['key' => 'status', 'old_value' => null, 'new_value' => 'in_progress']], 'created_at' => $time(0)],
                ['uuid' => (string) Str::uuid(), 'actor_type' => 'user', 'user' => $assignee, 'changes' => [['key' => 'status', 'old_value' => 'in_progress', 'new_value' => 'done']], 'created_at' => $time(170)],
            ],
        ];
    }

    private function person(string $role): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'full_name' => "{$role} " . random_int(100, 999),
            'personal_id' => (string) random_int(100000000, 999999999),
        ];
    }

    // a small random picture, so it is easy to tell the samples apart
    private function image(string $label): string
    {
        $picture = imagecreatetruecolor(320, 200);
        imagefill($picture, 0, 0, imagecolorallocate($picture, random_int(60, 220), random_int(60, 220), random_int(60, 220)));
        imagestring($picture, 3, 10, 90, substr($label, 0, 36), imagecolorallocate($picture, 255, 255, 255));

        ob_start();
        imagepng($picture);

        return ob_get_clean();
    }
}
