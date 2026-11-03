<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AddUserCommandTest extends TestCase
{
    use RefreshDatabase;

    private function roleId(string $name): int
    {
        return Role::where('name', $name)->value('id');
    }

    private function addUser(string $personalNumber, string $name, int|string $role)
    {
        return $this->artisan('addUser:db', ['--personalNumber' => $personalNumber, '--name' => $name, '--role' => $role]);
    }

    public function test_a_new_user_is_created_with_the_role_and_its_permissions(): void
    {
        $this->addUser('6331500', 'תומר שרייבר', $this->roleId('admin'))->assertExitCode(0);

        $user = User::where('personal_number', '6331500')->sole();
        $this->assertSame('תומר שרייבר', $user->full_name);
        $this->assertSame(['admin'], $user->getRoleNames()->all());
        $this->assertTrue($user->hasPermissionTo('manage_users'));
        $this->assertSame([], $user->getDirectPermissions()->pluck('name')->all());
        $this->assertFalse((bool) $user->is_deleted);
    }

    public function test_the_archive_viewer_role_brings_its_permissions(): void
    {
        $this->addUser('6331500', 'תומר שרייבר', $this->roleId('archive_viewer'))->assertExitCode(0);

        $user = User::where('personal_number', '6331500')->sole();
        $this->assertSame(['archive_viewer'], $user->getRoleNames()->all());
        $this->assertTrue($user->hasPermissionTo('view_website'));
        $this->assertTrue($user->hasPermissionTo('view_tasks_archive'));
    }

    public function test_an_existing_user_is_moved_to_the_new_role_and_restored(): void
    {
        $user = User::create(['personal_number' => '6331500', 'full_name' => 'שם קיים']);
        $user->assignRole('user');
        $user->givePermissionTo('view_website');
        $user->forceFill(['is_deleted' => true])->save();
        $other = User::create(['personal_number' => '1234567', 'full_name' => 'משתמש אחר']);
        $other->assignRole('user');

        $this->addUser('6331500', 'תומר שרייבר', $this->roleId('admin'))->assertExitCode(0);

        $user = $user->fresh();
        $this->assertSame(['admin'], $user->getRoleNames()->all());
        $this->assertSame([], $user->getDirectPermissions()->pluck('name')->all(), 'old direct permissions are removed');
        $this->assertTrue($user->hasPermissionTo('manage_users'));
        $this->assertSame('שם קיים', $user->full_name, 'existing name is kept');
        $this->assertFalse((bool) $user->is_deleted);
        $this->assertSame(['user'], $other->fresh()->getRoleNames()->all(), 'other users are untouched');
    }

    public function test_it_is_safe_to_run_twice(): void
    {
        $this->addUser('6331500', 'תומר שרייבר', $this->roleId('user'))->assertExitCode(0);
        $this->addUser('6331500', 'תומר שרייבר', $this->roleId('user'))->assertExitCode(0);

        $this->assertSame(1, User::where('personal_number', '6331500')->count());
        $this->assertSame(['user'], User::where('personal_number', '6331500')->sole()->getRoleNames()->all());
    }

    public function test_bad_input_fails_and_creates_nothing(): void
    {
        $before = User::count();
        $admin = $this->roleId('admin');

        $this->addUser('63315', 'תומר שרייבר', $admin)->assertExitCode(1);
        $this->addUser('abc1234', 'תומר שרייבר', $admin)->assertExitCode(1);
        $this->addUser('6331500', '', $admin)->assertExitCode(1);
        $this->addUser('6331500', 'תומר שרייבר', 999)->assertExitCode(1);
        $this->addUser('6331500', 'תומר שרייבר', 'admin')->assertExitCode(1);

        $this->assertSame($before, User::count());
    }
}
