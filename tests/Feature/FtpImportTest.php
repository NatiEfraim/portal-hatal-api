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
use Illuminate\Support\Facades\Artisan;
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

    // the names the mobile app gives the files it leaves on the FTP server: PrtlHatal for the tasks JSON, PrtlHatalFiles for the images and PDFs
    private const EXPORT_NAME = 'PrtlHatal_dddddddd-0000-4000-8000-000000000001_2026-10-29_14_05_03.json';
    private const ATTACHMENT_NAME = 'PrtlHatalFiles_' . self::FILE . '_2026-10-29_14_05_04.jpg';

    // the generated names, for sprintf(prefix, extension)
    private const NAME = '#^%s_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}_\d{4}-\d{2}-\d{2}_\d{2}_\d{2}_\d{2}\.%s$#';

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

    private function export(string $task = self::TASK): string
    {
        return json_encode(['tasks' => [[
            'uuid' => $task,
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
        $at = Carbon::parse('2026-10-29 14:05:03');

        $pdf = ImportedFilePrefixEnum::forExtension('PDF')->fileName(self::FILE, 'PDF', $at);
        $this->assertSame('PrtlHatalFiles_' . self::FILE . '_2026-10-29_14_05_03.pdf', $pdf);
        $this->assertSame(self::FILE, ImportedFilePrefixEnum::uuidIn($pdf));

        $json = ImportedFilePrefixEnum::forExtension('json')->fileName(self::FILE, 'json', $at);
        $this->assertSame('PrtlHatal_' . self::FILE . '_2026-10-29_14_05_03.json', $json);
        $this->assertSame(self::FILE, ImportedFilePrefixEnum::uuidIn($json));

        $this->assertNull(ImportedFilePrefixEnum::uuidIn(self::FILE . '.pdf'));
        $this->assertNull(ImportedFilePrefixEnum::uuidIn('2026-10-29_14-05-03_tasks.json'));
    }

    public function test_the_json_has_one_prefix_and_the_images_and_pdfs_have_another(): void
    {
        $this->assertSame('PrtlHatal', ImportedFilePrefixEnum::PRTL_HATAL->value);
        $this->assertSame('PrtlHatalFiles', ImportedFilePrefixEnum::PRTL_HATAL_FILES->value);

        $this->assertSame(ImportedFilePrefixEnum::PRTL_HATAL, ImportedFilePrefixEnum::forExtension('json'));
        $this->assertSame(ImportedFilePrefixEnum::PRTL_HATAL, ImportedFilePrefixEnum::forExtension('JSON'));
        foreach (['png', 'jpg', 'jpeg', 'pdf', 'PDF', 'docx', 'zip', ''] as $extension) {
            $this->assertSame(ImportedFilePrefixEnum::PRTL_HATAL_FILES, ImportedFilePrefixEnum::forExtension($extension), "'{$extension}' is a file");
        }
    }

    public function test_only_a_name_with_the_prefix_of_its_kind_and_an_underscore_is_ours(): void
    {
        $uuid = self::FILE;
        $ours = [
            self::EXPORT_NAME,
            self::ATTACHMENT_NAME,
            'PrtlHatal_export.json',
            'PrtlHatal_export.JSON',
            'PrtlHatalFiles_IMG_0001.png',
            'PrtlHatalFiles_report.pdf',
            "PrtlHatalFiles_{$uuid}_2026-10-29_14_05_04.PNG",
        ];
        foreach ($ours as $name) {
            $this->assertTrue(ImportedFilePrefixEnum::isPrefixed($name), "{$name} is one of ours");
        }

        $notOurs = [
            'export.json', 'IMG_0001.png', "{$uuid}.pdf",                                // no prefix
            "PrtlHatalFiles_{$uuid}_2026-10-29_14_05_03.json",                           // a JSON with the prefix of the files
            "PrtlHatal_{$uuid}_2026-10-29_14_05_04.png", 'PrtlHatal_report.pdf',        // an image / PDF with the prefix of the JSON
            'prtlhatal_export.json', 'prtlhatalfiles_report.pdf',                        // wrong case
            'PrtlHatalExport.json', 'PrtlHatalFilesReport.pdf',                          // no underscore after the prefix
            'old_PrtlHatal_export.json', 'old_PrtlHatalFiles_report.pdf',                // the prefix is not at the start
            '.PrtlHatal_export.json', '',
        ];
        foreach ($notOurs as $name) {
            $this->assertFalse(ImportedFilePrefixEnum::isPrefixed($name), "{$name} is not one of ours");
        }
    }

    public function test_a_json_from_ftp_is_imported_and_kept_in_loaded_jsons_under_its_name(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->actAsAdmin();

        $response = $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.found', 1)
            ->assertJsonPath('data.ftp.staged', 1)
            ->assertJsonPath('data.import.imported', 1);

        $this->assertSame(1, Task::where('uuid', self::TASK)->count(), 'the tasks are saved in the database');
        $this->assertSame(1, ArchiveItem::where('original_uuid', self::TASK)->count());

        $backups = $this->inBucket('loaded-jsons');
        $this->assertSame(['loaded-jsons/' . self::EXPORT_NAME], $backups);
        $this->assertSame($backups[0], $response->json('data.import.files.0.backup'));
        $this->assertSame([], $this->inBucket('import-jsons'), 'it is not imported again');
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'), 'the file left the FTP server');
    }

    public function test_an_attachment_named_with_its_file_uuid_is_linked_and_kept_in_loaded_files_under_its_name(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertOk()->assertJsonPath('data.ftp.staged', 2);

        $file = File::where('uuid', self::FILE)->sole();
        $this->assertSame('loaded-files/' . self::ATTACHMENT_NAME, $file->path);
        $this->assertSame('jpeg-bytes', Storage::disk('minio')->get($file->path));
        $this->assertSame([$file->path], $this->inBucket('loaded-files'));
        $this->assertSame([], $this->inBucket('import-files'));
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_an_attachment_that_arrives_before_its_json_waits_and_is_linked_with_the_json(): void
    {
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();
        $this->assertCount(1, $this->inBucket('import-files'), 'it waits for its task');

        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->postJson(self::URL)->assertOk();

        $this->assertSame('loaded-files/' . self::ATTACHMENT_NAME, File::where('uuid', self::FILE)->sole()->path);
        $this->assertSame([], $this->inBucket('import-files'));
    }

    public function test_an_image_or_pdf_named_with_the_prefix_but_without_a_file_uuid_is_kept_in_loaded_files_under_a_random_uuid(): void
    {
        $this->onFtp('PrtlHatalFiles_IMG_0001.png', 'png-bytes');
        $this->onFtp('PrtlHatalFiles_report.pdf', 'pdf-bytes');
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
            $this->assertMatchesRegularExpression(sprintf(self::NAME, 'PrtlHatalFiles', $extension), $match[0]);
        }
        $this->assertSame(0, File::count());
        $this->assertEqualsCanonicalizing(['PrtlHatalFiles_IMG_0001.png', 'PrtlHatalFiles_report.pdf'], DigitalHatchFetchedFile::pluck('file_name')->all(), 'the image and the pdf are recorded by the name they had on the server');
        $this->assertSame([], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_a_json_named_with_the_prefix_but_without_a_uuid_is_kept_in_loaded_jsons_under_a_random_uuid(): void
    {
        $this->onFtp('PrtlHatal_export.json', $this->export());
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertOk()->assertJsonPath('data.import.imported', 1);

        $backups = $this->inBucket('loaded-jsons');
        $this->assertCount(1, $backups);
        $this->assertMatchesRegularExpression(sprintf(self::NAME, 'PrtlHatal', 'json'), basename($backups[0]));
        $this->assertSame(['PrtlHatal_export.json'], DigitalHatchFetchedFile::pluck('file_name')->all(), 'recorded by the name it had on the server');
    }

    public function test_only_files_named_with_the_prefix_are_read(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');

        // whatever else is on the server is none of our business, even though deleting after import is on
        $others = [
            'export.json' => $this->export('aaaaaaaa-0000-4000-8000-0000000000ff'),
            'IMG_0001.png' => 'png-bytes',
            'report.pdf' => 'pdf-bytes',
            self::FILE . '.jpg' => 'jpeg-bytes',
            'PrtlHatalExport.json' => $this->export('aaaaaaaa-0000-4000-8000-0000000000fe'),
            'old_PrtlHatal_export.json' => $this->export('aaaaaaaa-0000-4000-8000-0000000000fd'),
        ];
        foreach ($others as $name => $contents) {
            $this->onFtp($name, $contents);
        }
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.found', 2)
            ->assertJsonPath('data.ftp.staged', 2)
            ->assertJsonPath('data.ftp.skipped', [])
            ->assertJsonPath('data.import.imported', 1);

        $this->assertEqualsCanonicalizing([self::EXPORT_NAME, self::ATTACHMENT_NAME], DigitalHatchFetchedFile::pluck('file_name')->all(), 'only our files are recorded');
        $this->assertSame(1, Task::count(), 'only the tasks of our JSON are imported');
        $this->assertSame(['loaded-jsons/' . self::EXPORT_NAME], $this->inBucket('loaded-jsons'));
        $this->assertSame(['loaded-files/' . self::ATTACHMENT_NAME], $this->inBucket('loaded-files'));
        $this->assertSame([], $this->inBucket('import-jsons'));
        $this->assertSame([], $this->inBucket('import-files'));
        $this->assertEqualsCanonicalizing(
            array_map(fn ($name) => "outbox/{$name}", array_keys($others)),
            Storage::disk('digital-hatch')->files('outbox'),
            'the other files stay on the FTP server'
        );
    }

    public function test_a_file_named_with_the_prefix_of_the_other_kind_is_not_read(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');

        // a JSON named like an image, and an image and a PDF named like the JSON
        $wrongKind = [
            'PrtlHatalFiles_dddddddd-0000-4000-8000-000000000002_2026-10-29_14_05_05.json' => $this->export('aaaaaaaa-0000-4000-8000-0000000000ff'),
            'PrtlHatal_' . self::FILE . '_2026-10-29_14_05_06.jpg' => 'wrong-kind-bytes',
            'PrtlHatal_eeeeeeee-0000-4000-8000-000000000001_2026-10-29_14_05_07.pdf' => 'pdf-bytes',
        ];
        foreach ($wrongKind as $name => $contents) {
            $this->onFtp($name, $contents);
        }
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.found', 2)
            ->assertJsonPath('data.ftp.staged', 2)
            ->assertJsonPath('data.ftp.skipped', [])
            ->assertJsonPath('data.import.imported', 1);

        $this->assertEqualsCanonicalizing([self::EXPORT_NAME, self::ATTACHMENT_NAME], DigitalHatchFetchedFile::pluck('file_name')->all());
        $this->assertSame(1, Task::count(), 'only the tasks of the JSON named PrtlHatal_ are imported');
        $this->assertSame(['loaded-files/' . self::ATTACHMENT_NAME], $this->inBucket('loaded-files'));
        $this->assertSame('jpeg-bytes', Storage::disk('minio')->get('loaded-files/' . self::ATTACHMENT_NAME), 'the attachment is the one named PrtlHatalFiles_');
        $this->assertEqualsCanonicalizing(
            array_map(fn ($name) => "outbox/{$name}", array_keys($wrongKind)),
            Storage::disk('digital-hatch')->files('outbox'),
            'the files named with the prefix of the other kind stay on the FTP server'
        );
    }

    public function test_a_server_with_no_file_named_with_the_prefix_of_its_kind_returns_404(): void
    {
        $this->onFtp('export.json', $this->export());
        $this->onFtp('IMG_0001.png', 'png-bytes');
        $this->onFtp('PrtlHatalFiles_dddddddd-0000-4000-8000-000000000002_2026-10-29_14_05_05.json', $this->export());
        $this->onFtp('PrtlHatal_' . self::FILE . '_2026-10-29_14_05_06.png', 'png-bytes');
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertNotFound();

        $this->assertSame(0, Task::count());
        $this->assertSame(0, DigitalHatchFetchedFile::count());
        $this->assertCount(4, Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_an_unsupported_file_is_left_on_the_ftp_server(): void
    {
        $unsupported = 'PrtlHatalFiles_' . self::FILE . '_2026-10-29_14_05_05.exe';
        $this->onFtp($unsupported, 'x');
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.skipped.0.file', $unsupported);

        $this->assertSame(["outbox/{$unsupported}"], Storage::disk('digital-hatch')->files('outbox'));
        $this->assertSame([self::EXPORT_NAME], DigitalHatchFetchedFile::pluck('file_name')->all());
    }

    public function test_files_stay_on_the_ftp_server_when_deleting_is_turned_off(): void
    {
        config(['services.digital-hatch.delete_after_import' => false]);
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->actAsAdmin();

        $this->postJson(self::URL)->assertOk();

        $this->assertSame(1, Task::count());
        $this->assertSame(['outbox/' . self::EXPORT_NAME], Storage::disk('digital-hatch')->files('outbox'));
    }

    public function test_a_file_read_before_is_not_read_again(): void
    {
        config(['services.digital-hatch.delete_after_import' => false]);
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();
        $this->assertSame([self::EXPORT_NAME], DigitalHatchFetchedFile::pluck('file_name')->all(), 'its name is recorded');
        $this->assertNotNull(DigitalHatchFetchedFile::first()->uuid);

        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');
        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.skipped.0', ['file' => self::EXPORT_NAME, 'message' => 'already read'])
            ->assertJsonPath('data.ftp.staged', 1);

        $this->assertCount(1, $this->inBucket('loaded-jsons'), 'the JSON was not copied again');
        $this->assertSame([self::EXPORT_NAME, self::ATTACHMENT_NAME], DigitalHatchFetchedFile::orderBy('id')->pluck('file_name')->all());
        $this->assertCount(2, Storage::disk('digital-hatch')->files('outbox'), 'the files stay on the FTP server');
    }

    public function test_a_name_already_in_the_fetched_table_is_skipped_without_being_read(): void
    {
        DigitalHatchFetchedFile::create(['file_name' => self::EXPORT_NAME]);
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.found', 1)
            ->assertJsonPath('data.ftp.skipped', [['file' => self::EXPORT_NAME, 'message' => 'already read']])
            ->assertJsonPath('data.ftp.staged', 1);

        $this->assertSame(0, Task::count(), 'the recorded JSON is not imported');
        $this->assertSame([], $this->inBucket('import-jsons'));
        $this->assertSame([], $this->inBucket('loaded-jsons'));
        $this->assertEqualsCanonicalizing([self::EXPORT_NAME, self::ATTACHMENT_NAME], DigitalHatchFetchedFile::pluck('file_name')->all());
    }

    public function test_a_file_that_could_not_be_copied_is_not_recorded_so_it_is_tried_again(): void
    {
        config(['archive.file_max_kb' => 0]);
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->actAsAdmin();

        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.errors.0', ['file' => self::EXPORT_NAME, 'message' => 'the file is too large']);

        $this->assertSame(0, DigitalHatchFetchedFile::count());
        $this->assertSame(['outbox/' . self::EXPORT_NAME], Storage::disk('digital-hatch')->files('outbox'), 'it is still on the FTP server');

        config(['archive.file_max_kb' => 102400]);
        $this->postJson(self::URL)->assertOk()->assertJsonPath('data.import.imported', 1);

        $this->assertSame([self::EXPORT_NAME], DigitalHatchFetchedFile::pluck('file_name')->all());
    }

    public function test_a_file_with_nothing_new_returns_404(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();

        $this->postJson(self::URL)->assertNotFound();
    }

    public function test_an_attachment_already_in_the_bucket_is_not_stored_twice(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');
        $this->actAsAdmin();
        $this->postJson(self::URL)->assertOk();

        // the same attachment again, under a name that was not read before
        $again = 'PrtlHatalFiles_' . self::FILE . '_2026-10-30_08_00_00.jpg';
        $this->onFtp($again, 'jpeg-bytes');
        $this->postJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.ftp.skipped.0.message', 'already in the bucket');

        $this->assertCount(1, $this->inBucket('loaded-files'));
    }

    public function test_a_file_the_app_already_named_keeps_its_name_in_the_bucket(): void
    {
        $json = 'PrtlHatal_dddddddd-0000-4000-8000-000000000001_2026-10-29_14_05_03.json';
        $image = 'PrtlHatalFiles_' . self::FILE . '_2026-10-29_14_05_04.png';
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
        $this->onFtp(self::EXPORT_NAME, $this->export());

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
            $this->assertTrue(ImportedFilePrefixEnum::isPrefixed($name), "{$name} has the prefix of its kind");
        }
        $this->assertCount(1, preg_grep(sprintf(self::NAME, 'PrtlHatal', 'json'), $names), 'the JSON is PrtlHatal_...');
        $this->assertCount(1, preg_grep(sprintf(self::NAME, 'PrtlHatalFiles', 'png'), $names), 'the image is PrtlHatalFiles_...');

        $this->getJson('/api/test-ftp')->assertOk()->assertJsonPath('data.import.imported', 1);

        $task = Task::sole();
        $file = $task->notes()->with('files')->get()->pluck('files')->flatten()->sole();
        $this->assertStringStartsWith('loaded-files/PrtlHatalFiles_' . $file->uuid . '_', $file->path);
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
        $this->onFtp(self::EXPORT_NAME, $this->export());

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

    public function test_the_ftp_command_is_scheduled_every_five_minutes(): void
    {
        Artisan::call('schedule:list');

        $this->assertMatchesRegularExpression('#\*/5 \* \* \* \*\s+php artisan archive:import-ftp#', Artisan::output());
    }

    public function test_the_ftp_command_queues_one_import_at_a_time(): void
    {
        Queue::fake();

        $this->artisan('archive:import-ftp')->expectsOutputToContain('FTP import queued.')->assertSuccessful();
        $this->artisan('archive:import-ftp')->assertSuccessful();

        Queue::assertPushed(ImportTasksFromFtpJob::class, 1);
    }

    public function test_the_ftp_command_imports_through_the_job(): void
    {
        $this->onFtp(self::EXPORT_NAME, $this->export());
        $this->onFtp(self::ATTACHMENT_NAME, 'jpeg-bytes');
        $this->onFtp('export.json', $this->export('aaaaaaaa-0000-4000-8000-0000000000ff'));

        $this->artisan('archive:import-ftp')->assertSuccessful();

        $this->assertSame(1, Task::count());
        $this->assertSame('loaded-files/' . self::ATTACHMENT_NAME, File::where('uuid', self::FILE)->sole()->path);
        $this->assertSame(['loaded-jsons/' . self::EXPORT_NAME], $this->inBucket('loaded-jsons'));
        $this->assertSame(['outbox/export.json'], Storage::disk('digital-hatch')->files('outbox'), 'a file that is not ours stays');
    }

    public function test_a_failed_ftp_import_is_thrown_so_the_queue_retries_it(): void
    {
        $this->mock(FtpImportService::class, fn ($mock) => $mock->shouldReceive('importFromFtp')->once()->andReturn(HttpStatusEnum::ERROR));

        $this->expectException(RuntimeException::class);
        (new ImportTasksFromFtpJob())->handle(app(FtpImportService::class));
    }
}
