<?php

use App\Actions\Zenn\PushArticleToZenn;
use App\Actions\Zenn\RenderZennArticle;
use App\Models\Activity;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(LazilyRefreshDatabase::class);

const ZENN_READ = 'api.github.com/repos/owner/zenn/contents/articles/*.md?ref=head-sha';
const ZENN_GIT = 'api.github.com/repos/owner/zenn/git/';

beforeEach(function () {
    config([
        'articles.zenn_publishers' => ['publisher'],
        'services.github_zenn' => ['token' => 'secret-token', 'repository' => 'owner/zenn', 'branch' => 'main'],
    ]);
    Http::preventStrayRequests();
    $this->publisher = User::factory()->withUsername('publisher')->create();
});

function createZennArticle(User $owner, bool $isPublished = true): Article
{
    $article = $owner->articles()->create(['slug' => 'inkrail-sync', 'is_published' => $isPublished]);
    $article->replaceTranslations([
        'en' => ['title' => 'English title', 'content' => 'English body'],
        'ja' => ['title' => '日本語の題名', 'content' => '日本語の本文'],
    ]);

    return $article;
}

/**
 * Stubs for the Git Data API calls that make up the single sync commit.
 *
 * @return array<string, mixed>
 */
function zennGit(): array
{
    return [
        ZENN_GIT.'ref/heads/main' => Http::response(['object' => ['sha' => 'head-sha']]),
        ZENN_GIT.'commits/head-sha' => Http::response(['tree' => ['sha' => 'base-tree-sha']]),
        ZENN_GIT.'blobs' => fn (Request $request) => Http::response(['sha' => sha1('blob '.strlen(base64_decode($request['content']))."\0".base64_decode($request['content']))], 201),
        ZENN_GIT.'trees' => Http::response(['sha' => 'new-tree-sha'], 201),
        ZENN_GIT.'commits' => Http::response(['sha' => 'new-commit-sha'], 201),
        ZENN_GIT.'refs/heads/main' => Http::response([]),
    ];
}

/** @return list<Request> */
function pushedRequests(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->map(fn (array $pair): Request => $pair[0])->values()->all();
}

/** @return list<Request> */
function recordedCommits(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/git/commits'))
        ->map(fn (array $pair): Request => $pair[0])->values()->all();
}

/**
 * Repository path => file contents for everything written through the sync commit trees.
 *
 * @return array<string, string>
 */
function committedFiles(): array
{
    $blobs = [];
    foreach (Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs')) as [$request]) {
        $bytes = base64_decode($request['content']);
        $blobs[sha1('blob '.strlen($bytes)."\0".$bytes)] = $bytes;
    }

    $files = [];
    foreach (Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/trees')) as [$request]) {
        foreach ($request['tree'] as $entry) {
            $files[$entry['path']] = $entry['content'] ?? $blobs[$entry['sha']];
        }
    }

    return $files;
}

test('commits the Japanese version to the Zenn repository and records the action', function () {
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $commits = recordedCommits();
    expect($commits)->toHaveCount(1);
    expect($commits[0]->hasHeader('Authorization', 'Bearer secret-token'))->toBeTrue();
    expect($commits[0]['parents'])->toBe(['head-sha']);
    expect($commits[0]['tree'])->toBe('new-tree-sha');
    $refUpdate = Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH')->sole()[0];
    expect($refUpdate->url())->toEndWith('/git/refs/heads/main');
    expect($refUpdate['sha'])->toBe('new-commit-sha');
    expect($refUpdate['force'])->toBeFalse();
    $files = committedFiles();
    expect(array_keys($files))->toBe(['articles/inkrail-sync.md']);
    expect($files['articles/inkrail-sync.md'])->toBe(
        "---\ntitle: \"日本語の題名\"\nemoji: \"📝\"\ntype: \"tech\"\ntopics: []\npublished: true\ninkrail_id: \"{$article->sync_id}\"\n---\n\n日本語の本文\n"
    );
    $this->assertDatabaseHas('articles', [
        'id' => $article->id,
        'zenn_repository' => 'owner/zenn',
        'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync.md',
        'zenn_sha' => sha1('blob '.strlen($files['articles/inkrail-sync.md'])."\0".$files['articles/inkrail-sync.md']),
    ]);
    $event = Activity::inLog('security')->where('event', 'article.zenn_pushed')->sole();
    expect($event->subject_id)->toBe($article->id);
    expect($event->properties->all())->not->toHaveKey('content');
});

