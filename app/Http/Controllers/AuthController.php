<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusEnum;
use App\Enums\ResponseMessages;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;

class AuthController extends Controller
{

    public function __construct(private AuthService $AuthService) {}
    /** Logs in by personal number: admins and archive viewers get a token cookie. */
    public function login(Request $request)
    {

        $result = $this->AuthService->login($request);
        if ($result instanceof HttpStatusEnum) {
            return match ($result) {
                HttpStatusEnum::OK =>  response()->json(["message" => ResponseMessages::SUCCESS_ACTION, "user" => null], Response::HTTP_OK),
                HttpStatusEnum::INVALID => response()->json(ResponseMessages::INVALID_REQUEST, Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::BAD_REQUEST => response()->json(ResponseMessages::INVALID_REQUEST, Response::HTTP_BAD_REQUEST),
                HttpStatusEnum::NOT_FOUND => response()->json(ResponseMessages::USER_NOT_FOUND, Response::HTTP_NOT_FOUND),
                HttpStatusEnum::ERROR => response()->json(ResponseMessages::ERROR_OCCURRED, Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }
        $token = $result['token'];
        $tokenName = $result['tokenName'];
        $user = $result['user'];
        return response()->json([
            'message' => ResponseMessages::SUCCESS_ACTION,
            'user' => new UserResource($user),
        ])->withCookie(Cookie::make($tokenName, $token->accessToken));
    }
}
