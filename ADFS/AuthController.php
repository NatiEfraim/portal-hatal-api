<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\UserService;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;

use Laravel\Passport\Token;
use GuzzleHttp\Client;

use Symfony\Component\HttpFoundation\Response;


class AuthController extends Controller
{
    public function __construct(private UserService $UserService) {}

    public function login(Request $request): JsonResponse|string
    {
        try {
            $client = new Client();
            $adfsUrl = config('services.adfs.url');
            $adfsUser = config('services.adfs.user');
            $adfsPassword = config('services.adfs.password');

            // Guzzle 8 ignores 'ntlm' in the 'auth' option, so NTLM is set on cURL directly
            $userFromADFS = $client->get(
                $adfsUrl . "/api/token/" . $request->token,
                [
                    'verify' => false,
                    'curl' => [
                        CURLOPT_HTTPAUTH => CURLAUTH_NTLM,
                        CURLOPT_USERPWD => $adfsUser . ':' . $adfsPassword,
                    ],
                ]
            );

            $userDecoded = json_decode($userFromADFS->getBody());
            if (is_array($userDecoded)) {
                $userDecoded = $userDecoded[0] ?? null;
            }
            if (is_null($userDecoded)) {
                return response()->json(["errors" => ["message" => 'המשתמש לא קיים במערכת']], Response::HTTP_FORBIDDEN);
            }

            $personalNumber = $userDecoded->personal_number ?? null;
            if (!is_null($personalNumber)) {
                // the number in the user name (ARMY\c9810738) may be how the portal stores the person
                $usernameNumber = preg_match('/(\d+)$/', (string) ($userDecoded->username ?? ''), $match) ? $match[1] : null;
                $user = $this->UserService->findForLogin([(string) $personalNumber, $usernameNumber])
                    ?? $this->UserService->createFromVatican((string) $personalNumber)
                    ?? $this->UserService->createUser((string) $personalNumber);
            } else {
                return response()->json('מספר אישי לא תקין', Response::HTTP_NOT_FOUND);
            }

            Token::where('user_id', $user->id)->update(['revoked' => true]);
            $tokenName = config('auth.access_token_name');
            $token = $user->createToken($tokenName);

            $roles = [];
            $userRoles = $user->roles()->orderBy('id')->pluck('name')->toArray();
            if (count($userRoles) > 0) $roles[] = $userRoles[0];

            $permissions = $user?->getDirectPermissions();
            $userPermissions = [];

            foreach ($permissions as $permission) {
                $userPermissions[] = $permission->name;
            }

            return response()->json(
                [
                    "full name" => $user->full_name,
                    "personal_number" => $user->personal_number,
                    "role" => $roles,
                    "permissions" => $userPermissions
                ],
                Response::HTTP_CREATED
            )
                ->withCookie(Cookie::make($tokenName, $token->accessToken));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return response()->json('חלה שגיאה בעת ההתחברות', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
