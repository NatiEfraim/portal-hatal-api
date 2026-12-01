<?php

namespace App\Http\Controllers;

use App\Services\TaskImportService;
use App\Services\UserService;
use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Requests\UuidsArrayRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Http\Requests\StoreAdminRequest;


class UserController extends Controller
{
    public function __construct(private UserService $UserService, private TaskImportService $TaskImportService)
    {
    }
    /** The logged in user. */
    public function user()
    {
        $result = $this->UserService->getLoggedUser();
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
            'data' => $result,
        ], Response::HTTP_OK);
    }
    /** All admins. */
    public function index()
    {
        $result = $this->UserService->getAdmins();
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
            'data' => $result,
        ], Response::HTTP_OK);
    }

    /** Makes the given people admins, creating the ones the portal does not know yet. */
    public function store(StoreAdminRequest $request)
    {

        $result = $this->UserService->addAdmin($request);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::FORBIDDEN => response()->json(ResponseMessages::SUCCESS_NO_ACTION_NEEDED, Response::HTTP_FORBIDDEN),
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::USERS_NOT_FOUND, Response::HTTP_NOT_FOUND),
                HttpStatusEnum::NO_CONTENT => response()->json(ResponseMessages::NO_CONTENT, Response::HTTP_NO_CONTENT),
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION
        ], Response::HTTP_CREATED);
    }
    /** Takes the admin role away from the given users, who keep a regular user role. */
    public function delete(UuidsArrayRequest $request)
    {
        $result = $this->UserService->deleteAdmin($request->all());
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::FORBIDDEN => response()->json(ResponseMessages::SELF_REMOVAL, Response::HTTP_FORBIDDEN),
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::USERS_NOT_FOUND, Response::HTTP_NOT_FOUND),
                HttpStatusEnum::NO_CONTENT => response()->json(ResponseMessages::NO_CONTENT, Response::HTTP_NO_CONTENT),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION]);
    }
    /** A person by personal number, from the portal or from Vatican; an admin is refused. */
    public function getUserByPersonalNumber($personal_number)
    {
        $result = $this->UserService->getUserByPersonalNumber($personal_number);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::BAD_REQUEST => response()->json(ResponseMessages::INVALID_REQUEST, Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::CONFLICT => response()->json(ResponseMessages::NOT_USER, Response::HTTP_CONFLICT),
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::USER_NOT_FOUND, Response::HTTP_NOT_FOUND),
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
            'data' => $result,

        ], Response::HTTP_OK);
    }

    public function indexArchiveViewers()
    {
        $result = $this->UserService->getArchiveViewers();
        if ($result instanceof HttpStatusEnum) {
            return response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }

    public function storeArchiveViewers(StoreAdminRequest $request)
    {
        $result = $this->UserService->addArchiveViewers($request);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(['message' => ResponseMessages::USERS_NOT_FOUND], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION], Response::HTTP_CREATED);
    }

    public function deleteArchiveViewers(UuidsArrayRequest $request)
    {
        $result = $this->UserService->deleteArchiveViewers($request->all());
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(['message' => ResponseMessages::USERS_NOT_FOUND], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION], Response::HTTP_OK);
    }

    /** Testing: imports the tasks JSON waiting in the bucket's import-jsons folder. */
    public function testingImportTasks()
    {
        $result = $this->TaskImportService->importFromBucket();
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(['message' => ResponseMessages::TASK_IMPORT_FILE_NOT_FOUND], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(['message' => ResponseMessages::SUCCESS_ACTION, 'data' => $result], Response::HTTP_OK);
    }
}
