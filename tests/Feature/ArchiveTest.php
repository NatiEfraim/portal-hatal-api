<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ArchiveItem;
use App\Models\Image;
use App\Models\User;
use App\Models\Website;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.storage_service' => 'minio']);
        Storage::fake('minio');
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function userWithRole(Role $role): User
    {
        static $n = 1000000;
        $user = User::create(['personal_number' => (string) $n++, 'full_name' => $role->value]);
        $user->assignRole($role);
        return $user;
    }

    private function actAs(Role $role): User
    {
        $user = $this->userWithRole($role);
        Passport::actingAs($user);
        return $user;
    }

    private function item(string $type, string $reason = 'closed'): ArchiveItem
    {
        return ArchiveItem::create([
            'source' => 'app',
            'type' => $type,
            'reason' => $reason,
            'title' => "item $type",
        ]);
    }

    public function test_roles_and_permissions_are_seeded_and_seeding_twice_is_safe(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        foreach (Role::cases() as $role) {
            $this->assertDatabaseHas('roles', ['name' => $role->value]);
        }
        $viewer = \Spatie\Permission\Models\Role::findByName('archive_viewer', 'api');
        $this->assertTrue($viewer->hasPermissionTo('view_tasks_archive'));
        $this->assertTrue($viewer->hasPermissionTo('view_website'));
    }

    public function test_guests_cannot_read_the_archive(): void
    {
        $this->getJson('/api/archive')->assertUnauthorized();
    }

    public function test_regular_user_is_forbidden(): void
    {
        $this->actAs(Role::USER);
        $this->getJson('/api/archive')->assertForbidden();
    }

    public function test_archive_viewer_sees_tasks_only_and_cannot_import(): void
    {
        $task = $this->item('task');
        $post = $this->item('post');
        $this->actAs(Role::ARCHIVE_VIEWER);

        $response = $this->getJson('/api/archive')->assertOk();
        $this->assertSame([$task->uuid], collect($response->json('data'))->pluck('uuid')->all());

        $this->getJson("/api/archive/{$task->uuid}")->assertOk();
        $this->getJson("/api/archive/{$post->uuid}")->assertNotFound();

        $file = UploadedFile::fake()->createWithContent('a.json', '[]');
        $this->postJson('/api/archive/import', ['file' => $file])->assertForbidden();
    }

    public function test_admin_sees_everything(): void
    {
        $this->item('task');
        $this->item('post');
        $this->actAs(Role::ADMIN);

        $this->getJson('/api/archive')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_admin_imports_an_archive_items_file_and_a_second_import_is_skipped(): void
    {
        $this->actAs(Role::ADMIN);
        $items = [
            ['type' => 'task', 'reason' => 'closed', 'original_uuid' => 'example-task-1', 'title' => 'משימה לדוגמה',
                'payload' => ['status' => 'done', 'creator' => 'יוצר', 'chat' => [], 'history' => []]],
            ['type' => 'post', 'reason' => 'deleted', 'original_uuid' => 'example-post-1', 'title' => 'כתבה לדוגמה',
                'payload' => ['content' => '<p>תוכן</p>']],
        ];
        $total = count($items);

        $upload = fn () => $this->postJson('/api/archive/import', [
            'file' => UploadedFile::fake()->createWithContent('archive.json', json_encode($items, JSON_UNESCAPED_UNICODE)),
        ]);

        $upload()->assertOk()->assertJsonPath('data.imported', $total)->assertJsonPath('data.errors', []);
        $upload()->assertOk()->assertJsonPath('data.imported', 0)->assertJsonPath('data.skipped', $total);
    }

    public function test_admin_imports_chat_files_to_the_storage_disk(): void
    {
        $this->actAs(Role::ADMIN);

        $this->postJson('/api/archive/files', [
            'files' => [UploadedFile::fake()->image('task-1_board.png')],
        ])->assertOk()->assertJsonPath('data.imported', 1);

        $this->assertDatabaseHas('archive_files', ['original_name' => 'task-1_board.png']);
        $this->assertCount(1, Storage::disk('minio')->allFiles('archive/files'));
    }

    public function test_deleting_a_website_keeps_a_copy_in_the_archive(): void
    {
        $this->actAs(Role::ADMIN);
        Storage::disk('minio')->put('public/site.png', 'img');
        $image = Image::create(['image_name' => 'site.png', 'image_path' => 'public/site.png', 'image_type' => 'image/png']);
        $website = Website::create([
            'name' => 'Class', 'description' => 'desc', 'link' => 'https://example.com',
            'image_id' => $image->id, 'position' => 0,
        ]);

        $this->deleteJson('/api/websites', [$website->uuid])->assertOk();

        $this->assertDatabaseMissing('websites', ['uuid' => $website->uuid]);
        $item = ArchiveItem::where('type', 'website')->firstOrFail();
        $this->assertSame($website->uuid, $item->original_uuid);
        Storage::disk('minio')->assertExists($item->payload['archived_image_path']);
    }

    public function test_admin_manages_archive_viewers(): void
    {
        $this->actAs(Role::ADMIN);
        $viewersBefore = count($this->getJson('/api/users/archive-viewers')->json('data'));

        $this->postJson('/api/users/archive-viewers', [
            ['personal_number' => '7654321', 'full_name' => 'Viewer One'],
        ])->assertCreated();

        $viewer = User::where('personal_number', '7654321')->firstOrFail();
        $this->assertTrue($viewer->hasRole(Role::ARCHIVE_VIEWER));
        $this->assertTrue($viewer->hasPermissionTo('view_tasks_archive'));

        $this->getJson('/api/users/archive-viewers')
            ->assertOk()
            ->assertJsonCount($viewersBefore + 1, 'data')
            ->assertJsonFragment(['personal_number' => '7654321']);

        $this->deleteJson('/api/users/archive-viewers', [$viewer->uuid])->assertOk();
        $viewer->refresh();
        $this->assertTrue($viewer->hasRole(Role::USER));
        $this->assertFalse($viewer->hasRole(Role::ARCHIVE_VIEWER));
    }

    public function test_removing_admins_leaves_archive_viewers_untouched_and_demotes_admins(): void
    {
        $this->actAs(Role::ADMIN);
        $viewer = $this->userWithRole(Role::ARCHIVE_VIEWER);
        $otherAdmin = $this->userWithRole(Role::ADMIN);

        $this->deleteJson('/api/users/admins', [$viewer->uuid, $otherAdmin->uuid])->assertOk();

        $viewer->refresh();
        $this->assertTrue($viewer->hasRole(Role::ARCHIVE_VIEWER));
        $this->assertFalse($viewer->hasRole(Role::USER));
        $otherAdmin->refresh();
        $this->assertTrue($otherAdmin->hasRole(Role::USER));
        $this->assertFalse($otherAdmin->hasRole(Role::ADMIN));
        $this->assertSame(1, ArchiveItem::where('type', 'admin')->count());
    }

    public function test_an_admin_cannot_remove_themselves(): void
    {
        $admin = $this->actAs(Role::ADMIN);
        $this->deleteJson('/api/users/admins', [$admin->uuid])->assertForbidden();
        $this->assertTrue($admin->refresh()->hasRole(Role::ADMIN));
    }

    public function test_regular_user_cannot_manage_archive_viewers(): void
    {
        $this->actAs(Role::USER);
        $this->getJson('/api/users/archive-viewers')->assertForbidden();
    }
}
