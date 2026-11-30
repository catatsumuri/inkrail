<?php

use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public', 'articles.image_max_dimension' => 100]);
});

function imageApiHeaders(User $user, array $abilities = ['articles:read', 'articles:write']): array
{
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('Image transfer', $abilities)->plainTextToken, 'Accept' => 'application/json'];
}

test('a write token uploads an image for use in both translations and the eyecatch', function () {
    $user = User::factory()->create();
    $headers = imageApiHeaders($user);
    $response = $this->post('/api/v1/article-images', ['image' => UploadedFile::fake()->image('private-original-name.png', 40, 30)], $headers)
        ->assertCreated()->assertJsonStructure(['url']);
    $image = ArticleImage::sole();
    expect($image->user_id)->toBe($user->id)->and($response->json('url'))->toBe($image->url());
    Storage::disk('public')->assertExists($image->storagePath());
    $this->get($image->url())->assertOk()->assertHeader('Content-Type', 'image/png');
    $body = '![Image]('.$image->url().')';
    $this->postJson('/api/v1/articles', [
        'slug' => 'image-transfer', 'eyecatch' => $image->url(),
        'translations' => ['ja' => ['title' => 'Japanese version', 'content' => $body], 'en' => ['title' => 'English version', 'content' => $body]],
    ], $headers)->assertCreated()->assertJsonPath('data.translations.en.content', $body)
        ->assertJsonPath('data.translations.ja.content', $body)->assertJsonPath('data.eyecatch', $image->path);
    $audit = Activity::where('event', 'articles.image_uploaded')->sole();
    expect($audit->causer_id)->toBe($user->id)->and($audit->subject_id)->toBe($image->id)
        ->and($audit->properties->all())->toBe(['mime' => 'image/png', 'size' => $image->size, 'result' => 'success'])
        ->and($audit->toJson())->not->toContain('private-original-name', $headers['Authorization']);
});

test('repeated image uploads reuse the stored content without transferring ownership', function () {
    $firstOwner = User::factory()->create();
    $file = UploadedFile::fake()->image('same.png', 20, 20);
    $url = $this->post('/api/v1/article-images', ['image' => $file], imageApiHeaders($firstOwner))->assertCreated()->json('url');
    $this->post('/api/v1/article-images', ['image' => $file], imageApiHeaders(User::factory()->create()))->assertCreated()->assertJsonPath('url', $url);
    expect(ArticleImage::count())->toBe(1)->and(ArticleImage::sole()->user_id)->toBe($firstOwner->id);
});

test('image uploads reject missing authentication cookie authentication and read only tokens', function () {
    $user = User::factory()->create();
    $this->post('/api/v1/article-images', [], ['Accept' => 'application/json'])->assertUnauthorized();
    $this->actingAs($user)->post('/api/v1/article-images', [], ['Accept' => 'application/json'])->assertUnauthorized();
    $this->post('/api/v1/article-images', [], imageApiHeaders($user, ['articles:read']))->assertForbidden();
    expect(ArticleImage::count())->toBe(0)->and(Activity::where('event', 'articles.image_uploaded')->count())->toBe(0);
});

test('image uploads reject restricted accounts', function (array $attributes) {
    $this->post('/api/v1/article-images', ['image' => UploadedFile::fake()->image('test.png')], imageApiHeaders(User::factory()->create($attributes)))->assertForbidden();
})->with([[['is_sandbox' => true]], [['is_showcase_owner' => true]], [['email_verified_at' => null]]]);

test('image validation is shared with the web upload', function (UploadedFile $image) {
    $this->post('/api/v1/article-images', ['image' => $image], imageApiHeaders(User::factory()->create()))
        ->assertUnprocessable()->assertJsonValidationErrors('image');
    expect(ArticleImage::count())->toBe(0)->and(Activity::where('event', 'articles.image_uploaded')->count())->toBe(0);
})->with([
    'renamed text' => fn () => UploadedFile::fake()->createWithContent('fake.png', 'not an image'),
    'svg' => fn () => UploadedFile::fake()->createWithContent('fake.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
    'oversized file' => fn () => UploadedFile::fake()->image('large.png')->size(5121),
    'oversized dimensions' => fn () => UploadedFile::fake()->image('wide.png', 8001, 1),
]);

test('storage failure never returns a successful upload or records success', function () {
    $headers = imageApiHeaders(User::factory()->create());
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnFalse();
    Storage::shouldReceive('disk')->with('public')->andReturn($disk);
    $this->post('/api/v1/article-images', ['image' => UploadedFile::fake()->image('test.png')], $headers)->assertServerError();
    expect(ArticleImage::count())->toBe(0)->and(Activity::where('event', 'articles.image_uploaded')->count())->toBe(0);
});

test('API image uploads are independent of environment specific article IDs', function () {
    $this->post('/api/v1/article-images', [
        'image' => UploadedFile::fake()->image('test.png'), 'article_id' => 10,
    ], imageApiHeaders(User::factory()->create()))->assertUnprocessable()->assertJsonValidationErrors('article_id');
    expect(ArticleImage::count())->toBe(0);
});

test('image upload rate limits are applied to the authenticated user', function () {
    $headers = imageApiHeaders(User::factory()->create());
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $this->post('/api/v1/article-images', [], $headers)->assertUnprocessable();
    }
    $this->post('/api/v1/article-images', [], $headers)->assertTooManyRequests();
    $this->post('/api/v1/article-images', [], imageApiHeaders(User::factory()->create()))->assertUnprocessable();
});

test('metadata save failure never reports a successful image upload', function (bool $reuse) {
    $user = User::factory()->create();
    $headers = imageApiHeaders($user);
    $file = UploadedFile::fake()->image('same.png', 20, 20);
    if ($reuse) {
        $this->post('/api/v1/article-images', ['image' => $file], $headers)->assertCreated();
    }
    Event::listen('eloquent.saving: '.ArticleImage::class, fn () => false);
    try {
        $this->post('/api/v1/article-images', ['image' => $file], $headers)->assertServerError();
        expect(ArticleImage::count())->toBe($reuse ? 1 : 0)
            ->and(Activity::where('event', 'articles.image_uploaded')->count())->toBe($reuse ? 1 : 0);
    } finally {
        Event::forget('eloquent.saving: '.ArticleImage::class);
    }
})->with([false, true]);
