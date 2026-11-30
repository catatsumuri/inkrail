<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RequireArticleToken implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('sanctum');
        if ($request->bearerToken() === null || ! ($request->user()?->currentAccessToken() instanceof PersonalAccessToken)) {
            $key = 'article-api-auth:'.$request->ip();
            if (RateLimiter::tooManyAttempts($key, 30)) {
                return response()->json(['message' => 'Too many authentication attempts.'], 429)
                    ->header('Retry-After', (string) RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, 60);
            abort(401);
        }
        abort_if($request->user()->is_sandbox || $request->user()->is_showcase_owner, 403);
        abort_unless($request->user()->tokenCan($request->isMethodSafe() ? 'articles:read' : 'articles:write'), 403);

        return $next($request);
    }
}
