<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Requests\UpdateGeneralSettingsRequest;
use App\Models\General;
use App\Services\GeneralService;
use Illuminate\Http\Response;

class GeneralController extends Controller
{
    public function __construct(private GeneralService $generalService) {}
    /** The general web settings. */
    public function index()
    {
        $result = $this->generalService->getSettings();
        if ($result instanceof HttpStatusEnum) {
            return response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        return $result;
    }
    /** Saves the general web settings: content and type. */
    public function update(UpdateGeneralSettingsRequest $request)
    {
        $result = $this->generalService->update($request->input('content'), $request->input('type'));
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(["message" => ResponseMessages::SUCCESS_ACTION], Response::HTTP_OK);
    }
}
