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
    private const ADMINS = [
        ['personal_number' => '99802210', 'personal_id' => '057723439', 'full_name' => 'משה כרמל'],
    ];

    /** Makes the listed people admins (created when missing); a failure is rethrown so the migration runs again. */
    public function up(): void
    {
        try {
            DB::transaction(function () {
                $this->ensureAdminRole();

                foreach (self::ADMINS as $data) {
                    $this->makeAdmin($data['personal_number'], $data['personal_id'], $data['full_name']);
                }
            });
        } catch (\Throwable $e) {
            Log::error('set admin users migration failed: ' . $e->getMessage());
            throw $e;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}

    private function ensureAdminRole(): void
    {
        $role = Role::firstOrCreate(
            ['name' => EnumsRole::ADMIN->value],
            ['display_name' => 'מנהל מערכת']
        );

        $role->givePermissionTo(Permission::firstOrCreate(['name' => EnumsPermission::MANAGE_USERS->value]));
    }

    /** Completes the account the tasks import created by personal_id (or creates it) and leaves it with the admin role only. */
    private function makeAdmin(string $personalNumber, string $personalId, string $fullName): void
    {
        $user = User::where('personal_id', $personalId)->first()
            ?? User::where('personal_number', $personalNumber)->orderBy('id')->first()
            ?? new User();

        $user->personal_number = $personalNumber;
        $user->personal_id = $personalId;
        if (blank($user->full_name)) {
            $user->full_name = $fullName;
        }
        $user->is_deleted = false;
        $user->save();

        $user->syncPermissions([]);
        $user->syncRoles([EnumsRole::ADMIN->value]);
    }
};
