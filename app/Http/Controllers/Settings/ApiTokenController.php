<?php

namespace App\Http\Controllers\Settings;

use App\Actions\LogSecurityEvent;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ApiTokenController extends Controller
{
    private function authorizeUser(Request $request): void
    {
        abort_unless(config('features.password_confirmation', true), 404);
        abort_if($request->user()->is_sandbox || $request->user()->is_showcase_owner, 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeUser($request);

        return Inertia::render('settings/api-tokens', [
            'tokens' => $request->user()->tokens()->latest()->get([
                'id', 'name', 'abilities', 'created_at', 'expires_at', 'last_used_at',
            ]),
        ]);
    }

    public function store(Request $request, LogSecurityEvent $audit): JsonResponse
    {
        $this->authorizeUser($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'permission' => ['required', Rule::in(['read', 'write'])],
            'days' => ['required', 'integer', Rule::in([30, 90, 365])],
        ]);
        $abilities = $data['permission'] === 'write' ? ['articles:read', 'articles:write'] : ['articles:read'];
        $token = $request->user()->createToken($data['name'], $abilities, now()->addDays((int) $data['days']));
        $audit('api_token.created', $token->accessToken, [
            'abilities' => $abilities,
            'expires_at' => $token->accessToken->expires_at->toIso8601String(),
        ], causer: $request->user());

        return response()->json(['token' => $token->plainTextToken], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $token, LogSecurityEvent $audit): JsonResponse
    {
        $this->authorizeUser($request);
        $accessToken = $request->user()->tokens()->findOrFail($token);
        abort_unless($accessToken->delete(), 500);
        $audit('api_token.revoked', $accessToken, causer: $request->user());

        return response()->json(null, 200)->header('Cache-Control', 'no-store');
    }
}
