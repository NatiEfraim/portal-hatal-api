<?php

namespace Tests\Feature;

use App\Enums\HttpStatusEnum;
use App\Enums\Role;
use App\Enums\TaskActorTypeEnum;
use App\Enums\TaskStatusEnum;
use App\Jobs\ImportTasksFromBucketJob;
use App\Models\ArchiveItem;
use App\Models\File;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\TaskHistory;
use App\Models\TaskNote;
use App\Models\User;
use App\Services\TaskImportService;
use Carbon\Carbon;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use RuntimeException;
use Tests\TestCase;

class TaskImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/users/testing-import-tasks';

    private const CREATOR = ['uuid' => '11111111-1111-4111-8111-111111111111', 'full_name' => 'יוצר בדיקה', 'personal_id' => '000000018'];
    private const ASSIGNEE = ['uuid' => '22222222-2222-4222-8222-222222222222', 'full_name' => 'מבצע בדיקה', 'personal_id' => '000000026'];
    private const OTHER = ['uuid' => '33333333-3333-4333-8333-333333333333', 'full_name' => 'מבצע נוסף', 'personal_id' => '000000034'];

    private const TASK = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const FILE = 'ffffffff-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.storage_service' => 'minio']);
        Storage::fake('minio');
    }

    private function task(array $overrides = []): array
    {
        return array_merge([
            'uuid' => self::TASK,
            'title' => 'משימת בדיקה',
            'description' => 'תיאור',
            'status' => 'done',
            'due_at' => '2026-10-29 00:00:00',
            'closed_at' => '2026-10-15 09:20:19',
            'created_at' => '2026-10-15 09:02:03',
            'updated_at' => '2026-10-15 09:20:19',
            'creator' => self::CREATOR,
            'assignees' => [self::ASSIGNEE + ['assigned_at' => '2026-10-15 09:02:22', 'finished_at' => null]],
            'notes' => [
                ['uuid' => 'bbbbbbbb-0000-4000-8000-000000000001', 'note' => 'המשימה נוצרה.', 'actor_type' => 'user', 'user' => self::CREATOR, 'files' => [], 'created_at' => '2026-10-15 09:02:03'],
                ['uuid' => 'bbbbbbbb-0000-4000-8000-000000000002', 'note' => '', 'actor_type' => 'user', 'user' => self::ASSIGNEE, 'files' => [
                    ['uuid' => self::FILE, 'name' => '17.jpg', 'mime_type' => 'image/jpeg'],
                ], 'created_at' => '2026-10-15 09:10:00'],
                ['uuid' => 'bbbbbbbb-0000-4000-8000-000000000003', 'note' => 'המשימה בחריגה.', 'actor_type' => 'system', 'user' => null, 'files' => [], 'created_at' => '2026-10-15 09:15:00'],
            ],
            'history' => [
                ['uuid' => 'cccccccc-0000-4000-8000-000000000001', 'actor_type' => 'user', 'user' => self::CREATOR, 'changes' => [['key' => 'status', 'old_value' => null, 'new_value' => 'in_progress']], 'created_at' => '2026-10-15 09:02:03'],
                ['uuid' => 'cccccccc-0000-4000-8000-000000000002', 'actor_type' => 'user', 'user' => self::CREATOR, 'changes' => [['key' => 'status', 'old_value' => 'in_progress', 'new_value' => 'done']], 'created_at' => '2026-10-15 09:20:19'],
            ],
        ], $overrides);
    }

    private function actAsAdmin(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::create(['personal_number' => '1000001', 'full_name' => 'admin']);
        $admin->assignRole(Role::ADMIN);
        Passport::actingAs($admin);
    }

    private function upload(array $tasks, string $name = 'tasks.json'): void
    {
        Storage::disk('minio')->put("import-tasks/{$name}", json_encode(['tasks' => $tasks], JSON_UNESCAPED_UNICODE));
    }

    public function test_it_imports_a_task_with_all_its_relations_from_the_bucket(): void
    {
        $this->upload([$this->task()]);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.file', 'import-tasks/tasks.json')
            ->assertJsonPath('data.files.0.created', 1)
            ->assertJsonPath('data.files.0.failed', 0)
            ->assertJsonPath('data.files.0.attachments', ['stored' => 0, 'missing' => ['17.jpg']])
            ->assertJsonPath('data.tasks.0.title', 'משימת בדיקה')
            ->assertJsonPath('data.tasks.0.assignees', ['מבצע בדיקה'])
            ->assertJsonPath('data.tasks.0.notes', 3)
            ->assertJsonPath('data.tasks.0.files', 1)
            ->assertJsonPath('data.tasks.0.history', 2);

        $task = Task::where('uuid', self::TASK)->firstOrFail();
        $this->assertSame(TaskStatusEnum::DONE, $task->status);
        $this->assertSame('2026-10-15 09:02:03', $task->created_at->utc()->toDateTimeString(), 'export timestamps (UTC) are kept');
        $this->assertSame('2026-10-15 09:20:19', $task->closed_at->utc()->toDateTimeString());

        $creator = $task->creator;
        $this->assertSame(self::CREATOR['uuid'], $creator->uuid, 'app users keep their uuid');
        $this->assertSame(self::CREATOR['personal_id'], $creator->personal_id);
        $this->assertNull($creator->personal_number, 'imported users cannot log in to the portal');

        $assignee = $task->assignees->sole();
        $this->assertSame(self::ASSIGNEE['personal_id'], $assignee->personal_id);
        $this->assertSame('2026-10-15 09:02:22', $assignee->pivot->assigned_at->utc()->toDateTimeString());
        $this->assertNotNull(TaskAssignee::first()->uuid);

        $notes = $task->notes()->orderBy('created_at')->get();
        $this->assertSame(['המשימה נוצרה.', '', 'המשימה בחריגה.'], $notes->pluck('note')->all());
        $this->assertSame(TaskActorTypeEnum::SYSTEM, $notes[2]->actor_type);
        $this->assertNull($notes[2]->user_id, 'system notes have no author');

        $file = $notes[1]->files->sole();
        $this->assertSame(self::FILE, $file->uuid);
        $this->assertSame('17.jpg', $file->name);
        $this->assertSame('files/' . self::FILE . '.jpg', $file->path);
        $this->assertFalse(Storage::disk('minio')->exists($file->path), 'the attachment was not uploaded to import-files');

        $this->assertSame(
            [['key' => 'status', 'old_value' => 'in_progress', 'new_value' => 'done']],
            $task->histories()->orderByDesc('created_at')->first()->changes
        );
    }

    public function test_importing_the_same_file_twice_does_not_duplicate_anything(): void
    {
        $this->upload([$this->task()]);

        $this->getJson(self::URL)->assertOk();
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.created', 0)
            ->assertJsonPath('data.files.0.updated', 1);

        $this->assertSame(1, Task::count());
        $this->assertSame(1, TaskAssignee::count());
        $this->assertSame(3, TaskNote::count());
        $this->assertSame(1, File::count());
        $this->assertSame(2, TaskHistory::count());
        $this->assertSame(2, User::whereNotNull('personal_id')->count());
    }

    public function test_a_newer_export_of_the_task_replaces_its_details_and_assignees(): void
    {
        $this->upload([$this->task()]);
        $this->getJson(self::URL)->assertOk();

        $this->upload([$this->task([
            'status' => 'cancelled',
            'assignees' => [self::OTHER + ['assigned_at' => '2026-10-16 08:00:00', 'finished_at' => null]],
        ])]);
        $this->getJson(self::URL)->assertOk();

        $task = Task::where('uuid', self::TASK)->firstOrFail();
        $this->assertSame(TaskStatusEnum::CANCELLED, $task->status);
        $this->assertSame([self::OTHER['personal_id']], $task->assignees->pluck('personal_id')->all());
    }

    public function test_users_are_matched_by_personal_id_and_never_by_personal_number(): void
    {
        $appUser = User::create(['personal_number' => '7654321', 'full_name' => 'משתמש פורטל', 'personal_id' => self::CREATOR['personal_id']]);
        $samePersonalNumber = User::create(['personal_number' => self::ASSIGNEE['personal_id'], 'full_name' => 'משתמש אחר']);
        $this->upload([$this->task()]);

        $this->getJson(self::URL)->assertOk();

        $task = Task::where('uuid', self::TASK)->firstOrFail();
        $this->assertTrue($task->creator->is($appUser), 'an existing portal user with the same personal_id is reused');
        $this->assertSame('משתמש פורטל', $appUser->fresh()->full_name);
        $this->assertFalse($task->assignees->sole()->is($samePersonalNumber));
    }

    public function test_an_invalid_task_is_reported_and_the_others_are_still_imported(): void
    {
        $bad = $this->task(['uuid' => 'aaaaaaaa-0000-4000-8000-000000000002', 'status' => 'unknown']);
        $this->upload([$bad, $this->task()]);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.created', 1)
            ->assertJsonPath('data.files.0.failed', 1)
            ->assertJsonPath('data.files.0.errors.0.task', $bad['uuid']);

        $this->assertSame([self::TASK], Task::pluck('uuid')->all());
    }

    public function test_it_returns_404_when_there_is_no_json_file_to_import(): void
    {
        Storage::disk('minio')->put('import-tasks/readme.txt', 'not json');

        $this->getJson(self::URL)->assertNotFound();
        $this->assertSame(0, Task::count());
    }

    public function test_a_closed_task_is_shown_in_the_web_archive(): void
    {
        $history = $this->task()['history'];
        $history[] = [
            'uuid' => 'cccccccc-0000-4000-8000-000000000003',
            'actor_type' => 'user',
            'user' => self::CREATOR,
            'changes' => [
                ['key' => 'due_at', 'old_value' => '2026-10-21T00:00:00.000000Z', 'new_value' => '2026-10-29T00:00:00.000000Z'],
                ['key' => 'assignees', 'old_value' => [self::ASSIGNEE['uuid']], 'new_value' => [self::ASSIGNEE['uuid'], '44444444-4444-4444-8444-444444444444']],
                ['key' => 'note', 'old_value' => null, 'new_value' => 'הוזז יעד'],
            ],
            'created_at' => '2026-10-15 09:05:00',
        ];
        $this->upload([$this->task(['history' => $history])]);
        $this->getJson(self::URL)->assertOk();
        $this->getJson(self::URL)->assertOk();

        $this->actAsAdmin();

        $item = $this->getJson('/api/archive?type=task')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame(['app', 'task', 'closed', self::TASK, 'משימת בדיקה'], [$item['source'], $item['type'], $item['reason'], $item['original_uuid'], $item['title']]);
        $this->assertSame(self::CREATOR['full_name'], $item['performed_by']['full_name'], 'closed by the user who completed it');
        $this->assertSame('2026-10-15 09:20:19', Carbon::parse($item['archived_at'])->utc()->toDateTimeString());

        $payload = $item['payload'];
        $this->assertSame('done', $payload['status']);
        $this->assertSame(self::CREATOR['full_name'], $payload['creator']);
        $this->assertSame('2026-10-15 09:02:03', Carbon::parse($payload['opened_at'])->utc()->toDateTimeString());
        $this->assertSame([self::ASSIGNEE['full_name']], $payload['assignees']);

        $this->assertSame(['יוצר בדיקה', 'מבצע בדיקה', 'המערכת'], array_column($payload['chat'], 'who'));
        $this->assertSame('17.jpg', $payload['chat'][1]['attachments'][0]['name']);
        $this->assertFalse($payload['chat'][1]['attachments'][0]['imported'], 'the file itself was not imported yet');

        $this->assertSame(['המשימה נוצרה', 'תאריך יעד, מבצעים, הערה', 'סטטוס'], array_column($payload['history'], 'what'));
        $this->assertSame(
            'תאריך יעד: 21/10/2026 ← 29/10/2026 · מבצעים: מבצע בדיקה ← מבצע בדיקה, משתמש לא מוכר · הערה: הוזז יעד',
            $payload['history'][1]['detail']
        );
        $this->assertSame('סטטוס: בתהליך ← הושלם', $payload['history'][2]['detail']);
    }

    public function test_an_attachment_uploaded_after_the_json_is_stored_and_linked_on_the_next_import(): void
    {
        $disk = Storage::disk('minio');
        $disk->buildTemporaryUrlsUsing(fn ($path) => "https://minio.test/{$path}?signed");
        $this->upload([$this->task()]);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.created', 1)
            ->assertJsonPath('data.files.0.attachments', ['stored' => 0, 'missing' => ['17.jpg']]);

        $disk->put('import-files/' . strtoupper(self::FILE) . '.JPG', 'jpeg-bytes');
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.updated', 1)
            ->assertJsonPath('data.files.0.attachments', ['stored' => 1, 'missing' => []]);
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.attachments', ['stored' => 1, 'missing' => []]);

        $stored = 'files/' . self::FILE . '.jpg';
        $this->assertSame('jpeg-bytes', $disk->get($stored));
        $this->assertSame(1, File::count());

        $file = File::where('uuid', self::FILE)->sole();
        $this->assertSame($stored, $file->path);
        $this->assertSame('17.jpg', $file->name);
        $this->assertSame('bbbbbbbb-0000-4000-8000-000000000002', $file->fileable->uuid, 'linked to its chat message');

        $this->actAsAdmin();

        $attachment = $this->getJson('/api/archive?type=task')->assertOk()->json('data.0.payload.chat.1.attachments.0');
        $this->assertSame([
            'name' => '17.jpg',
            'url' => "https://minio.test/{$stored}?signed",
            'is_image' => true,
            'size' => null,
            'imported' => true,
        ], $attachment, 'a link to the stored file, without the internal path');
    }

    public function test_a_task_that_is_still_open_is_not_archived(): void
    {
        $this->upload([$this->task(['status' => 'in_progress', 'closed_at' => null])]);

        $this->getJson(self::URL)->assertOk();

        $this->assertSame(1, Task::count());
        $this->assertSame(0, ArchiveItem::count());
    }

    public function test_the_testing_endpoint_runs_without_login(): void
    {
        $this->upload([$this->task()]);

        $this->getJson(self::URL)->assertOk();
        $this->assertSame(1, Task::count());
    }

    /* ---------- the real archive endpoints (admins) ---------- */

    public function test_archive_import_without_a_file_imports_what_is_waiting_in_the_bucket(): void
    {
        $this->upload([$this->task()]);
        Storage::disk('minio')->put('import-files/' . self::FILE . '.jpg', 'jpeg-bytes');
        $this->actAsAdmin();

        $this->postJson('/api/archive/import')
            ->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.skipped', 0)
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.files.0.attachments', ['stored' => 1, 'missing' => []]);

        $this->postJson('/api/archive/import')
            ->assertOk()
            ->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.skipped', 1);

        $this->assertSame(1, Task::count());
        $this->assertSame(1, ArchiveItem::where('original_uuid', self::TASK)->count());
        $this->assertTrue(Storage::disk('minio')->exists('files/' . self::FILE . '.jpg'));
    }

    public function test_archive_import_returns_404_when_the_bucket_has_nothing_to_import(): void
    {
        $this->actAsAdmin();

        $this->postJson('/api/archive/import')->assertNotFound();
    }

    public function test_archive_import_accepts_the_app_export_as_an_upload(): void
    {
        $this->actAsAdmin();
        $export = UploadedFile::fake()->createWithContent(
            'tasks_2026-10-15_09-30-00.json',
            json_encode(['tasks' => [$this->task()]], JSON_UNESCAPED_UNICODE)
        );

        $this->post('/api/archive/import', ['file' => $export], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 1);

        $this->assertTrue(Storage::disk('minio')->exists('import-tasks/tasks_2026-10-15_09-30-00.json'), 'kept in the bucket like an uploaded export');
        $this->assertSame(1, Task::count());
        $this->assertSame(1, ArchiveItem::where('original_uuid', self::TASK)->count());
    }

    public function test_archive_files_links_a_file_named_by_its_uuid(): void
    {
        $this->upload([$this->task()]);
        $this->actAsAdmin();
        $this->postJson('/api/archive/import')
            ->assertOk()
            ->assertJsonPath('data.files.0.attachments.missing', ['17.jpg']);

        $attachment = fn () => UploadedFile::fake()->createWithContent(strtoupper(self::FILE) . '.jpg', 'jpeg-bytes');
        $this->post('/api/archive/files', ['files' => [$attachment()]], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.linked', 1);

        $stored = 'files/' . self::FILE . '.jpg';
        $this->assertSame('jpeg-bytes', Storage::disk('minio')->get($stored));
        $this->assertSame($stored, File::where('uuid', self::FILE)->sole()->path);
        $this->assertTrue(
            ArchiveItem::where('original_uuid', self::TASK)->sole()->payload['chat'][1]['attachments'][0]['stored'],
            'the archive entry now links to the file'
        );

        $this->post('/api/archive/files', ['files' => [$attachment()]], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 0)
            ->assertJsonPath('data.skipped', 1);
    }

    public function test_archive_import_is_for_admins_only(): void
    {
        $this->upload([$this->task()]);

        $this->postJson('/api/archive/import')->assertUnauthorized();

        $this->seed(RoleAndPermissionSeeder::class);
        $viewer = User::create(['personal_number' => '1000002', 'full_name' => 'viewer']);
        $viewer->assignRole(Role::ARCHIVE_VIEWER);
        Passport::actingAs($viewer);
        $this->postJson('/api/archive/import')->assertForbidden();

        $this->assertSame(0, Task::count());
    }

    /* ---------- scheduled import: command -> trait -> ArchiveService -> job ---------- */

    public function test_the_import_command_is_scheduled_every_two_minutes(): void
    {
        Artisan::call('schedule:list');

        $this->assertMatchesRegularExpression('#\*/2 \* \* \* \*\s+php artisan archive:import-tasks#', Artisan::output());
    }

    public function test_the_import_command_queues_one_import_at_a_time(): void
    {
        Queue::fake();

        $this->artisan('archive:import-tasks')->expectsOutputToContain('Tasks import queued.')->assertSuccessful();
        $this->artisan('archive:import-tasks')->assertSuccessful();

        Queue::assertPushed(ImportTasksFromBucketJob::class, 1);
    }

    public function test_the_import_command_imports_the_bucket_through_the_job(): void
    {
        $this->upload([$this->task()]);
        Storage::disk('minio')->put('import-files/' . self::FILE . '.jpg', 'jpeg-bytes');

        $this->artisan('archive:import-tasks')->assertSuccessful();

        $this->assertSame(1, Task::count());
        $this->assertTrue(Storage::disk('minio')->exists('files/' . self::FILE . '.jpg'));
        $importedAt = ArchiveItem::where('original_uuid', self::TASK)->sole()->imported_at;

        $this->travel(5)->minutes();
        $this->artisan('archive:import-tasks')->assertSuccessful();

        $this->assertSame(1, Task::count());
        $this->assertEquals($importedAt, ArchiveItem::where('original_uuid', self::TASK)->sole()->imported_at, 'an import that changes nothing leaves the entry as it is');
    }

    public function test_the_import_job_links_attachments_that_arrive_after_their_json(): void
    {
        $this->upload([$this->task()]);
        $this->artisan('archive:import-tasks')->assertSuccessful();

        Storage::disk('minio')->delete('import-tasks/tasks.json');
        Storage::disk('minio')->put('import-files/' . self::FILE . '.jpg', 'jpeg-bytes');
        $this->artisan('archive:import-tasks')->assertSuccessful();

        $this->assertSame('files/' . self::FILE . '.jpg', File::where('uuid', self::FILE)->sole()->path);
        $this->assertTrue(ArchiveItem::where('original_uuid', self::TASK)->sole()->payload['chat'][1]['attachments'][0]['stored']);
    }

    public function test_a_failed_import_is_thrown_so_the_queue_retries_it(): void
    {
        $this->mock(TaskImportService::class, fn ($mock) => $mock->shouldReceive('importFromBucket')->once()->andReturn(HttpStatusEnum::ERROR));

        $this->expectException(RuntimeException::class);
        (new ImportTasksFromBucketJob())->handle(app(TaskImportService::class));
    }
}
