<?php

use App\Enums\Permission as EnumsPermission;
use App\Enums\Role as EnumsRole;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const ARCHIVE_VIEWERS = [
        ['personal_number' => '99815386', 'full_name' => 'דניאל יצחק קם'],
        ['personal_number' => '99801758', 'full_name' => 'לירן אסלן'],
    ];

    /** Makes the listed people archive viewers (created when missing); a failure is rethrown so the migration runs again. */
    public function up(): void
    {
        try {
            DB::transaction(function () {
                $this->ensureArchiveViewerRole();

                foreach (self::ARCHIVE_VIEWERS as $data) {
                    $this->makeArchiveViewer($data['personal_number'], $data['full_name']);
                }
            });
        } catch (\Throwable $e) {
            Log::error('set archive viewer users migration failed: ' . $e->getMessage());
            throw $e;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}

    private function ensureArchiveViewerRole(): void
    {
        $role = Role::firstOrCreate(
            ['name' => EnumsRole::ARCHIVE_VIEWER->value],
            ['display_name' => 'משתמש + ארכיון משימות']
        );

        $role->givePermissionTo([
            Permission::firstOrCreate(['name' => EnumsPermission::VIEW_WEBSITE->value]),
            Permission::firstOrCreate(['name' => EnumsPermission::VIEW_TASKS_ARCHIVE->value]),
        ]);
    }

    /** Creates the user when missing and leaves them with the archive viewer role only. */
    private function makeArchiveViewer(string $personalNumber, string $fullName): void
    {
        $user = User::where('personal_number', $personalNumber)->orderBy('id')->first()
            ?? new User(['personal_number' => $personalNumber]);

        if (!$user->exists || blank($user->full_name)) {
            $user->full_name = $fullName;
        }
        $user->is_deleted = false;
        $user->save();

        $user->syncPermissions([]);
        $user->syncRoles([EnumsRole::ARCHIVE_VIEWER->value]);
    }
};
