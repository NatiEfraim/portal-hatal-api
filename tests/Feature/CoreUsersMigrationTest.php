<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CoreUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_10_09_090000_sync_roles_permissions_and_core_users.php';

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    /** RefreshDatabase already ran this migration; start again from the version 1 layout. */
    private function seedVersion1(): void
    {
        DB::table('model_has_roles')->delete();
        DB::table('users')->delete();
        DB::table('role_has_permissions')->delete();
        DB::table('roles')->delete();
        DB::table('permissions')->delete();

        $admin = Role::create(['name' => 'admin', 'display_name' => 'מנהל מערכת (ישן)']);
        $user = Role::create(['name' => 'user', 'display_name' => 'משתמש רגיל']);
        $admin->givePermissionTo(Permission::create(['name' => 'manage_users']));
        $user->givePermissionTo(Permission::create(['name' => 'view_website']));
    }

    private function makeUser(string $number, string $name, string $role, bool $deleted = false): User
    {
        $user = User::create(['personal_number' => $number, 'full_name' => $name]);
        $user->forceFill(['is_deleted' => $deleted])->save();
        $user->assignRole($role);
        return $user;
    }

    public function test_it_completes_a_version_1_database_without_touching_other_data(): void
    {
        $this->seedVersion1();
        $oldAdmin = $this->makeUser('99804761', 'שם ישן', 'admin');
        $demoted = $this->makeUser('9810738', 'נתנאל אפרים', 'user');
        $deleted = $this->makeUser('99815386', 'דניאל יצחק קם', 'user', deleted: true);
        $other = $this->makeUser('1234567', 'מנהל אחר', 'admin');

        $this->runMigration();

        $this->assertSame(1, Role::where('name', 'admin')->count());
        $this->assertSame('מנהל מערכת (ישן)', Role::findByName('admin')->display_name, 'existing display name is kept');
        $this->assertTrue(Role::findByName('archive_viewer')->hasPermissionTo('view_tasks_archive'));
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('manage_users'));

        $this->assertSame(['admin'], $oldAdmin->fresh()->getRoleNames()->all());
        $this->assertSame('שם ישן', $oldAdmin->fresh()->full_name, 'existing name is kept');
        $this->assertSame(['admin'], $demoted->fresh()->getRoleNames()->all());
        $this->assertSame(['admin'], $deleted->fresh()->getRoleNames()->all());
        $this->assertFalse((bool) $deleted->fresh()->is_deleted, 'a deleted core user is restored');

        $leon = User::where('personal_number', '99815080')->first();
        $this->assertNotNull($leon, 'a missing core user is created');
        $this->assertSame('ליאון לב', $leon->full_name);
        $this->assertSame(['user'], $leon->getRoleNames()->all());

        $this->assertSame(['admin'], $other->fresh()->getRoleNames()->all(), 'other users are untouched');
        $this->assertSame(5, User::count());
    }

    public function test_it_is_safe_to_run_twice_and_on_an_empty_database(): void
    {
        $this->runMigration();
        $this->runMigration();

        $this->assertSame(4, User::whereIn('personal_number', ['99804761', '9810738', '99815080', '99815386'])->count());
        $this->assertSame(3, Role::count());
        $this->assertSame(3, Permission::count());
        $this->assertSame(['admin'], User::where('personal_number', '99804761')->first()->getRoleNames()->all());
    }
}
