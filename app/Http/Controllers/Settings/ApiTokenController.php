<?php

namespace App\Http\Controllers\Settings;

use App\Actions\LogSecurityEvent;
use App\Actions\Notifications\SendGeneralNotification;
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

    public function store(Request $request, LogSecurityEvent $audit, SendGeneralNotification $sendGeneralNotification): JsonResponse
    {
        $this->authorizeUser($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'permission' => ['required', Rule::in(['read', 'write'])],
            'days' => ['required', 'integer', Rule::in([30, 90, 365])],
        ]);
        $abilities = $data['permission'] === 'write' ? ['articles:read', 'articles:write'] : ['articles:read'];
        $token = $request->user()->createToken($data['name'], $abilities, now()->addDays((int) $data['days']));
        abort_unless($token->accessToken->exists, 500);
        $audit('api_token.created', $token->accessToken, [
            'abilities' => $abilities,
            'expires_at' => $token->accessToken->expires_at->toIso8601String(),
        ], causer: $request->user());

        $message = fn (string $name): string => __('An API token named :name was created for your account. Permissions: :abilities. Expires: :expiration.', [
            'name' => $name,
            'abilities' => implode(', ', $abilities),
            'expiration' => $token->accessToken->expires_at->toIso8601String(),
        ])."\n\n".__('If you do not recognize this token, review your API tokens and revoke it immediately.');
        $name = (string) preg_replace('/\s+/u', ' ', $data['name']);
        $sendGeneralNotification->handle(
            $request->user(),
            __('An API token was created for your account'),
            $message($name),
            route('api-tokens.index', absolute: false),
            channels: ['database', 'mail'],
            deferred: true,
            mailBody: $message(addcslashes($name, '\\`*_{}[]()#+-.!|~')),
        );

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
