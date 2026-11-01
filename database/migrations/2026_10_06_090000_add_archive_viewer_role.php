<?php

use App\Enums\Permission as EnumsPermission;
use App\Enums\Role as EnumsRole;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** Adds the archive viewer role (a regular user who can also view the tasks archive) to existing databases. */
    public function up(): void
    {
        $role = Role::firstOrCreate(
            ['name' => EnumsRole::ARCHIVE_VIEWER->value],
            ['display_name' => 'משתמש + ארכיון משימות']
        );
        $viewArchive = Permission::firstOrCreate(['name' => EnumsPermission::VIEW_TASKS_ARCHIVE->value]);
        $viewWebsite = Permission::firstOrCreate(['name' => EnumsPermission::VIEW_WEBSITE->value]);
        $role->givePermissionTo([$viewArchive, $viewWebsite]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', EnumsRole::ARCHIVE_VIEWER->value)->delete();
        Permission::where('name', EnumsPermission::VIEW_TASKS_ARCHIVE->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
