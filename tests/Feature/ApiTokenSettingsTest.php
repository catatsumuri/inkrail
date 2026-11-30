<?php

use App\Models\User;
use App\Notifications\GeneralNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SecurityEventNotificationHelpers;

uses(LazilyRefreshDatabase::class);
uses(SecurityEventNotificationHelpers::class);

beforeEach(function () {
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
});

test('token issuance notifies only its owner with safe context and the applicable channels', function (?string $email, string $permission, array $channels, string $abilities) {
    $this->travelTo('2026-11-30 09:00:00 UTC');
    $user = User::factory()->create(['email' => $email]);
    $other = User::factory()->create();
    Notification::fake();
    $name = '<script>alert("x")</script> [click](https://evil.example)';

    $response = $this->actingAs($user)->postJson(route('api-tokens.store'), [
        'name' => $name, 'permission' => $permission, 'days' => 30,
    ])->assertCreated();

    $token = $user->tokens()->sole();
    Notification::assertCount(1);
    Notification::assertNotSentTo($other, GeneralNotification::class);
    Notification::assertSentTo($user, GeneralNotification::class, function (GeneralNotification $notification, array $actualChannels) use ($user, $name, $channels, $abilities, $response, $token): bool {
        expect($actualChannels)->toBe($channels);
        expect($notification->title)->toBe(__('An API token was created for your account'));
        expect($notification->body)->toContain($name, $abilities, '2026-12-30T09:00:00+00:00', __('If you do not recognize this token, review your API tokens and revoke it immediately.'));
        expect($notification->actionUrl)->toBe(route('api-tokens.index', absolute: false));
        $mail = (string) $notification->toMail($user)->render();
        expect($mail)->toContain('&lt;script&gt;', url(route('api-tokens.index', absolute: false)))
            ->not->toContain('<script>', 'href="https://evil.example"');
        expect(json_encode($notification->toDatabase($user)).$mail)->not->toContain($response->json('token'), $token->token);

        return true;
    });
})->with([
    'email and write access' => ['owner@example.com', 'write', ['database', 'mail'], 'articles:read, articles:write'],
    'no email and read access' => [null, 'read', ['database'], 'articles:read'],
]);

test('token issuance stores an in-app notification for an account without email', function () {
    $user = User::factory()->create(['email' => null]);

    $response = $this->actingAs($user)->postJson(route('api-tokens.store'), [
        'name' => 'My client', 'permission' => 'read', 'days' => 90,
    ])->assertCreated();

    $notification = $user->notifications()->sole();
    expect($notification->data['body'])->toContain('My client', 'articles:read');
    expect($notification->data['action_url'])->toBe(route('api-tokens.index', absolute: false));
    expect(json_encode($notification->data))->not->toContain($response->json('token'), $user->tokens()->sole()->token);
});

