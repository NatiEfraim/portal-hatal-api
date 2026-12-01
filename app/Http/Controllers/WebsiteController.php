<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Requests\StoreWebsitesRequest;
use App\Http\Requests\UpdateWebsitesRequest;
use App\Http\Requests\UuidsArrayRequest;
use App\Services\WebsiteService;
use Illuminate\Http\Response;

class WebsiteController extends Controller
{
    public function __construct(private WebsiteService $WebsiteService) {}

    /** All websites, ordered by position. */
    public function index()
    {
        $result = $this->WebsiteService->getWebsites();
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
                default => response()->json('', Response::HTTP_NO_CONTENT)
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
            'data' => $result,

        ], Response::HTTP_OK);
    }

    /** Adds websites, each with its image. */
    public function store(StoreWebsitesRequest $request)
    {
        $result = $this->WebsiteService->createWebsite($request);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
                default => response()->json('', Response::HTTP_NO_CONTENT)
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
        ]);
    }

    /** Deletes websites by uuid, keeping a copy of each in the archive. */
    public function delete(UuidsArrayRequest $request)
    {
        $result = $this->WebsiteService->deleteWebsite($request->all());
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::WEBSITES_NOT_FOUND, Response::HTTP_NOT_FOUND),
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::BAD_REQUEST => response()->json(ResponseMessages::INVALID_REQUEST, Response::HTTP_BAD_REQUEST),
                default => response()->json('', Response::HTTP_NO_CONTENT)
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
        ]);
    }

    /** Updates websites by uuid: name, description, link, position or image. */
    public function update(UpdateWebsitesRequest $request)
    {
        $result = $this->WebsiteService->updateWebsite($request);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR =>  response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusEnum::BAD_REQUEST => response()->json(ResponseMessages::INVALID_REQUEST, Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::WEBSITE_NOT_FOUND, Response::HTTP_NOT_FOUND),
                default => response()->json('', Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
        ]);
    }
}
