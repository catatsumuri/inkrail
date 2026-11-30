<?php

use App\Actions\Zenn\ImportZennArticles;
use App\Actions\Zenn\RenderZennArticle;
use App\Models\Article;
use App\Models\ArticleNamespace;
use App\Models\ArticleRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

uses(LazilyRefreshDatabase::class);

function articleApiToken(User $user, array $abilities = ['articles:read', 'articles:write']): array
{
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('API client', $abilities)->plainTextToken];
}

function articleApiPayload(): array
{
    return ['slug' => 'api-article', 'translations' => ['en' => ['title' => 'API title', 'content' => 'Original body']]];
}

test('tokens can create list retrieve partially update and delete an article', function () {
    Http::preventStrayRequests();
    $user = User::factory()->create();
    $headers = articleApiToken($user);
    $created = $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertCreated()
        ->assertJsonPath('data.is_published', false)->assertJsonPath('data.github_linked', false);
    $version = $created->json('data.edit_version');
    $this->getJson('/api/v1/articles', $headers)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonMissingPath('data.0.translations.en.content');
    $this->getJson('/api/v1/articles/api-article', $headers)->assertOk()->assertJsonPath('data.translations.en.content', 'Original body');
    $changed = $this->patchJson('/api/v1/articles/api-article', [
        'edit_version' => $version, 'translations' => ['ja' => ['title' => 'Second language', 'content' => 'Another body']],
    ], $headers)->assertOk()->assertJsonPath('data.translations.en.content', 'Original body');
    $this->deleteJson('/api/v1/articles/api-article', ['edit_version' => $changed->json('data.edit_version')], $headers)->assertNoContent();
    expect($user->articles()->count())->toBe(0)->and(ArticleRevision::count())->toBe(0);
    expect(Activity::whereIn('event', ['articles.created', 'articles.updated', 'articles.deleted'])->count())->toBe(3);
    Http::assertNothingSent();
});