test('updates the existing Zenn file with its blob sha', function () {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'old-sha',
    ])->save();
    Http::fake([
        ZENN_READ => Http::response(['sha' => 'old-sha']),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))->assertRedirect();

    expect(recordedCommits())->toHaveCount(1);
    expect(array_keys(committedFiles()))->toBe(['articles/inkrail-sync-0a1b2c3d.md']);
});

test('reloads the destination and baseline before pushing a stale article instance', function () {
    $article = createZennArticle($this->publisher);
    $stale = $article->fresh();
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'latest-baseline-sha',
    ])->save();
    Http::fake([
        ZENN_READ => Http::response(['sha' => 'latest-baseline-sha']),
        ...zennGit(),
    ]);

    app(PushArticleToZenn::class)($stale);

    expect(recordedCommits())->toHaveCount(1);
    expect(array_keys(committedFiles()))->toBe(['articles/inkrail-sync-0a1b2c3d.md']);
});

test('does not commit when the Zenn file already has the same content', function () {
    $article = createZennArticle($this->publisher);
    $markdown = "---\ntitle: \"日本語の題名\"\nemoji: \"📝\"\ntype: \"tech\"\ntopics: []\npublished: true\ninkrail_id: \"{$article->sync_id}\"\n---\n\n日本語の本文\n";
    $sha = sha1('blob '.strlen($markdown)."\0".$markdown);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => $sha,
    ])->save();
    Http::fake([
        ZENN_READ => Http::response(['sha' => $sha]),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.message', __('The GitHub repository is already up to date.'));

    expect(pushedRequests())->toBeEmpty();
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => sha1('blob '.strlen($markdown)."\0".$markdown)]);
});

test('sends an unpublished article as a Zenn draft', function () {
    $article = createZennArticle($this->publisher, isPublished: false);
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))->assertRedirect();

    expect(array_values(committedFiles())[0])->toContain("published: false\n");
});

test('keeps the linked file and identity after the local slug changes', function () {
    $article = createZennArticle($this->publisher);
    $identity = $article->sync_id;
    Http::fake([
        ZENN_READ => Http::sequence()->push([], 404)->pushResponse(fn () => Http::response(['sha' => $article->fresh()->zenn_sha])),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');
    $article->refresh();
    $originalPath = $article->zenn_path;
    $article->update(['slug' => 'renamed-local-article']);
    $article->replaceTranslations(['ja' => ['title' => '更新した題名', 'content' => '更新した本文']]);

    $this->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(2);
    expect(array_keys(committedFiles()))->toBe([$originalPath]);
    expect(committedFiles()[$originalPath])->toContain("inkrail_id: \"{$identity}\"", '更新した本文');
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'sync_id' => $identity, 'zenn_path' => $originalPath]);
});

test('refuses to overwrite a linked file changed or deleted on GitHub', function (?string $remoteSha, bool $recreate) {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'last-synced-sha',
    ])->save();
    Http::fake([ZENN_READ => Http::response(['sha' => $remoteSha], $remoteSha === null ? 404 : 200), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article).($recreate ? '?recreate=1' : ''))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(pushedRequests())->toBeEmpty();
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_sha' => 'last-synced-sha']);
    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->exists())->toBeFalse();
    expect(Activity::inLog('security')->where('event', 'article.zenn_push_failed')->count())->toBe(1);
})->with([
    'changed' => ['externally-edited-sha', false],
    'changed even when recreating is requested' => ['externally-edited-sha', true],
    'deleted' => [null, false],
]);