test('notification delivery failure preserves successful token issuance and its one-time response', function () {
    $user = User::factory()->create();
    $attempts = $this->failNotificationDelivery();

    $response = $this->actingAs($user)->postJson(route('api-tokens.store'), [
        'name' => 'My client', 'permission' => 'write', 'days' => 90,
    ])->assertCreated()->assertJsonStructure(['token']);

    $this->assertDeliveryFailedWithoutAffectingOperation($attempts);
    expect(PersonalAccessToken::findToken($response->json('token'))->id)->toBe($user->tokens()->sole()->id);
    expect(Activity::where('event', 'api_token.created')->count())->toBe(1);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('cancelled token persistence sends no notification or success audit', function () {
    $user = User::factory()->create();
    Notification::fake();
    Event::listen('eloquent.creating: '.PersonalAccessToken::class, fn () => false);

    try {
        $this->actingAs($user)->postJson(route('api-tokens.store'), [
            'name' => 'Client', 'permission' => 'read', 'days' => 90,
        ])->assertServerError();

        expect($user->tokens()->count())->toBe(0);
        expect(Activity::where('event', 'api_token.created')->count())->toBe(0);
        Notification::assertNothingSent();
    } finally {
        Event::forget('eloquent.creating: '.PersonalAccessToken::class);
    }
});

test('only token metadata belonging to the current user is listed', function () {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create();
    $token = $user->createToken('My client', ['articles:read'], now()->subDay());
    User::factory()->create()->createToken('Foreign client');

    $this->actingAs($user)->get(route('api-tokens.index'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/api-tokens')->has('tokens', 1)
        ->where('tokens.0.name', 'My client')
        ->where('tokens.0.last_used_at', null)
        ->missing('tokens.0.token')->missing('tokens.0.tokenable_id')
        ->missing('auth.user.tokens'))
        ->assertDontSee($token->plainTextToken)->assertDontSee($token->accessToken->token);
});

test('a token is issued with the selected permissions and expiration and audited without secrets', function (string $permission, int $days, array $abilities) {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create();
    $response = $this->actingAs($user)->postJson(route('api-tokens.store'), [
        'name' => 'Private client name', 'permission' => $permission, 'days' => $days,
        'abilities' => ['*'], 'tokenable_id' => 999,
    ])->assertCreated()->assertJsonStructure(['token']);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $token = $user->tokens()->sole();
    expect($token->abilities)->toBe($abilities)
        ->and($token->expires_at->equalTo(now()->addDays($days)))->toBeTrue()
        ->and(PersonalAccessToken::findToken($response->json('token'))->id)->toBe($token->id);
    $audit = Activity::where('event', 'api_token.created')->sole();
    expect($audit->causer_id)->toBe($user->id)
        ->and($audit->subject_id)->toBe($token->id)
        ->and($audit->properties->all())->toBe([
            'abilities' => $abilities, 'expires_at' => $token->expires_at->toIso8601String(), 'result' => 'success',
        ])
        ->and($audit->toJson())->not->toContain($response->json('token'), $token->token, 'Private client name')
        ->and(json_encode(session()->all()))->not->toContain($response->json('token'));

    $this->get(route('api-tokens.index'))->assertDontSee($response->json('token'));
})->with([
    ['read', 30, ['articles:read']],
    ['write', 90, ['articles:read', 'articles:write']],
    ['read', 365, ['articles:read']],
]);

test('invalid token input never creates a token or success audit', function (array $input, array $errors) {
    Notification::fake();
    $user = User::factory()->create();
    $this->actingAs($user)->postJson(route('api-tokens.store'), $input)
        ->assertUnprocessable()->assertJsonValidationErrors($errors);
    expect($user->tokens()->count())->toBe(0)
        ->and(Activity::where('event', 'api_token.created')->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    [[], ['name', 'permission', 'days']],
    [['name' => str_repeat('a', 101), 'permission' => 'read', 'days' => 90], ['name']],
    [['name' => ['bad'], 'permission' => 'read', 'days' => 90], ['name']],
    [['name' => 'Client', 'permission' => '*', 'days' => 90], ['permission']],
    [['name' => 'Client', 'permission' => 'read', 'days' => 0], ['days']],
    [['name' => 'Client', 'permission' => 'read', 'days' => null], ['days']],
]);

test('a user can revoke their token and only successful revocation is audited', function () {
    $user = User::factory()->create();
    $token = $user->createToken('Client');
    $this->actingAs($user)->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertOk();
    expect(PersonalAccessToken::findToken($token->plainTextToken))->toBeNull();
    $audit = Activity::where('event', 'api_token.revoked')->sole();
    expect($audit->subject_id)->toBe($token->accessToken->id)->and($audit->causer_id)->toBe($user->id);
    $this->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertNotFound();
    expect(Activity::where('event', 'api_token.revoked')->count())->toBe(1);
});

test('another users token cannot be revoked', function () {
    $token = User::factory()->create()->createToken('Foreign client');
    $this->actingAs(User::factory()->create())->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertNotFound();
    expect(PersonalAccessToken::findToken($token->plainTextToken))->not->toBeNull()
        ->and(Activity::where('event', 'api_token.revoked')->count())->toBe(0);
});

test('token management requires a web login even with a bearer token', function () {
    $token = User::factory()->create()->createToken('Client');
    $this->get(route('api-tokens.index'))->assertRedirect(route('login'));
    $this->withToken($token->plainTextToken)->postJson(route('api-tokens.store'))->assertUnauthorized();
    $this->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertUnauthorized();
});

test('all token management operations require recent confirmation', function () {
    $user = User::factory()->create();
    $token = $user->createToken('Client');
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->timestamp]);
    $this->get(route('api-tokens.index'))->assertRedirect(route('password.confirm'));
    $this->postJson(route('api-tokens.store'))->assertStatus(423);
    $this->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertStatus(423);
    expect($user->tokens()->count())->toBe(1);
    $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->timestamp])
        ->get(route('api-tokens.index'))->assertOk();
});