test('missing invalid expired revoked and session authentication cannot access the API', function () {
    $user = User::factory()->create();
    $this->getJson('/api/v1/articles')->assertUnauthorized();
    $this->getJson('/api/v1/articles', ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
    $expired = $user->createToken('Expired', ['articles:read'], now()->subDay());
    $this->getJson('/api/v1/articles', ['Authorization' => 'Bearer '.$expired->plainTextToken])->assertUnauthorized();
    $revoked = $user->createToken('Revoked', ['articles:read']);
    $revoked->accessToken->delete();
    $this->getJson('/api/v1/articles', ['Authorization' => 'Bearer '.$revoked->plainTextToken])->assertUnauthorized();
    $this->actingAs($user)->getJson('/api/v1/articles')->assertUnauthorized();
});

test('read only tokens cannot write and empty abilities cannot read', function () {
    $user = User::factory()->create();
    $this->getJson('/api/v1/articles', articleApiToken($user, []))->assertForbidden();
    $headers = articleApiToken($user, ['articles:read']);
    $this->getJson('/api/v1/articles', $headers)->assertOk();
    $this->head('/api/v1/articles', $headers)->assertOk();
    $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertForbidden();
    $this->patchJson('/api/v1/articles/missing', [], $headers)->assertForbidden();
    $this->deleteJson('/api/v1/articles/missing', [], $headers)->assertForbidden();
});

test('other owners and Sandbox articles are not visible or mutable', function () {
    $user = User::factory()->create();
    $other = User::factory()->create()->articles()->create(['slug' => 'foreign', 'title' => 'Foreign']);
    $sandbox = $user->articles()->create(['slug' => 'sandbox-article', 'title' => 'Sandbox']);
    $sandbox->namespace()->associate(ArticleNamespace::firstOrCreate(['slug' => 'sandbox'], ['name' => 'Sandbox']));
    $sandbox->save();
    $headers = articleApiToken($user);
    $this->getJson('/api/v1/articles', $headers)->assertOk()->assertJsonCount(0, 'data');
    foreach ([$other, $sandbox] as $article) {
        $article->refresh();
        $this->getJson('/api/v1/articles/'.$article->slug, $headers)->assertNotFound();
        $this->patchJson('/api/v1/articles/'.$article->slug, ['edit_version' => $article->edit_version], $headers)->assertNotFound();
        $this->deleteJson('/api/v1/articles/'.$article->slug, ['edit_version' => $article->edit_version], $headers)->assertNotFound();
    }
});

test('duplicate slugs stale edits and linked deletion return conflicts without writes', function () {
    $user = User::factory()->create();
    $headers = articleApiToken($user);
    $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertCreated();
    $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertConflict()->assertJsonPath('code', 'slug_conflict');
    $article = $user->articles()->sole();
    $this->patchJson('/api/v1/articles/api-article', ['edit_version' => 999, 'is_published' => true], $headers)->assertConflict();
    $this->deleteJson('/api/v1/articles/api-article', ['edit_version' => 999], $headers)->assertConflict();
    $article->forceFill(['zenn_path' => 'articles/source.md'])->save();
    $this->deleteJson('/api/v1/articles/api-article', ['edit_version' => $article->edit_version], $headers)->assertConflict()->assertJsonPath('code', 'github_linked');
    expect($article->fresh()->is_published)->toBeFalse()
        ->and(Activity::where('event', 'articles.updated')->count())->toBe(0)
        ->and(Activity::where('event', 'articles.deleted')->count())->toBe(0);
});

test('publishing is immediate while omitted publication fields and languages are preserved', function () {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create();
    $headers = articleApiToken($user);
    $article = $user->articles()->create(['slug' => 'scheduled', 'is_published' => true, 'published_at' => now()->addDay()]);
    $article->replaceTranslations(['en' => ['title' => 'Scheduled', 'content' => 'Body']]);
    $article->refresh();
    $this->patchJson('/api/v1/articles/scheduled', ['edit_version' => $article->edit_version, 'topics' => ['api']], $headers)->assertOk();
    expect($article->fresh()->published_at->isFuture())->toBeTrue();
    $this->patchJson('/api/v1/articles/scheduled', ['edit_version' => $article->fresh()->edit_version, 'is_published' => true], $headers)->assertOk();
    expect($article->fresh()->published_at->equalTo(now()))->toBeTrue();
    $this->patchJson('/api/v1/articles/scheduled', ['edit_version' => $article->fresh()->edit_version, 'is_published' => false], $headers)->assertOk();
    expect($article->fresh()->published_at)->toBeNull()->and($article->fresh()->is_published)->toBeFalse();
});

test('invalid inputs are rejected without saving or auditing', function (array $changes, string $field) {
    $user = User::factory()->create();
    $this->postJson('/api/v1/articles', array_replace_recursive(articleApiPayload(), $changes), articleApiToken($user))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($user->articles()->count())->toBe(0)->and(Activity::where('event', 'articles.created')->count())->toBe(0);
})->with([
    [['slug' => 'Bad_slug'], 'slug'],
    [['translations' => ['en' => ['title' => '']]], 'translations.en.title'],
    [['translations' => ['en' => ['content' => str_repeat('x', 1000001)]]], 'translations.en.content'],
    [['translations' => ['fr' => ['title' => 'Foreign', 'content' => 'Body']]], 'translations'],
    [['published_at' => '2030-01-01'], 'published_at'],
    [['published_at' => null], 'published_at'],
    [['user_id' => 999], 'user_id'],
    [['zenn_sha' => 'fake'], 'zenn_sha'],
    [['namespace' => 'sandbox'], 'namespace'],
    [['topics' => ['a', 'a']], 'topics.1'],
]);

test('GitHub linked updates preserve baselines and no-op edits create no revisions', function () {
    Http::preventStrayRequests();
    $user = User::factory()->create();
    $article = $user->articles()->create(['slug' => 'linked']);
    $article->replaceTranslations(['ja' => ['title' => 'Japanese version', 'content' => 'Original']]);
    $article->refresh();
    $baseline = app(RenderZennArticle::class)->localSha($article);
    $article->forceFill(['zenn_repository' => 'owner/repo', 'zenn_branch' => 'main', 'zenn_path' => 'articles/linked.md', 'zenn_sha' => 'remote-baseline', 'zenn_local_sha' => $baseline])->save();
    $headers = articleApiToken($user);
    $article->refresh();
    $revisionCount = ArticleRevision::count();
    $this->patchJson('/api/v1/articles/linked', [
        'edit_version' => $article->edit_version,
        'translations' => ['ja' => ['title' => 'Japanese version', 'content' => 'Original']],
    ], $headers)->assertOk()->assertJsonMissingPath('data.zenn_sha')->assertJsonMissingPath('data.sync_id');
    expect(ArticleRevision::count())->toBe($revisionCount)->and($article->fresh()->edit_version)->toBe($article->edit_version);
    $this->patchJson('/api/v1/articles/linked', [
        'edit_version' => $article->edit_version,
        'translations' => ['en' => ['title' => 'English version', 'content' => 'Translation']],
    ], $headers)->assertOk();
    expect(app(RenderZennArticle::class)->localSha($article->fresh()))->toBe($baseline);
    $this->patchJson('/api/v1/articles/linked', [
        'edit_version' => $article->fresh()->edit_version,
        'translations' => ['ja' => ['title' => 'Japanese edited', 'content' => 'Local edit']],
    ], $headers)->assertOk();
    expect($article->fresh()->zenn_local_sha)->toBe($baseline)->and($article->fresh()->zenn_sha)->toBe('remote-baseline');
    expect(app(RenderZennArticle::class)->localSha($article->fresh()))->not->toBe($baseline);
    $audit = Activity::where('event', 'articles.updated')->latest('id')->firstOrFail();
    expect($audit->causer_id)->toBe($user->id)->and($audit->toJson())->not->toContain('Local edit', 'Japanese edited', 'Bearer');
    Http::assertNothingSent();
});

test('API filters paginate and isolate publication and language', function () {
    $user = User::factory()->create();
    $one = $user->articles()->create(['title' => 'English', 'slug' => 'first', 'is_published' => true]);
    $one->replaceTranslations(['ja' => ['title' => 'Second language', 'content' => 'Body']]);
    $user->articles()->create(['title' => 'Draft', 'slug' => 'second']);
    $headers = articleApiToken($user);
    $this->getJson('/api/v1/articles?is_published=1&locale=ja&per_page=1', $headers)
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', 'first');
    $this->getJson('/api/v1/articles?per_page=101', $headers)->assertUnprocessable();
});

test('API Markdown preserves indentation blank lines and trailing newlines', function () {
    $body = "\n    indented code\n\ntext  \n\n";
    $payload = articleApiPayload();
    $payload['translations']['en']['content'] = $body;
    $this->postJson('/api/v1/articles', $payload, articleApiToken(User::factory()->create()))
        ->assertCreated()->assertJsonPath('data.translations.en.content', $body);
});

test('restricted and unverified accounts cannot use their existing tokens', function (array $attributes) {
    $user = User::factory()->create($attributes);
    $headers = articleApiToken($user);
    $this->getJson('/api/v1/articles', $headers)->assertForbidden();
    $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertForbidden();
})->with([
    [['is_sandbox' => true]], [['is_showcase_owner' => true]], [['email_verified_at' => null]],
]);

test('failed article saving rolls back content and creates no success audit', function () {
    $user = User::factory()->create();
    $headers = articleApiToken($user);
    Event::listen('eloquent.created: '.Article::class, function () {
        throw new RuntimeException('Storage unavailable');
    });
    try {
        $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertServerError();
        expect($user->articles()->count())->toBe(0)->and(Activity::where('event', 'articles.created')->count())->toBe(0);
    } finally {
        Event::forget('eloquent.created: '.Article::class);
    }
});

test('API publication changes the public page and feed visibility', function () {
    $user = User::factory()->create();
    $headers = articleApiToken($user);
    $created = $this->postJson('/api/v1/articles', articleApiPayload(), $headers)->assertCreated();
    $this->get('/p/api-article')->assertNotFound();
    $published = $this->patchJson('/api/v1/articles/api-article', [
        'edit_version' => $created->json('data.edit_version'), 'is_published' => true,
    ], $headers)->assertOk();
    $this->get('/p/api-article')->assertOk();
    $this->get('/rss.xml')->assertOk()->assertSee('api-article');
    $this->patchJson('/api/v1/articles/api-article', [
        'edit_version' => $published->json('data.edit_version'), 'is_published' => false,
    ], $headers)->assertOk();
    $this->get('/p/api-article')->assertNotFound();
    $this->get('/rss.xml')->assertDontSee('api-article');
    expect(Activity::where('event', 'articles.published')->count())->toBe(1)
        ->and(Activity::where('event', 'articles.unpublished')->count())->toBe(1);
});

test('API read and write limits are separate and scoped to the user', function () {
    $user = User::factory()->create();
    $headers = articleApiToken($user);
    for ($i = 0; $i < 30; $i++) {
        $this->postJson('/api/v1/articles', [], $headers)->assertUnprocessable();
    }
    $this->postJson('/api/v1/articles', [], $headers)->assertTooManyRequests();
    for ($i = 0; $i < 120; $i++) {
        $this->getJson('/api/v1/articles', $headers)->assertOk();
    }
    $this->getJson('/api/v1/articles', $headers)->assertTooManyRequests();
    $this->getJson('/api/v1/articles', articleApiToken(User::factory()->create()))->assertOk();
});

test('unauthenticated requests are limited without audit database writes', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/v1/articles')->assertUnauthorized();
    }
    $this->getJson('/api/v1/articles')->assertTooManyRequests();
    expect(Activity::count())->toBe(0);
});