test('offers to create the file again when the linked file was deleted on GitHub', function () {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'last-synced-sha',
    ])->save();
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $response = $this->actingAs($this->publisher)->withHeader('Accept', 'text/event-stream')
        ->post(route('articles.zenn.push', $article))->assertOk();

    expect($response->streamedContent())->toContain('"status":"failed"', '"code":"remote_missing"');
    expect(pushedRequests())->toBeEmpty();
});

test('creates a deleted linked file again at the same path when confirmed', function () {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'last-synced-sha',
    ])->save();
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article).'?recreate=1')
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    $files = committedFiles();
    expect(array_keys($files))->toBe(['articles/inkrail-sync-0a1b2c3d.md']);
    $this->assertDatabaseHas('articles', [
        'id' => $article->id,
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md',
        'zenn_sha' => sha1('blob '.strlen($files['articles/inkrail-sync-0a1b2c3d.md'])."\0".$files['articles/inkrail-sync-0a1b2c3d.md']),
    ]);
    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->sole()->properties['recreated'])->toBeTrue();
});

test('restores the article and its images in one commit after the repository was reset', function () {
    Storage::fake(ArticleImage::disk());
    $bytes = UploadedFile::fake()->image('example.png')->getContent();
    $filename = hash('sha256', $bytes).'.png';
    Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![image](/images/{$filename})"]]);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'pre-reset-sha',
    ])->save();
    Http::fake([
        ZENN_READ => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response([], 404),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article).'?recreate=1')
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    expect(array_keys(committedFiles()))->toEqualCanonicalizing(['articles/inkrail-sync-0a1b2c3d.md', 'images/'.$filename]);
});

test('refuses to send a linked article to a different repository or branch', function (string $setting, string $value) {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'old-sha',
    ])->save();
    config(["services.github_zenn.{$setting}" => $value]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    Http::assertNothingSent();
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main', 'zenn_sha' => 'old-sha']);
})->with(['repository' => ['repository', 'owner/another-repo'], 'branch' => ['branch', 'develop']]);

test('detects remote changes even when the latest remote content matches the local content', function () {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'previous-baseline-sha',
    ])->save();
    $markdown = "---\ntitle: \"日本語の題名\"\nemoji: \"📝\"\ntype: \"tech\"\ntopics: []\npublished: true\ninkrail_id: \"{$article->sync_id}\"\n---\n\n日本語の本文\n";
    Http::fake([ZENN_READ => Http::response(['sha' => sha1('blob '.strlen($markdown)."\0".$markdown)]), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(pushedRequests())->toBeEmpty();
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_sha' => 'previous-baseline-sha']);
    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->exists())->toBeFalse();
});

test('keeps the baseline when GitHub rejects the branch update after the file was checked', function () {
    $article = createZennArticle($this->publisher);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'last-synced-sha',
    ])->save();
    Http::fake([
        ZENN_READ => Http::response(['sha' => 'last-synced-sha']),
        ...zennGit(),
        ZENN_GIT.'refs/heads/main' => Http::response(['message' => 'Update is not a fast forward'], 422),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_sha' => 'last-synced-sha']);
    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->exists())->toBeFalse();
});

test('does not adopt a colliding legacy export even when its content matches', function () {
    $article = createZennArticle($this->publisher);
    $legacyMarkdown = "---\ntitle: \"日本語の題名\"\nemoji: \"📝\"\ntype: \"tech\"\ntopics: []\npublished: true\n---\n\n日本語の本文\n";
    $legacySha = sha1('blob '.strlen($legacyMarkdown)."\0".$legacyMarkdown);
    Http::fake([
        ZENN_READ => Http::sequence()->push(['sha' => $legacySha])->push([], 404),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    $files = committedFiles();
    expect($files)->toHaveCount(1);
    $path = array_key_first($files);
    expect($files[$path])->toContain("inkrail_id: \"{$article->sync_id}\"");
    expect($path)->toMatch('#^articles/inkrail-sync-[0-9a-f]{8}\.md$#');
    $reads = Http::recorded(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), '/contents/'))->values();
    expect($reads)->toHaveCount(2);
    expect($reads[0][0]->url())->not->toContain("/contents/{$path}?");
    expect($reads[1][0]->url())->toContain("/contents/{$path}?");
});

