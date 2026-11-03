<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Services\UserService;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role as RoleModel;

class AddUserCommand extends Command
{
    protected $signature = 'addUser:db
        {--personalNumber= : Personal number, 7 or 8 digits}
        {--name= : Full name, in quotes when it has spaces}
        {--role= : Role id from the roles table (1 admin, 2 user, 3 archive_viewer)}';

    protected $description = 'Add a user to the users table (or update the existing one) and set their role and its permissions';

    public function handle(UserService $userService): int
    {
        $personalNumber = trim((string) $this->option('personalNumber'));
        $name = trim((string) $this->option('name'));

        if (preg_match('/^\d{7,8}$/', $personalNumber) !== 1) {
            $this->error('--personalNumber is required and must be 7 or 8 digits.');
            return self::FAILURE;
        }
        if ($name === '') {
            $this->error('--name is required.');
            return self::FAILURE;
        }
        $role = $this->resolveRole((string) $this->option('role'));
        if (is_null($role)) {
            $this->error('--role is required and must be one of: ' . RoleModel::orderBy('id')->get()->map(fn ($r) => "{$r->id}={$r->name}")->implode(', '));
            return self::FAILURE;
        }

        try {
            $user = $userService->setUserRole($personalNumber, $name, $role)->fresh();
        } catch (\Throwable $e) {
            $this->error('Could not add the user: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info("{$user->full_name} ({$user->personal_number}) is now {$role->value}.");
        $this->line('Permissions: ' . $user->getAllPermissions()->pluck('name')->implode(', '));
        return self::SUCCESS;
    }

    private function resolveRole(string $roleId): ?Role
    {
        $roleModel = ctype_digit($roleId) ? RoleModel::find((int) $roleId) : null;

        return $roleModel ? Role::tryFrom($roleModel->name) : null;
    }
}