test('GitHub import reports conflicts after an API edit rather than overwriting it', function () {
    config([
        'articles.zenn_publishers' => ['publisher'],
        'services.github_zenn' => ['repository' => 'owner/zenn', 'branch' => 'main', 'token' => 'server-token'],
    ]);
    $user = User::factory()->withUsername('publisher')->create();
    $article = $user->articles()->create(['slug' => 'linked-import']);
    $article->replaceTranslations(['ja' => ['title' => 'Initial', 'content' => 'Initial body']]);
    $article->refresh();
    $render = app(RenderZennArticle::class);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main', 'zenn_path' => 'articles/linked-import.md',
        'zenn_sha' => str_repeat('a', 40), 'zenn_local_sha' => $render->localSha($article),
    ])->save();
    $this->patchJson('/api/v1/articles/linked-import', [
        'edit_version' => $article->edit_version,
        'translations' => ['ja' => ['title' => 'Local API edit', 'content' => 'Keep local changes']],
    ], articleApiToken($user))->assertOk();
    $markdown = "---\ntitle: Remote edit\nemoji: x\ntype: tech\ntopics: []\npublished: false\ninkrail_id: {$article->sync_id}\n---\n\nRemote body\n";
    $sha = sha1('blob '.strlen($markdown)."\0".$markdown);
    Http::preventStrayRequests();
    Http::fake([
        'api.github.com/repos/owner/zenn/git/trees/main?recursive=1' => Http::response(['truncated' => false, 'tree' => [
            ['path' => 'articles/linked-import.md', 'type' => 'blob', 'mode' => '100644', 'sha' => $sha, 'size' => strlen($markdown)],
        ]]),
        'api.github.com/repos/owner/zenn/git/blobs/'.$sha => Http::response(['encoding' => 'base64', 'content' => base64_encode($markdown)]),
    ]);
    $result = app(ImportZennArticles::class)($user);
    expect($result['conflict'])->toBe(1)->and($article->fresh()->translations->firstWhere('locale', 'ja')->content)->toBe('Keep local changes');
});
