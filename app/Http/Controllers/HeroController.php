<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Requests\UpdateHeroRequest;
use App\Services\HeroService;
use Illuminate\Http\Response;


class HeroController extends Controller
{

    public function __construct(private HeroService $HeroService)
    {
    }
    /** The current hero: name and image. */
    public function index()
    {
        $result = $this->HeroService->getCurrentHero();
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
            'data' => $result->resolve(),
        ]);
    }
    /** Updates the hero's name or image. */
    public function update(UpdateHeroRequest $request, $uuid)
    {
        $result = $this->HeroService->updateHero($request, $uuid);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::HERO_NOT_FOUND, Response::HTTP_NOT_FOUND),
                HttpStatusEnum::BAD_REQUEST => response()->json(ResponseMessages::INVALID_REQUEST, Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        return response()->json(["message" => ResponseMessages::SUCCESS_ACTION, "data" => $result], Response::HTTP_OK);

    }
}
