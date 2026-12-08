<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! is_string($token) || $token === '') {
            abort(401);
        }

        // Sanctum personal tokens are "{id}|{secret}". OAuth access tokens are not.
        $guard = str_contains($token, '|') ? 'sanctum' : 'api';
        $user = Auth::guard($guard)->user();

        if ($user === null) {
            abort(401);
        }

        Auth::shouldUse($guard);

        return $next($request);
    }
}