test('stops without writing after repeated filename collisions', function () {
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_READ => Http::response(['sha' => 'unknown-content-sha']), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(pushedRequests())->toBeEmpty();
    Http::assertSentCount(11);
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_path' => null, 'zenn_sha' => null]);
});

test('a new article gets its own destination when another article has the same old slug', function () {
    $existingArticle = $this->publisher->articles()->create(['slug' => 'inkrail-sync']);
    $existingArticle->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => 'old-sha',
    ])->save();
    $existingArticle->update(['slug' => 'renamed-original']);
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    expect($article->fresh()->zenn_path)->not->toBe($existingArticle->zenn_path);
    expect($article->sync_id)->not->toBe($existingArticle->sync_id);
});

test('forbids a user who is not a configured publisher', function () {
    $user = User::factory()->create(['email' => 'other@example.com']);
    $article = createZennArticle($user);

    $this->actingAs($user)->post(route('articles.zenn.push', $article))->assertForbidden();

    Http::assertNothingSent();
});

test("forbids a publisher from sending another user's article", function () {
    $article = createZennArticle(User::factory()->create());

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))->assertForbidden();

    Http::assertNothingSent();
});

test('redirects a guest to the login page', function () {
    $article = createZennArticle($this->publisher);

    $this->post(route('articles.zenn.push', $article))->assertRedirect(route('login'));

    Http::assertNothingSent();
});

test('reports an error and records the failure when GitHub rejects the commit', function () {
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit(), ZENN_GIT.'ref/heads/main' => Http::response(['message' => 'Bad credentials'], 401)]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->exists())->toBeFalse();
    $failure = Activity::inLog('security')->where('event', 'article.zenn_push_failed')->sole();
    expect(json_encode($failure->properties))->not->toContain('secret-token');
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_path' => null, 'zenn_sha' => null]);
});

test('reports an error without calling GitHub when the article has no Japanese version', function () {
    $article = $this->publisher->articles()->create(['slug' => 'english-only']);
    $article->replaceTranslations(['en' => ['title' => 'Only English', 'content' => 'Body']]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    Http::assertNothingSent();
});

test('reports an error without calling GitHub when the repository is not configured', function () {
    config(['services.github_zenn.token' => null]);
    $article = createZennArticle($this->publisher);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    Http::assertNothingSent();
});

test('shows the send action only to publishers', function () {
    config(['inertia.ssr.enabled' => false]);
    $article = createZennArticle($this->publisher);
    $stranger = User::factory()->create(['email' => 'other@example.com']);

    $this->actingAs($this->publisher)->get(route('articles.show', $article))
        ->assertInertia(fn (Assert $page) => $page->where('canPushToZenn', true));

    $strangerArticle = $stranger->articles()->create(['slug' => 'stranger-article']);
    $strangerArticle->replaceTranslations(['ja' => ['title' => 'x', 'content' => 'y']]);
    $this->actingAs($stranger)->get(route('articles.show', $strangerArticle))
        ->assertInertia(fn (Assert $page) => $page->where('canPushToZenn', false));
});

test('streams github save progress without exposing credentials or content', function () {
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $response = $this->actingAs($this->publisher)->withHeader('Accept', 'text/event-stream')
        ->post(route('articles.zenn.push', $article))->assertOk();
    $content = $response->streamedContent();

    expect($content)->toContain('event: request', 'HTTP 201', 'event: result', 'Saved to GitHub.')
        ->not->toContain('secret-token', '日本語の本文', 'Authorization');
    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->count())->toBe(1);
});

test('streams a terminal failure when github rejects a save', function () {
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_GIT.'ref/heads/main' => Http::response([], 403)]);

    $response = $this->actingAs($this->publisher)->withHeader('Accept', 'text/event-stream')
        ->post(route('articles.zenn.push', $article))->assertOk();

    expect($response->streamedContent())->toContain('HTTP 403', '"status":"failed"')
        ->not->toContain('secret-token');
    expect(Activity::inLog('security')->where('event', 'article.zenn_push_failed')->count())->toBe(1);
});

