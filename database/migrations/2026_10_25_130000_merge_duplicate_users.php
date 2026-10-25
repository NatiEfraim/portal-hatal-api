<?php

use App\Enums\Role as EnumsRole;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    // A person has more than one row in users when the portal account (personal_number) and the account the
    // tasks import created from the app (personal_id) were never joined. One entry per such person:
    // personal_numbers[0] is the number that is kept, the other numbers belong to the same person.
    // $role is the lowest role the person gets; a higher role they already have in one of the rows is kept.
    private const PEOPLE = [
        ['personal_numbers' => ['99810738', '9810738'], 'personal_id' => '315552810', 'full_name' => 'נתנאל רפאל אפרים', 'role' => EnumsRole::ADMIN],
        ['personal_numbers' => ['99804761'], 'personal_id' => '206094468', 'full_name' => 'רועי סחייק', 'role' => null],
        ['personal_numbers' => ['99815080'], 'personal_id' => '325639797', 'full_name' => 'ליאון לב', 'role' => null],
    ];

    // table => columns that hold a users.id; the rows of a removed account move to the kept account
    private const REFERENCES = [
        'tasks' => ['created_by'],
        'task_notes' => ['user_id'],
        'task_histories' => ['user_id'],
        'task_due_date_requests' => ['requested_by', 'reviewed_by'],
        'oauth_access_tokens' => ['user_id'],
        'oauth_auth_codes' => ['user_id'],
        'oauth_device_codes' => ['user_id'],
        'sessions' => ['user_id'],
    ];

    // table => column that, together with user_id, is unique: when both accounts have the row, the kept account's wins
    private const UNIQUE_PER_USER = [
        'task_assignees' => 'task_id',
        'task_managers' => 'task_id',
        'task_note_reads' => 'task_note_id',
    ];

    // highest role first, like UserService::findForLogin
    private const ROLE_PRIORITY = ['admin', 'archive_viewer', 'user'];

    public function up(): void
    {
        try {
            DB::transaction(function () {
                foreach (self::PEOPLE as $person) {
                    $this->mergePerson($person);
                }
                $this->mergeSameNumber();
            });
        } catch (\Throwable $e) {
            Log::error('merge duplicate users migration failed: ' . $e->getMessage());
            // rethrown so the migration is not marked as done and runs again on the next migrate
            throw $e;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}

    private function mergePerson(array $person): void
    {
        [$number] = $person['personal_numbers'];

        $accounts = User::whereIn('personal_number', $person['personal_numbers'])
            ->orWhere('personal_id', $person['personal_id'])
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            // a person with a minimum role is created when missing; the others are only tidied up
            if ($person['role']) {
                $user = User::create(['personal_number' => $number, 'personal_id' => $person['personal_id'], 'full_name' => $person['full_name']]);
                $user->assignRole($person['role']->value);
            }
            return;
        }

        $kept = $accounts->firstWhere('personal_number', $number)
            ?? $accounts->first(fn (User $user) => filled($user->personal_number))
            ?? $accounts->first();

        $this->merge($kept, $accounts, $person['role'], $number, $person['personal_id'], $person['full_name']);
    }

    // rows that share a personal_number are the same person, unless they carry different personal_ids
    private function mergeSameNumber(): void
    {
        $numbers = User::whereNotNull('personal_number')
            ->where('personal_number', '!=', '')
            ->groupBy('personal_number')
            ->havingRaw('count(*) > 1')
            ->pluck('personal_number');

        foreach ($numbers as $number) {
            $accounts = User::where('personal_number', $number)->orderBy('id')->get();
            $personalIds = $accounts->pluck('personal_id')->filter()->unique();

            if ($personalIds->count() > 1) {
                Log::warning("merge duplicate users: personal_number {$number} belongs to different personal_ids, left as is");
                continue;
            }

            $kept = $accounts->first(fn (User $user) => filled($user->personal_id)) ?? $accounts->first();
            $this->merge($kept, $accounts, null, $number, $personalIds->first(), null);
        }
    }

    // joins the accounts into $kept: everything the removed accounts own moves to it, then they are deleted
    private function merge(User $kept, Collection $accounts, ?EnumsRole $minimumRole, string $number, ?string $personalId, ?string $fullName): void
    {
        $removed = $accounts->reject(fn (User $user) => $user->is($kept));

        $role = $this->highestRole($accounts, $minimumRole);
        // admins added in the app also get manage_users directly, so no account loses a permission it had
        $permissions = $accounts->flatMap(fn (User $user) => $user->getDirectPermissions()->pluck('name'))->unique()->values()->all();
        $name = collect([$kept->full_name, ...$accounts->pluck('full_name')->all(), $fullName])->first(fn ($value) => filled($value));

        foreach ($removed as $user) {
            $this->moveOwnedRows($user->id, $kept->id);
        }

        $removedIds = $removed->pluck('id')->all();
        DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $removedIds)->delete();
        DB::table('model_has_permissions')->where('model_type', User::class)->whereIn('model_id', $removedIds)->delete();
        // before the kept account takes the personal_id, which is unique
        DB::table('users')->whereIn('id', $removedIds)->delete();

        $kept->personal_number = $number;
        $kept->personal_id = $personalId ?? $kept->personal_id;
        $kept->full_name = $name;
        $kept->is_deleted = false;
        $kept->save();

        if ($role) {
            $kept->syncRoles([$role]);
        }
        $kept->syncPermissions($permissions);
    }

    private function highestRole(Collection $accounts, ?EnumsRole $minimumRole): ?string
    {
        $roles = $accounts->flatMap(fn (User $user) => $user->getRoleNames())->push($minimumRole?->value)->filter();

        return collect(self::ROLE_PRIORITY)->first(fn (string $role) => $roles->contains($role));
    }

    private function moveOwnedRows(int $from, int $to): void
    {
        foreach (self::UNIQUE_PER_USER as $table => $key) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            // read first: MySQL does not allow a subquery on the table that is being deleted from
            $alreadyThere = DB::table($table)->where('user_id', $to)->pluck($key)->all();
            DB::table($table)->where('user_id', $from)->whereIn($key, $alreadyThere)->delete();
            DB::table($table)->where('user_id', $from)->update(['user_id' => $to]);
        }

        foreach (self::REFERENCES as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    DB::table($table)->where($column, $from)->update([$column => $to]);
                }
            }
        }

        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', $from)
                ->update(['tokenable_id' => $to]);
        }
    }
};
