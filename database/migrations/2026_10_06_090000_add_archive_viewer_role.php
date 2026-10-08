<?php

use App\Enums\Permission as EnumsPermission;
use App\Enums\Role as EnumsRole;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Third role: a regular user that can also view the tasks archive.
     * Created here (and not only in the seeder) so existing databases get it with `php artisan migrate`.
     */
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
