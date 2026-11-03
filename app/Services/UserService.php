<?php

namespace App\Services;

use App\Enums\AdfsColumnsEnum;
use App\Enums\HttpStatusEnum;
use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Resources\UserResource;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

class UserService
{
    public function __construct(private ArchiveService $ArchiveService) {}

    public function getLoggedUser()
    {
        try {
            $user = Auth::user();
            return new UserResource($user);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
    public function getAdmins()
    {
        try {
            $admins = User::select(['uuid', 'personal_number', 'full_name'])->where('is_deleted', false)
                ->whereHas('roles', function ($query) {
                    $query->where('name', 'admin');
                })
                ->get();
            return $admins;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
    public function addAdmin(Request $request)
    {
        try {
            $users = $request->all();
            if (count($users) === 0) {
                return HttpStatusEnum::NOT_FOUND;
            }
            foreach ($users as $user) {
                $userData = User::where('personal_number', $user['personal_number'])->first();
                if (!is_null($userData)) {
                    if ($userData->hasRole(Role::ADMIN)) {
                        continue;
                    }
                    if ($userData->hasRole(Role::USER)) {
                        $userData->removeRole(Role::USER);
                        $userData->revokePermissionTo(Permission::VIEW_WEBSITE);
                    }
                    if ($userData->hasRole(Role::ARCHIVE_VIEWER)) {
                        $userData->removeRole(Role::ARCHIVE_VIEWER);
                    }
                    $userData->assignRole(Role::ADMIN);
                    $userData->givePermissionTo(Permission::MANAGE_USERS);
                } else {
                    $createdUser = User::create(["personal_number" => $user['personal_number'], "full_name" => $user['full_name']]);
                    $createdUser->assignRole(Role::ADMIN);
                    $createdUser->givePermissionTo(Permission::MANAGE_USERS);
                }
            }
            return Response::HTTP_CREATED;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
    public function deleteAdmin($uuids)
    {
        try {
            $admins = User::whereIn('uuid', $uuids)->get();
            if (count($admins) === 0) {
                return HttpStatusEnum::NOT_FOUND;
            }
            DB::beginTransaction();
            $logged_user = Auth::user();
            foreach ($admins as $admin) {
                if ($admin->hasRole(Role::USER) || $admin->hasRole(Role::ARCHIVE_VIEWER)) {
                    continue;
                }
                if ($logged_user->personal_number === $admin->personal_number) {
                    DB::rollBack();
                    return HttpStatusEnum::FORBIDDEN;
                }
                if ($admin->hasRole(Role::ADMIN)) {
                    $admin->removeRole(Role::ADMIN);
                    $admin->revokePermissionTo(Permission::MANAGE_USERS);
                }

                $admin->assignRole(Role::USER);
                $admin->givePermissionTo(Permission::VIEW_WEBSITE);
                $admin->save();
                $this->ArchiveService->record('admin', $admin->full_name ?? $admin->personal_number, [
                    'full_name' => $admin->full_name,
                    'personal_number' => $admin->personal_number,
                ], $admin->uuid, 'הוסרה הרשאת מנהל מערכת');
            }
            DB::commit();
            return Response::HTTP_OK;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function getArchiveViewers()
    {
        try {
            return User::select(['uuid', 'personal_number', 'full_name'])->where('is_deleted', false)
                ->whereHas('roles', function ($query) {
                    $query->where('name', Role::ARCHIVE_VIEWER->value);
                })
                ->get();
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function addArchiveViewers(Request $request)
    {
        try {
            $users = $request->all();
            if (count($users) === 0) {
                return HttpStatusEnum::NOT_FOUND;
            }
            DB::beginTransaction();
            foreach ($users as $user) {
                $userData = User::where('personal_number', $user['personal_number'])->first();
                if (is_null($userData)) {
                    $userData = User::create(["personal_number" => $user['personal_number'], "full_name" => $user['full_name']]);
                }
                if ($userData->hasRole(Role::ADMIN) || $userData->hasRole(Role::ARCHIVE_VIEWER)) {
                    continue;
                }
                if ($userData->hasRole(Role::USER)) {
                    $userData->removeRole(Role::USER);
                }
                $userData->assignRole(Role::ARCHIVE_VIEWER);
                $userData->givePermissionTo([Permission::VIEW_WEBSITE, Permission::VIEW_TASKS_ARCHIVE]);
            }
            DB::commit();
            return Response::HTTP_CREATED;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function deleteArchiveViewers($uuids)
    {
        try {
            $viewers = User::whereIn('uuid', $uuids)->get();
            if (count($viewers) === 0) {
                return HttpStatusEnum::NOT_FOUND;
            }
            DB::beginTransaction();
            foreach ($viewers as $viewer) {
                if (!$viewer->hasRole(Role::ARCHIVE_VIEWER)) {
                    continue;
                }
                $viewer->removeRole(Role::ARCHIVE_VIEWER);
                $viewer->revokePermissionTo(Permission::VIEW_TASKS_ARCHIVE);
                $viewer->assignRole(Role::USER);
                $viewer->givePermissionTo(Permission::VIEW_WEBSITE);
                $viewer->save();
            }
            DB::commit();
            return Response::HTTP_OK;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }

    public function getUserByPersonalNumber($personal_number)
    {
        try {
            if ($personal_number && preg_match('/^\d{7,8}$/', $personal_number) !== 1) {
                return HttpStatusEnum::BAD_REQUEST;
            }
            $user = User::where('personal_number', $personal_number)->first();
            if (is_null($user)) {
                $user = $this->getUserFromVatican($personal_number);
                if (is_null($user)) {
                    return HttpStatusEnum::NOT_FOUND;
                }
            } else {
                if ($user->hasRole(Role::ADMIN)) {
                    return HttpStatusEnum::CONFLICT;
                }
            }
            return [
                'full_name' => $user['full_name'],
                'personal_number' => $user['personal_number'],
            ];
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return HttpStatusEnum::ERROR;
        }
    }
    private function getUserFromVatican($personalNumber)
    {
        try {
            $client = new Client();
            $vaticanUrl = config('services.vatican.url');
            $vaticanToken = config('services.vatican.token');

            $queryParams = [
                'columns' => implode(',', [
                    AdfsColumnsEnum::PERSONAL_NUMBER->value,
                    AdfsColumnsEnum::FIRST_NAME->value,
                    AdfsColumnsEnum::SURNAME->value,
                ]),
            ];

            $response = $client->post(
                $vaticanUrl . "/api/systems/login",
                [
                    'verify' => false,
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                    'json' => [
                        'token' => $vaticanToken,
                    ]
                ]
            );
            $loginToVatican = $response->getBody()->getContents();
            $loginToVatican = json_decode($loginToVatican, true);
            $vaticanAccessToken = $loginToVatican['access_token'];

            $response = $client->get(
                $vaticanUrl . "/api/users/" . $personalNumber,
                [
                    'verify' => false,
                    'query' => $queryParams,
                    'headers' => [
                        'Authorization' => 'Bearer ' . $vaticanAccessToken,
                    ],
                ]
            );

            $userFromVatican = json_decode($response->getBody(), true);
            if (is_array($userFromVatican) && array_is_list($userFromVatican)) {
                $userFromVatican = $userFromVatican[0] ?? null;
            }
            if (empty($userFromVatican['personal_number'])) {
                return null;
            }
            return [
                'full_name' => trim(($userFromVatican['first_name'] ?? '') . ' ' . ($userFromVatican['surname'] ?? '')),
                'personal_number' => $userFromVatican['personal_number'],
            ];
        } catch (ResponseException $e) {
            if ($e->getResponse()->getStatusCode() !== 404) {
                Log::error('Vatican lookup failed: ' . $e->getMessage());
            }
            return null;
        } catch (\Exception $e) {
            Log::error('Vatican lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    /** The portal user of an ADFS login; when several match, admin wins over archive viewer over user. */
    public function findForLogin(array $personalNumbers): ?User
    {
        $priority = [Role::ADMIN->value => 0, Role::ARCHIVE_VIEWER->value => 1, Role::USER->value => 2];

        return User::whereIn('personal_number', array_values(array_unique(array_filter($personalNumbers))))
            ->with('roles')
            ->get()
            ->sortBy(fn (User $user) => $user->roles->map(fn ($role) => $priority[$role->name] ?? 3)->min() ?? 3)
            ->first();
    }

    /** Creates a "user" role account named from Vatican; null when Vatican does not know the person. */
    public function createFromVatican(string $personalNumber): ?User
    {
        $data = $this->getUserFromVatican($personalNumber);
        if (is_null($data)) {
            return null;
        }

        return $this->createUser($data['personal_number'], $data['full_name']);
    }

    /** Creates a portal user with the "user" role (or returns the one already there). */
    public function createUser(string $personalNumber, ?string $fullName = null): User
    {
        $user = User::firstOrCreate(['personal_number' => $personalNumber], ['full_name' => $fullName]);
        if ($user->roles()->doesntExist()) {
            $user->assignRole(Role::USER->value);
        }

        return $user;
    }

    /** Creates or restores the user and leaves them with only the given role, whose permissions replace any direct ones. */
    public function setUserRole(string $personalNumber, string $fullName, Role $role): User
    {
        $user = DB::transaction(function () use ($personalNumber, $fullName, $role) {
            $user = User::where('personal_number', $personalNumber)->orderBy('id')->first()
                ?? new User(['personal_number' => $personalNumber]);

            if (!$user->exists || blank($user->full_name)) {
                $user->full_name = $fullName;
            }
            $user->is_deleted = false;
            $user->save();

            $user->syncPermissions([]);
            $user->syncRoles([$role->value]);

            return $user;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
