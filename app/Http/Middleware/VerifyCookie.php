<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $cookieName = config("auth.access_token_name");
        if ($request->hasCookie($cookieName)) {
            $token = $request->cookie($cookieName);
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }
        return $next($request);
    }
}
