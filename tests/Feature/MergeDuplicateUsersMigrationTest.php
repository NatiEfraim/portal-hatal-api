<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\TaskHistory;
use App\Models\TaskManager;
use App\Models\TaskNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MergeDuplicateUsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_10_25_130000_merge_duplicate_users.php';

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    // RefreshDatabase already ran every migration; the tests start again from how DEV looked before this one
    private function removeMigratedPeople(): void
    {
        foreach (User::whereIn('personal_number', ['99810738', '9810738', '99804761', '99815080'])->get() as $user) {
            $user->syncRoles([]);
            $user->syncPermissions([]);
            $user->delete();
        }
    }

    private function person(string $name, ?string $number, ?string $personalId, ?string $role = null, array $permissions = []): User
    {
        $user = User::create(['personal_number' => $number, 'personal_id' => $personalId, 'full_name' => $name]);
        if ($role) {
            $user->assignRole($role);
        }
        if ($permissions) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    private function task(string $uuid, User $creator): Task
    {
        return Task::create(['uuid' => $uuid, 'title' => 'משימה', 'description' => 'תיאור', 'due_at' => now(), 'status' => 'in_progress', 'created_by' => $creator->id]);
    }

    private function note(Task $task, User $user): TaskNote
    {
        return TaskNote::create(['task_id' => $task->id, 'user_id' => $user->id, 'note' => 'הערה', 'actor_type' => 'user']);
    }

    private function assign(Task $task, User ...$users): void
    {
        foreach ($users as $user) {
            $task->assignees()->attach($user->id, ['assigned_at' => now()]);
        }
    }

    public function test_the_three_accounts_of_netanel_become_one_admin_and_everything_they_own_moves_to_it(): void
    {
        $this->removeMigratedPeople();
        $portal = $this->person('נתנאל רפאל אפרים', '99810738', null, 'user', ['view_website']);
        $core = $this->person('נתנאל אפרים', '9810738', null, 'admin');
        $app = $this->person('נתנאל רפאל אפרים', null, '315552810');
        $other = $this->person('נעמה שטרן', null, '215086091');

        $task = $this->task('aaaaaaaa-0000-4000-8000-000000000001', $app);
        $note = $this->note($task, $app);
        TaskHistory::create(['task_id' => $task->id, 'user_id' => $app->id, 'actor_type' => 'user', 'changes' => []]);
        $this->assign($task, $app, $portal, $other);
        $task->managers()->attach([$app->id, $portal->id]);
        $this->note($task, $other);
        DB::table('oauth_access_tokens')->insert([
            'id' => str_repeat('a', 80), 'user_id' => $core->id, 'client_id' => '01a15e0e-14d8-705c-94d9-55dce65ba40c',
            'name' => 'PortalHatalToken', 'scopes' => '[]', 'revoked' => false, 'expires_at' => now()->addYear(),
        ]);

        $this->runMigration();

        $netanel = User::where('personal_id', '315552810')->sole();
        $this->assertSame($portal->id, $netanel->id, 'the portal account is the one kept');
        $this->assertSame('99810738', $netanel->personal_number);
        $this->assertSame('נתנאל רפאל אפרים', $netanel->full_name);
        $this->assertSame(['admin'], $netanel->getRoleNames()->all());
        $this->assertSame(['view_website'], $netanel->getDirectPermissions()->pluck('name')->all(), 'no permission is lost');
        $this->assertSame(1, User::whereIn('id', [$portal->id, $core->id, $app->id])->count());
        $this->assertSame(0, User::where('personal_number', '9810738')->count());
        $this->assertSame(0, DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', [$core->id, $app->id])->count());

        $this->assertSame($netanel->id, $task->fresh()->created_by);
        $this->assertSame($netanel->id, $note->fresh()->user_id);
        $this->assertSame($netanel->id, TaskHistory::sole()->user_id);
        $this->assertSame($netanel->id, DB::table('oauth_access_tokens')->value('user_id'));

        $this->assertSame(2, TaskAssignee::count(), 'the account that was assigned twice is assigned once');
        $this->assertEqualsCanonicalizing([$netanel->id, $other->id], TaskAssignee::pluck('user_id')->all());
        $this->assertSame([$netanel->id], TaskManager::pluck('user_id')->all());

        $this->assertSame($other->id, User::where('personal_id', '215086091')->sole()->id, 'other people are untouched');
        $this->assertSame($other->id, $this->note($task, $other)->user_id);
    }

    public function test_roi_and_leon_each_get_one_row_with_both_numbers_and_keep_their_role(): void
    {
        $this->removeMigratedPeople();
        $roi = $this->person('רועי סחייק', '99804761', null, 'admin');
        $roiApp = $this->person('רועי סחייק', null, '206094468');
        $leon = $this->person('ליאון לב', '99815080', null, 'admin', ['manage_users']);
        $leonApp = $this->person('ליאון לב', null, '325639797');

        $task = $this->task('aaaaaaaa-0000-4000-8000-000000000002', $roiApp);
        $this->assign($task, $roiApp, $leonApp);
        $note = $this->note($task, $leonApp);

        $this->runMigration();

        $this->assertSame(1, User::where('full_name', 'רועי סחייק')->count());
        $roi = User::where('personal_number', '99804761')->sole();
        $this->assertSame('206094468', $roi->personal_id);
        $this->assertSame(['admin'], $roi->getRoleNames()->all());

        $this->assertSame(1, User::where('full_name', 'ליאון לב')->count());
        $leon = User::where('personal_number', '99815080')->sole();
        $this->assertSame('325639797', $leon->personal_id);
        $this->assertSame(['admin'], $leon->getRoleNames()->all());
        $this->assertSame(['manage_users'], $leon->getDirectPermissions()->pluck('name')->all());

        $this->assertSame($roi->id, $task->fresh()->created_by);
        $this->assertEqualsCanonicalizing([$roi->id, $leon->id], TaskAssignee::pluck('user_id')->all());
        $this->assertSame($leon->id, $note->fresh()->user_id);
    }

    public function test_a_regular_user_is_not_promoted(): void
    {
        $this->removeMigratedPeople();
        $this->person('ליאון לב', '99815080', null, 'user', ['view_website']);
        $this->person('ליאון לב', null, '325639797');

        $this->runMigration();

        $leon = User::where('personal_id', '325639797')->sole();
        $this->assertSame(['user'], $leon->getRoleNames()->all());
        $this->assertSame(['view_website'], $leon->getDirectPermissions()->pluck('name')->all());
    }

    public function test_on_a_database_built_by_the_migrations_netanel_is_the_admin_99810738(): void
    {
        $netanel = User::where('personal_id', '315552810')->sole();

        $this->assertSame('99810738', $netanel->personal_number);
        $this->assertSame(['admin'], $netanel->getRoleNames()->all());
        $this->assertSame(0, User::where('personal_number', '9810738')->count(), 'the 7-digit core user was turned into the real account');
        $this->assertSame('206094468', User::where('personal_number', '99804761')->sole()->personal_id);
    }

    public function test_it_is_safe_to_run_twice(): void
    {
        $this->removeMigratedPeople();
        $this->person('נתנאל רפאל אפרים', '99810738', null, 'user');
        $this->person('נתנאל רפאל אפרים', null, '315552810');

        $this->runMigration();
        $count = User::count();
        $this->runMigration();

        $this->assertSame($count, User::count());
        $this->assertSame(['admin'], User::where('personal_id', '315552810')->sole()->getRoleNames()->all());
    }

    public function test_any_other_rows_with_the_same_personal_number_are_merged_unless_they_are_different_people(): void
    {
        $this->person('אדם', '1234567', null, 'user');
        $this->person('אדם', '1234567', '111111118');
        $this->person('אחת', '7654321', '222222226');
        $this->person('אחר', '7654321', '333333334');

        $this->runMigration();

        $this->assertSame('111111118', User::where('personal_number', '1234567')->sole()->personal_id);
        $this->assertSame(2, User::where('personal_number', '7654321')->count(), 'two different personal_ids are not guessed to be one person');
    }
}