test('restricted accounts cannot manage tokens', function (string $flag) {
    Notification::fake();
    $user = User::factory()->create([$flag => true]);
    $token = $user->createToken('Existing client');
    $this->actingAs($user)->get(route('api-tokens.index'))->assertForbidden();
    $this->postJson(route('api-tokens.store'))->assertForbidden();
    $this->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertForbidden();
    Notification::assertNothingSent();
})->with(['is_sandbox', 'is_showcase_owner']);

test('unverified email accounts cannot manage tokens', function () {
    $user = User::factory()->unverified()->create();
    $token = $user->createToken('Client');
    $this->actingAs($user)->get(route('api-tokens.index'))->assertRedirect(route('verification.notice'));
    $this->postJson(route('api-tokens.store'))->assertForbidden();
    $this->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertForbidden();
});

test('accounts without an email can manage tokens', function () {
    $this->actingAs(User::factory()->create(['email' => null, 'email_verified_at' => null]))
        ->get(route('api-tokens.index'))->assertOk();
});

test('token management is unavailable when password confirmation is disabled', function () {
    config(['features.password_confirmation' => false]);
    $user = User::factory()->create();
    $token = $user->createToken('Client');
    $this->actingAs($user)->get(route('api-tokens.index'))->assertNotFound();
    $this->postJson(route('api-tokens.store'))->assertNotFound();
    $this->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertNotFound();
});

test('creation and revocation are independently limited per user', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->postJson(route('api-tokens.store'), ['name' => 'Client', 'permission' => 'read', 'days' => 90])->assertCreated();
    }
    $this->postJson(route('api-tokens.store'), ['name' => 'Client', 'permission' => 'read', 'days' => 90])->assertTooManyRequests();
    foreach ($user->tokens()->get() as $token) {
        $this->deleteJson(route('api-tokens.destroy', $token->id))->assertOk();
    }
    $extra = $user->createToken('Extra client');
    $this->deleteJson(route('api-tokens.destroy', $extra->accessToken->id))->assertTooManyRequests();
    $other = User::factory()->create();
    $this->actingAs($other)->postJson(route('api-tokens.store'), ['name' => 'Client', 'permission' => 'read', 'days' => 90])->assertCreated();
});

test('account deletion removes its tokens while retaining another users tokens', function () {
    Notification::fake();
    $user = User::factory()->create();
    $token = $user->createToken('Client');
    $other = User::factory()->create()->createToken('Other client');
    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect(route('home'));
    expect($user->fresh())->toBeNull()
        ->and(PersonalAccessToken::findToken($token->plainTextToken))->toBeNull()
        ->and(PersonalAccessToken::findToken($other->plainTextToken))->not->toBeNull();
});

test('failed account deletion preserves the user and their tokens', function () {
    $user = User::factory()->create();
    $token = $user->createToken('Client');
    Event::listen('eloquent.deleted: '.User::class, function () {
        throw new RuntimeException('Deletion failed');
    });
    try {
        $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertServerError();
        expect(User::find($user->id))->not->toBeNull()
            ->and(PersonalAccessToken::findToken($token->plainTextToken))->not->toBeNull()
            ->and(Activity::where('event', 'account.deleted')->count())->toBe(0);
    } finally {
        Event::forget('eloquent.deleted: '.User::class);
    }
});

test('failed token persistence does not record a successful creation', function () {
    Notification::fake();
    $user = User::factory()->create();
    Event::listen('eloquent.creating: '.PersonalAccessToken::class, function () {
        throw new RuntimeException('Token storage unavailable');
    });
    try {
        $this->actingAs($user)->postJson(route('api-tokens.store'), [
            'name' => 'Client', 'permission' => 'read', 'days' => 90,
        ])->assertServerError();
        expect($user->tokens()->count())->toBe(0)
            ->and(Activity::where('event', 'api_token.created')->count())->toBe(0);
        Notification::assertNothingSent();
    } finally {
        Event::forget('eloquent.creating: '.PersonalAccessToken::class);
    }
});

test('failed token deletion preserves the token and does not record a successful revocation', function () {
    $user = User::factory()->create();
    $token = $user->createToken('Client');
    Event::listen('eloquent.deleting: '.PersonalAccessToken::class, fn () => false);
    try {
        $this->actingAs($user)->deleteJson(route('api-tokens.destroy', $token->accessToken->id))->assertServerError();
        expect(PersonalAccessToken::findToken($token->plainTextToken))->not->toBeNull()
            ->and(Activity::where('event', 'api_token.revoked')->count())->toBe(0);
    } finally {
        Event::forget('eloquent.deleting: '.PersonalAccessToken::class);
    }
});
