<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_10_20_090000_set_admin_users.php';

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    private function moshe(): User
    {
        return User::where('personal_number', '99802210')->sole();
    }

    public function test_a_missing_user_is_created_as_admin(): void
    {
        // RefreshDatabase already ran this migration; start again from the state before it
        User::where('personal_number', '99802210')->delete();

        $this->runMigration();

        $moshe = $this->moshe();
        $this->assertSame('משה כרמל', $moshe->full_name);
        $this->assertSame('057723439', $moshe->personal_id, 'the leading zero is kept');
        $this->assertSame(['admin'], $moshe->getRoleNames()->all());
        $this->assertTrue($moshe->hasPermissionTo('manage_users'));
        $this->assertSame(
            User::where('personal_number', '99810738')->sole()->getRoleNames()->all(),
            $moshe->getRoleNames()->all(),
            'the same role as נתנאל אפרים'
        );
    }

    public function test_the_user_from_the_tasks_import_is_completed_instead_of_duplicated(): void
    {
        User::where('personal_number', '99802210')->delete();
        $imported = User::create(['personal_id' => '057723439', 'full_name' => 'משה כרמל']);

        $this->runMigration();

        $this->assertSame(1, User::where('personal_id', '057723439')->count());
        $this->assertSame($imported->id, $this->moshe()->id);
        $this->assertSame(['admin'], $this->moshe()->getRoleNames()->all());
    }

    public function test_a_portal_user_is_promoted_and_restored(): void
    {
        User::where('personal_number', '99802210')->delete();
        $user = User::create(['personal_number' => '99802210', 'full_name' => 'שם קיים']);
        $user->assignRole('user');
        $user->givePermissionTo('view_website');
        $user->forceFill(['is_deleted' => true])->save();
        $other = User::create(['personal_number' => '1234567', 'full_name' => 'משתמש אחר']);
        $other->assignRole('user');

        $this->runMigration();

        $moshe = $user->fresh();
        $this->assertSame(['admin'], $moshe->getRoleNames()->all());
        $this->assertSame([], $moshe->getDirectPermissions()->pluck('name')->all(), 'old direct permissions are removed');
        $this->assertSame('057723439', $moshe->personal_id);
        $this->assertSame('שם קיים', $moshe->full_name, 'existing name is kept');
        $this->assertFalse((bool) $moshe->is_deleted);
        $this->assertSame(['user'], $other->fresh()->getRoleNames()->all(), 'other users are untouched');
    }

    public function test_it_is_safe_to_run_twice(): void
    {
        $this->runMigration();
        $this->runMigration();

        $this->assertSame(1, User::where('personal_number', '99802210')->count());
        $this->assertSame(['admin'], $this->moshe()->getRoleNames()->all());
    }
}
