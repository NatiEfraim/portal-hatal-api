<?php

use App\Enums\Permission as EnumsPermission;
use App\Enums\Role as EnumsRole;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    // looked up by personal_number, so existing users are updated, never duplicated
    private const CORE_USERS = [
        ['personal_number' => '99804761', 'full_name' => 'רועי סחייק', 'role' => EnumsRole::ADMIN],
        ['personal_number' => '9810738', 'full_name' => 'נתנאל אפרים', 'role' => EnumsRole::ADMIN],
        ['personal_number' => '99815080', 'full_name' => 'ליאון לב', 'role' => EnumsRole::USER],
        ['personal_number' => '99815386', 'full_name' => 'דניאל יצחק קם', 'role' => EnumsRole::ADMIN],
    ];

    // only adds or updates, safe to run more than once
    public function up(): void
    {
        DB::transaction(function () {
            $admin = Role::firstOrCreate(['name' => EnumsRole::ADMIN->value], ['display_name' => 'מנהל מערכת']);
            $user = Role::firstOrCreate(['name' => EnumsRole::USER->value], ['display_name' => 'משתמש רגיל']);
            $archiveViewer = Role::firstOrCreate(['name' => EnumsRole::ARCHIVE_VIEWER->value], ['display_name' => 'משתמש + ארכיון משימות']);

            $manageUsers = Permission::firstOrCreate(['name' => EnumsPermission::MANAGE_USERS->value]);
            $viewWebsite = Permission::firstOrCreate(['name' => EnumsPermission::VIEW_WEBSITE->value]);
            $viewArchive = Permission::firstOrCreate(['name' => EnumsPermission::VIEW_TASKS_ARCHIVE->value]);

            $admin->givePermissionTo($manageUsers);
            $user->givePermissionTo($viewWebsite);
            $archiveViewer->givePermissionTo([$viewWebsite, $viewArchive]);

            foreach (self::CORE_USERS as $data) {
                $account = User::where('personal_number', $data['personal_number'])->orderBy('id')->first()
                    ?? new User(['personal_number' => $data['personal_number']]);

                if (!$account->exists || blank($account->full_name)) {
                    $account->full_name = $data['full_name'];
                }
                $account->is_deleted = false;
                $account->save();

                $account->syncRoles([$data['role']->value]);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
