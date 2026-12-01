<?php

namespace Database\Seeders;

use App\Enums\Permission as EnumsPermission;
use App\Enums\Role as EnumsRole;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RoleAndPermissionSeeder extends Seeder
{
    /** Safe to run after the migrations (which already create "view_website") and more than once. */
    public function run()
    {
        $adminRoleApi = Role::firstOrCreate(['name' => EnumsRole::ADMIN->value], ["display_name" => "מנהל מערכת"]);
        $userRoleApi = Role::firstOrCreate(['name' => EnumsRole::USER->value], ["display_name" => "משתמש רגיל"]);
        $archiveViewerRoleApi = Role::firstOrCreate(['name' => EnumsRole::ARCHIVE_VIEWER->value], ["display_name" => "משתמש + ארכיון משימות"]);

        $adminPermissionApi = Permission::firstOrCreate(['name' => EnumsPermission::MANAGE_USERS->value]);
        $userPermissionApi = Permission::firstOrCreate(['name' => EnumsPermission::VIEW_WEBSITE->value]);
        $archivePermissionApi = Permission::firstOrCreate(['name' => EnumsPermission::VIEW_TASKS_ARCHIVE->value]);

        $adminRoleApi->givePermissionTo($adminPermissionApi);
        $userRoleApi->givePermissionTo($userPermissionApi);
        $archiveViewerRoleApi->givePermissionTo([$userPermissionApi, $archivePermissionApi]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
