<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchiveViewerUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_10_19_090000_set_archive_viewer_users.php';

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    public function test_the_users_are_left_with_the_archive_viewer_role_only(): void
    {
        // RefreshDatabase already ran this migration; start again from the state before it
        $daniel = User::where('personal_number', '99815386')->firstOrFail();
        $daniel->syncRoles(['admin']);
        $daniel->givePermissionTo('manage_users');
        $daniel->forceFill(['is_deleted' => true])->save();
        User::where('personal_number', '99801758')->delete();
        $other = User::create(['personal_number' => '1234567', 'full_name' => 'מנהל אחר']);
        $other->assignRole('admin');

        $this->runMigration();

        $daniel = $daniel->fresh();
        $this->assertSame(['archive_viewer'], $daniel->getRoleNames()->all());
        $this->assertSame([], $daniel->getDirectPermissions()->pluck('name')->all(), 'old direct permissions are removed');
        $this->assertEqualsCanonicalizing(['view_website', 'view_tasks_archive'], $daniel->getAllPermissions()->pluck('name')->all());
        $this->assertFalse((bool) $daniel->is_deleted);
        $this->assertSame('דניאל יצחק קם', $daniel->full_name);

        $liran = User::where('personal_number', '99801758')->sole();
        $this->assertSame('לירן אסלן', $liran->full_name, 'a missing user is created');
        $this->assertSame(['archive_viewer'], $liran->getRoleNames()->all());

        $this->assertSame(['admin'], $other->fresh()->getRoleNames()->all(), 'other users are untouched');
    }

    public function test_it_is_safe_to_run_twice(): void
    {
        $this->runMigration();
        $this->runMigration();

        $this->assertSame(1, User::where('personal_number', '99815386')->count());
        $this->assertSame(1, User::where('personal_number', '99801758')->count());
        $this->assertSame(['archive_viewer'], User::where('personal_number', '99801758')->sole()->getRoleNames()->all());
    }
}
