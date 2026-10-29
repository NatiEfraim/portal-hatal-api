<?php

namespace Tests\Feature;

use App\Enums\HttpStatusEnum;
use App\Enums\ImportedFilePrefixEnum;
use App\Enums\Role;
use App\Jobs\ImportTasksFromFtpJob;
use App\Models\ArchiveItem;
use App\Models\DigitalHatchFetchedFile;
use App\Models\File;
use App\Models\Task;
use App\Models\User;
use App\Services\FtpImportService;
use Carbon\Carbon;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use RuntimeException;
use Tests\TestCase;

class FtpImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/archive/ftp';

    private const TASK = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const FILE = 'ffffffff-0000-4000-8000-000000000001';
    private const CREATOR = ['uuid' => '11111111-1111-4111-8111-111111111111', 'full_name' => 'יוצר בדיקה', 'personal_id' => '000000018'];

    private const NAME = '#^PrtlHatal_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}_\d{4}-\d{2}-\d{2}_\d{2}_\d{2}_\d{2}\.%s$#';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'filesystems.storage_service' => 'minio',
            'filesystems.disks.digital-hatch.host' => 'ftp.test',
            'services.digital-hatch.disk' => 'digital-hatch',
            'services.digital-hatch.import_path' => 'outbox',
            'services.digital-hatch.import_files_path' => 'outbox',
            'services.digital-hatch.delete_after_import' => true,
        ]);
        Storage::fake('minio');
        Storage::fake('digital-hatch');
    }

    private function actAsAdmin(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::create(['personal_number' => '1000001', 'full_name' => 'admin']);
        $admin->assignRole(Role::ADMIN);
        Passport::actingAs($admin);
    }

    private function export(): string
    {
        return json_encode(['tasks' => [[
            'uuid' => self::TASK,
            'title' => 'משימה מה-FTP',
            'status' => 'done',
            'due_at' => '2026-10-29 00:00:00',
            'closed_at' => '2026-10-15 09:20:19',
            'created_at' => '2026-10-15 09:02:03',
            'creator' => self::CREATOR,
            'assignees' => [],
            'notes' => [
                ['uuid' => 'bbbbbbbb-0000-4000-8000-000000000001', 'note' => '', 'actor_type' => 'user', 'user' => self::CREATOR, 'files' => [
                    ['uuid' => self::FILE, 'name' => '17.jpg', 'mime_type' => 'image/jpeg'],
                ], 'created_at' => '2026-10-15 09:10:00'],
            ],
            'history' => [],
        ]]], JSON_UNESCAPED_UNICODE);
    }

    private function onFtp(string $name, string $contents): void
    {
        Storage::disk('digital-hatch')->put("outbox/{$name}", $contents);
    }

    // the files in a bucket folder, without the folder placeholder
    private function inBucket(string $folder): array
    {
        return array_values(array_filter(Storage::disk('minio')->files($folder), fn ($path) => !str_starts_with(basename($path), '.')));
    }

    public function test_the_generated_name_is_prefix_uuid_day_and_time(): void
    {
        $name = ImportedFilePrefixEnum::PRTL_HATAL->fileName(self::FILE, 'PDF', Carbon::parse('2026-10-29 14:05:03'));

        $this->assertSame('PrtlHatal_' . self::FILE . '_2026-10-29_14_05_03.pdf', $name);
        $this->assertSame(self::FILE, ImportedFilePrefixEnum::uuidIn($name));
        $this->assertNull(ImportedFilePrefixEnum::uuidIn(self::FILE . '.pdf'));
        $this->assertNull(ImportedFilePrefixEnum::uuidIn('2026-10-29_14-05-03_tasks.json'));
    }

    public function test_a_json_from_ftp_is_imported_and_kept_in_loaded_jsons_under_the_generated_name(): void
    {
        $this->onFtp('export.json', $this->export());
        $this->actAsAdmin();

        $response = $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.found', 1)
            ->assertJsonPath('data.ftp.staged', 1)
            ->assertJsonPath('data.import.imported', 1);

        $this->assertSame(1, Task::where('uuid', self::TASK)->count(), 'the tasks are saved in the database');
        $this->assertSame(1, ArchiveItem::where('original_uuid', self::TASK)->count());

        $backups = $this->inBucket('loaded-jsons');
        $this->assertCount(1, $backups);
        $this->assertMatchesRegularExpression(sprintf(self::NAME, 'json'), basename($backups[0]));
        $this->assertSame($backups[0], $response->json('data.import.files.0.backup'));
        $this->assertSame([], $this->inBucket('import-jsons'), 'it is not imported again');
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'), 'the file left the FTP server');
    }

    public function test_an_attachment_named_by_its_uuid_is_linked_and_kept_in_loaded_files_under_the_generated_name(): void
    {
        $this->onFtp('export.json', $this->export());
        $this->onFtp(self::FILE . '.jpg', 'jpeg-bytes');
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertOk()->assertJsonPath('data.ftp.staged', 2);

        $file = File::where('uuid', self::FILE)->sole();
        $this->assertMatchesRegularExpression(sprintf(self::NAME, 'jpg'), basename($file->path));
        $this->assertStringStartsWith('loaded-files/PrtlHatal_' . self::FILE . '_', $file->path);
        $this->assertSame('jpeg-bytes', Storage::disk('minio')->get($file->path));
        $this->assertSame([$file->path], $this->inBucket('loaded-files'));
        $this->assertSame([], $this->inBucket('import-files'));
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_an_attachment_that_arrives_before_its_json_waits_and_is_linked_with_the_json(): void
    {
        $this->onFtp(self::FILE . '.jpg', 'jpeg-bytes');
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();
        $this->assertCount(1, $this->inBucket('import-files'), 'it waits for its task');

        $this->onFtp('export.json', $this->export());
        $this->postJson(self::URL)->assertOk();

        $this->assertStringStartsWith('loaded-files/PrtlHatal_' . self::FILE . '_', File::where('uuid', self::FILE)->sole()->path);
        $this->assertSame([], $this->inBucket('import-files'));
    }

    public function test_an_image_or_pdf_that_cannot_be_linked_is_kept_in_loaded_files_under_a_random_uuid(): void
    {
        $this->onFtp('IMG_0001.png', 'png-bytes');
        $this->onFtp('report.pdf', 'pdf-bytes');
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.stored', 2)
            ->assertJsonPath('data.import', null);

        $names = array_map('basename', $this->inBucket('loaded-files'));
        $this->assertCount(2, $names);
        foreach (['png', 'pdf'] as $extension) {
            $match = array_values(array_filter($names, fn ($name) => str_ends_with($name, ".{$extension}")));
            $this->assertCount(1, $match);
            $this->assertMatchesRegularExpression(sprintf(self::NAME, $extension), $match[0]);
        }
        $this->assertSame(0, File::count());
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_an_unsupported_file_is_left_on_the_ftp_server(): void
    {
        $this->onFtp('notes.exe', 'x');
        $this->onFtp('export.json', $this->export());
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.skipped.0.file', 'notes.exe');

        $this->assertSame(['outbox/notes.exe'], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_files_stay_on_the_ftp_server_when_deleting_is_turned_off(): void
    {
        config(['services.digital-hatch.delete_after_import' => false]);
        $this->onFtp('export.json', $this->export());
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertOk();

        $this->assertSame(1, Task::count());
        $this->assertSame(['outbox/export.json'], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_a_file_read_before_is_not_read_again(): void
    {
        config(['services.digital-hatch.delete_after_import' => false]);
        $this->onFtp('export.json', $this->export());
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();
        $this->assertSame(['export.json'], DigitalHatchFetchedFile::pluck('file_name')->all(), 'its name is recorded');
        $this->assertNotNull(DigitalHatchFetchedFile::first()->uuid);

        $this->onFtp('IMG_0001.png', 'png-bytes');
        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.skipped.0', ['file' => 'export.json', 'message' => 'already read'])
            ->assertJsonPath('data.ftp.stored', 1);

        $this->assertCount(1, $this->inBucket('loaded-jsons'), 'the JSON was not copied again');
        $this->assertSame(['export.json', 'IMG_0001.png'], DigitalHatchFetchedFile::orderBy('id')->pluck('file_name')->all());
        $this->assertCount(2, Storage::disk('digital-hatch')->files('outbox'), 'the files stay on the FTP server');
    }

    public function test_a_file_with_nothing_new_returns_404(): void
    {
        $this->onFtp('export.json', $this->export());
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();

        $this->postJson(self::URL)->assertNotFound();
    }

    public function test_an_attachment_already_in_the_bucket_is_not_stored_twice(): void
    {
        $this->onFtp('export.json', $this->export());
        $this->onFtp(self::FILE . '.jpg', 'jpeg-bytes');
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();

        // the same attachment under a name that was not read before
        DigitalHatchFetchedFile::query()->delete();
        $this->onFtp(self::FILE . '.jpg', 'jpeg-bytes');
        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.skipped.0.message', 'already in the bucket');

        $this->assertCount(1, $this->inBucket('loaded-files'));
    }

    public function test_a_file_the_app_already_named_keeps_its_name_in_the_bucket(): void
    {
        $json = 'PrtlHatal_dddddddd-0000-4000-8000-000000000001_2026-10-29_14_05_03.json';
        $image = 'PrtlHatal_' . self::FILE . '_2026-10-29_14_05_04.png';
        $this->onFtp($json, $this->export());
        $this->onFtp($image, 'png-bytes');
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertOk()->assertJsonPath('data.ftp.staged', 2);

        $this->assertSame(["loaded-jsons/{$json}"], $this->inBucket('loaded-jsons'));
        $this->assertSame("loaded-files/{$image}", File::where('uuid', self::FILE)->sole()->path);
        $this->assertSame('png-bytes', Storage::disk('minio')->get("loaded-files/{$image}"));
        $this->assertEqualsCanonicalizing([$json, $image], DigitalHatchFetchedFile::pluck('file_name')->all());
    }

    public function test_the_test_route_runs_without_login(): void
    {
        $this->onFtp('export.json', $this->export());

        $this->getJson('/api/test-ftp')->assertOk()->assertJsonPath('data.import.imported', 1);

        $this->assertSame(1, Task::count());
    }

    public function test_the_sample_files_are_imported_with_their_image(): void
    {
        $this->artisan('archive:make-ftp-sample')->assertSuccessful();

        $names = array_map('basename', Storage::disk('digital-hatch')->files('outbox'));
        $this->assertCount(2, $names);
        foreach ($names as $name) {
            $this->assertNotNull(ImportedFilePrefixEnum::uuidIn($name), "{$name} is named like the app names its files");
        }

        $this->getJson('/api/test-ftp')->assertOk()->assertJsonPath('data.import.imported', 1);

        $task = Task::sole();
        $file = $task->notes()->with('files')->get()->pluck('files')->flatten()->sole();
        $this->assertStringStartsWith('loaded-files/PrtlHatal_' . $file->uuid . '_', $file->path);
        $this->assertStringStartsWith("\x89PNG", Storage::disk('minio')->get($file->path));
        $this->assertCount(1, $this->inBucket('loaded-jsons'));
        $this->assertSame(2, DigitalHatchFetchedFile::count());
    }

    public function test_it_returns_404_when_nothing_is_waiting_on_the_ftp_server(): void
    {
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertNotFound();
    }

    public function test_it_returns_503_when_the_ftp_connection_is_not_configured(): void
    {
        config(['filesystems.disks.digital-hatch.host' => null]);
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertStatus(503);
    }

    public function test_ftp_import_is_for_admins_only(): void
    {
        $this->onFtp('export.json', $this->export());

        $this->postJson(self::URL)->assertUnauthorized();

        $this->seed(RoleAndPermissionSeeder::class);
        $viewer = User::create(['personal_number' => '1000002', 'full_name' => 'viewer']);
        $viewer->assignRole(Role::ARCHIVE_VIEWER);
        Passport::actingAs($viewer);
        $this->postJson(self::URL)->assertForbidden();

        $this->assertSame(0, Task::count());
        $this->assertCount(1, Storage::disk('digital-hatch')->files('outbox'));
    }

    /* ---------- command -> trait -> ArchiveService -> job ---------- */

    public function test_the_ftp_command_queues_one_import_at_a_time(): void
    {
        Queue::fake();

        $this->artisan('archive:import-ftp')->expectsOutputToContain('FTP import queued.')->assertSuccessful();
        $this->artisan('archive:import-ftp')->assertSuccessful();

        Queue::assertPushed(ImportTasksFromFtpJob::class, 1);
    }

    public function test_the_ftp_command_imports_through_the_job(): void
    {
        $this->onFtp('export.json', $this->export());
        $this->onFtp(self::FILE . '.jpg', 'jpeg-bytes');

        $this->artisan('archive:import-ftp')->assertSuccessful();

        $this->assertSame(1, Task::count());
        $this->assertStringStartsWith('loaded-files/PrtlHatal_', File::where('uuid', self::FILE)->sole()->path);
        $this->assertCount(1, $this->inBucket('loaded-jsons'));
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_a_failed_ftp_import_is_thrown_so_the_queue_retries_it(): void
    {
        $this->mock(FtpImportService::class, fn ($mock) => $mock->shouldReceive('importFromFtp')->once()->andReturn(HttpStatusEnum::ERROR));

        $this->expectException(RuntimeException::class);
        (new ImportTasksFromFtpJob())->handle(app(FtpImportService::class));
    }
}