test('does not stream github details to another article owner', function () {
    $article = createZennArticle(User::factory()->create());
    Http::fake();

    $this->actingAs($this->publisher)->withHeader('Accept', 'text/event-stream')
        ->post(route('articles.zenn.push', $article))->assertForbidden();

    Http::assertNothingSent();
});

test('commits the article and its referenced images once in a single commit, ignoring code and external images', function (bool $coverOnly) {
    Storage::fake(ArticleImage::disk());
    $bytes = UploadedFile::fake()->image('example.png')->getContent();
    $filename = hash('sha256', $bytes).'.png';
    Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);
    $article = createZennArticle($this->publisher);
    $content = "![one](/images/{$filename})\n![two][same]\n\n[same]: /images/{$filename}\n\n".'`![code](/images/missing.png)`'."\n\n![external](https://example.com/image.png)";
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => $content]]);
    $article->update(['eyecatch' => $filename]);
    if ($coverOnly) {
        $content = 'Cover only, with no inline images.';
        $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => $content]]);
    }
    Http::fake([
        ZENN_READ => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response([], 404),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs')))->toHaveCount(1);
    $files = committedFiles();
    expect($files)->toHaveCount(2);
    expect($files['images/'.$filename])->toBe($bytes);
    expect(collect($files)->first(fn (string $file, string $path): bool => str_starts_with($path, 'articles/')))->toContain($content);
    expect($article->fresh()->zenn_sha)->not->toBeNull();
})->with(['cover and body' => false, 'cover only' => true]);

