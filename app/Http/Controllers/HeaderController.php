<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Requests\CreateHeaderRequest;
use App\Http\Requests\UpdateHeaderRequest;
use App\Services\HeaderService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class HeaderController extends Controller
{
    public function __construct(private HeaderService $headerService) {}
    /** The header icons and description. */
    public function index()
    {
        $result = $this->headerService->getSettings();
        if ($result instanceof HttpStatusEnum) {
            return response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return $result;
    }
    /** Updates the icons' positions and the description. */
    public function update(UpdateHeaderRequest $request)
    {
        $isEmptyString = array_key_exists('description', $request->all()) && empty($request->description);
        $result = $this->headerService->update($request->icons ?? [], $isEmptyString ? "" : $request->description);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(["message" => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::BAD_REQUEST => response()->json(["message" => ResponseMessages::INVALID_REQUEST], Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::NOT_FOUND => response()->json(["message" => ResponseMessages::IMAGE_NOT_FOUND], Response::HTTP_NOT_FOUND),
            };
        }
        return response()->json(["message" => ResponseMessages::SUCCESS_ACTION, "data" => $result], Response::HTTP_OK);
    }
    /** Deletes icons by image id, keeping a copy of each in the archive. */
    public function delete(Request $request)
    {
        $result = $this->headerService->deleteIcons($request->all());
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(["message" => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::BAD_REQUEST => response()->json(["message" => ResponseMessages::INVALID_REQUEST], Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::NOT_FOUND => response()->json(["message" => ResponseMessages::IMAGE_NOT_FOUND], Response::HTTP_NOT_FOUND),
            };
        }
        return response()->json(["message" => ResponseMessages::SUCCESS_ACTION], Response::HTTP_OK);
    }
    /** Uploads new header icons. */
    public function post(CreateHeaderRequest $request)
    {
        $result = $this->headerService->upload($request->all());
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(["message" => ResponseMessages::ERROR_OCCURRED], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::BAD_REQUEST => response()->json(["message" => ResponseMessages::INVALID_REQUEST], Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::NOT_FOUND => response()->json(["message" => ResponseMessages::IMAGE_NOT_FOUND], Response::HTTP_NOT_FOUND),
            };
        }
        return response()->json(["message" => ResponseMessages::SUCCESS_ACTION], Response::HTTP_CREATED);
    }
}