test('repairs missing images even when article content is unchanged', function (bool $remoteExists) {
    Storage::fake(ArticleImage::disk());
    $bytes = UploadedFile::fake()->image('example.png')->getContent();
    $filename = hash('sha256', $bytes).'.png';
    Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![image](/images/{$filename})"]]);
    $sha = app(RenderZennArticle::class)->localSha($article->fresh());
    $article->forceFill(['zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main', 'zenn_path' => 'articles/existing.md', 'zenn_sha' => $sha])->save();
    Http::fake([
        ZENN_READ => Http::response(['sha' => $sha]),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response(
            ['type' => 'file', 'size' => strlen($bytes), 'sha' => sha1('blob '.strlen($bytes)."\0".$bytes)], $remoteExists ? 200 : 404
        ),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.message', __($remoteExists ? 'The GitHub repository is already up to date.' : 'Saved to GitHub.'));

    expect(recordedCommits())->toHaveCount($remoteExists ? 0 : 1);
    expect(array_keys(committedFiles()))->toBe($remoteExists ? [] : ['images/'.$filename]);
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_sha' => $sha]);
})->with(['missing image' => false, 'existing identical image' => true]);

test('does not write an article when a repository image cannot be safely synced', function (string $failure) {
    Storage::fake(ArticleImage::disk());
    $bytes = $failure === 'oversized' ? str_repeat('x', 3_000_001) : UploadedFile::fake()->image('example.png')->getContent();
    $filename = hash('sha256', $bytes).'.png';
    if ($failure !== 'missing') {
        Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $failure === 'damaged' ? 'damaged' : $bytes);
    }
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![image](/images/{$filename})"]]);
    Http::fake([
        ZENN_READ => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response(
            ['type' => 'file', 'size' => strlen($bytes), 'sha' => 'different-sha'], $failure === 'conflict' ? 200 : 404
        ),
        ...zennGit(),
        ...($failure === 'upload rejected' ? [ZENN_GIT.'blobs' => Http::response([], 403)] : []),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(recordedCommits())->toBeEmpty();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_sha' => null, 'zenn_path' => null]);
})->with(['missing', 'oversized', 'damaged', 'conflict', 'upload rejected']);

test('keeps valid repository-only images without requiring a local copy', function (string $path) {
    Storage::fake(ArticleImage::disk());
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![image](/images/{$path})"]]);
    Http::fake([
        ZENN_READ => Http::response([], 404), ...zennGit(),
        'api.github.com/repos/owner/zenn/contents/images/'.$path.'?ref=head-sha' => Http::response(['type' => 'file', 'size' => 100, 'sha' => 'remote-image-sha']),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    expect(array_keys(committedFiles()))->toHaveCount(1)->each->toStartWith('articles/');
})->with(['nested' => 'imported/photo.jpeg', 'encoded name' => 'imported/photo%20one.jpeg', 'unicode' => '%E7%94%BB%E5%83%8F.png']);

test('rejects invalid repository images before committing', function (string $url, array $remote) {
    Storage::fake(ArticleImage::disk());
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![image]({$url})"]]);
    Http::fake([
        ZENN_READ => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response($remote),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(pushedRequests())->toBeEmpty();
})->with([
    'unsupported extension' => ['/images/image.svg', []],
    'traversal' => ['/images/../private.png', []],
    'encoded traversal' => ['/images/%2e%2e/private.png', []],
    'backslash' => ['/images/folder%5cprivate.png', []],
    'remote oversized' => ['/images/image.png', ['type' => 'file', 'size' => 3_000_001]],
    'remote directory' => ['/images/image.png', ['type' => 'dir', 'size' => 100]],
]);

test('checks all images before uploading any of them', function () {
    Storage::fake(ArticleImage::disk());
    $bytes = UploadedFile::fake()->image('example.png')->getContent();
    $filename = hash('sha256', $bytes).'.png';
    Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![first](/images/{$filename})\n![missing](/images/missing.png)"]]);
    Http::fake([
        ZENN_READ => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response([], 404),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(pushedRequests())->toBeEmpty();
    $this->assertDatabaseHas('articles', ['id' => $article->id, 'zenn_sha' => null]);
});

test('sends many images and the article as exactly one commit and one branch update', function () {
    Storage::fake(ArticleImage::disk());
    $content = '';
    $images = [];
    foreach (range(1, 5) as $number) {
        $bytes = UploadedFile::fake()->image("example-{$number}.png", $number * 10, $number * 10)->getContent();
        $filename = hash('sha256', $bytes).'.png';
        Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);
        $images['images/'.$filename] = $bytes;
        $content .= "![image {$number}](/images/{$filename})\n";
    }
    $article = createZennArticle($this->publisher);
    $article->replaceTranslations(['ja' => ['title' => '画像', 'content' => $content]]);
    Http::fake([
        ZENN_READ => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response([], 404),
        ...zennGit(),
    ]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(recordedCommits())->toHaveCount(1);
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/trees')))->toHaveCount(1);
    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH'))->toHaveCount(1);
    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'PUT'))->toBeEmpty();
    $files = committedFiles();
    expect($files)->toHaveCount(6);
    foreach ($images as $path => $bytes) {
        expect($files[$path])->toBe($bytes);
    }
});

test('reads existence checks from the pinned head commit rather than the moving branch', function () {
    $article = createZennArticle($this->publisher);
    Http::fake([ZENN_READ => Http::response([], 404), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), '/contents/') && str_contains($request->url(), 'ref=main'));
});

test('records recreated only when a missing file was actually created again', function () {
    $article = createZennArticle($this->publisher);
    $markdown = "---\ntitle: \"日本語の題名\"\nemoji: \"📝\"\ntype: \"tech\"\ntopics: []\npublished: true\ninkrail_id: \"{$article->sync_id}\"\n---\n\n日本語の本文\n";
    $sha = sha1('blob '.strlen($markdown)."\0".$markdown);
    $article->forceFill([
        'zenn_repository' => 'owner/zenn', 'zenn_branch' => 'main',
        'zenn_path' => 'articles/inkrail-sync-0a1b2c3d.md', 'zenn_sha' => $sha,
    ])->save();
    Http::fake([ZENN_READ => Http::response(['sha' => $sha]), ...zennGit()]);

    $this->actingAs($this->publisher)->post(route('articles.zenn.push', $article).'?recreate=1')
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(Activity::inLog('security')->where('event', 'article.zenn_pushed')->sole()->properties['recreated'])->toBeFalse();
    expect(recordedCommits())->toBeEmpty();
});
