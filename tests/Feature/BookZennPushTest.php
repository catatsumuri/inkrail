<?php

use App\Actions\Zenn\RenderZennBook;
use App\Models\Activity;
use App\Models\ArticleImage;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

const BOOK_ZENN_DIR = 'api.github.com/repos/owner/zenn/contents/books/zenn-push-book-01?ref=head-sha';
const BOOK_ZENN_GIT = 'api.github.com/repos/owner/zenn/git/';

beforeEach(function () {
    config([
        'articles.zenn_publishers' => ['publisher'],
        'inertia.ssr.enabled' => false,
        'services.github_zenn' => ['token' => 'secret-token', 'repository' => 'owner/zenn', 'branch' => 'main'],
    ]);
    Http::preventStrayRequests();
    $this->publisher = User::factory()->withUsername('publisher')->create();
});

function sendableBook(User $owner, array $attributes = []): Book
{
    $book = Book::factory()->for($owner)->create([
        'slug' => 'zenn-push-book-01', 'topics' => ['zenn'], 'is_published' => false, 'price' => 0, ...$attributes,
    ]);
    $book->translations()->delete();
    $book->translations()->create(['locale' => 'ja', 'title' => '日本語の本', 'summary' => '紹介']);
    $book->translations()->create(['locale' => 'en', 'title' => 'English book', 'summary' => 'Summary']);
    bookChapter($book, 'intro', '導入', '導入の本文');
    bookChapter($book, 'details', '詳細', '詳細の本文');

    return $book->refresh();
}

function bookChapter(Book $book, string $slug, string $title, string $content): BookChapter
{
    $chapter = $book->chapters()->create(['slug' => $slug]);
    $chapter->replaceTranslations(['ja' => ['title' => $title, 'content' => $content]]);

    return $chapter;
}

/** @return array<string, mixed> */
function bookZennGit(): array
{
    return [
        BOOK_ZENN_GIT.'ref/heads/main' => Http::response(['object' => ['sha' => 'head-sha']]),
        BOOK_ZENN_GIT.'commits/head-sha' => Http::response(['tree' => ['sha' => 'base-tree-sha']]),
        BOOK_ZENN_GIT.'blobs' => fn (Request $request) => Http::response(['sha' => sha1('blob '.strlen(base64_decode($request['content']))."\0".base64_decode($request['content']))], 201),
        BOOK_ZENN_GIT.'trees' => Http::response(['sha' => 'new-tree-sha'], 201),
        BOOK_ZENN_GIT.'commits' => Http::response(['sha' => 'new-commit-sha'], 201),
        BOOK_ZENN_GIT.'refs/heads/main' => Http::response([]),
    ];
}

/** Replace the HTTP fake, and with it the recorded requests, between the phases of a test. */
function freshHttp(array $stubs): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}

function blobShaOf(string $contents): string
{
    return sha1('blob '.strlen($contents)."\0".$contents);
}

/** The directory listing GitHub returns when the given files (path => contents) are on the branch. */
function remoteListing(array $files): mixed
{
    return Http::response(array_map(
        fn (string $path, string $contents): array => ['type' => 'file', 'path' => $path, 'sha' => blobShaOf($contents)],
        array_keys($files), array_values($files),
    ));
}

/** @return array<string, string> */
function renderedFiles(Book $book): array
{
    return app(RenderZennBook::class)($book->fresh())['files'];
}

/** @return list<Request> */
function bookCommits(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/git/commits'))
        ->map(fn (array $pair): Request => $pair[0])->values()->all();
}

/** @return list<Request> */
function bookWrites(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->map(fn (array $pair): Request => $pair[0])->values()->all();
}

/** @return array<string, array{content?: string, sha?: ?string}> Repository path => tree entry of the sync commit. */
function committedTreeEntries(): array
{
    $entries = [];
    foreach (Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/trees')) as [$request]) {
        foreach ($request['tree'] as $entry) {
            $entries[$entry['path']] = $entry;
        }
    }

    return $entries;
}

function pushBook(mixed $test, Book $book, string $query = ''): mixed
{
    return $test->actingAs($test->publisher)->post(route('books.zenn.push', $book).$query);
}

test('commits the whole book in one commit and remembers the files', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);

    pushBook($this, $book)->assertRedirect()->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $commits = bookCommits();
    expect($commits)->toHaveCount(1)
        ->and($commits[0]->hasHeader('Authorization', 'Bearer secret-token'))->toBeTrue()
        ->and($commits[0]['parents'])->toBe(['head-sha'])
        ->and($commits[0]['message'])->toBe('docs: sync book zenn-push-book-01 from InkRail');
    $refUpdate = Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH')->sole()[0];
    expect($refUpdate['sha'])->toBe('new-commit-sha')->and($refUpdate['force'])->toBeFalse();

    $files = renderedFiles($book);
    $entries = committedTreeEntries();
    expect(array_keys($entries))->toBe(array_keys($files))
        ->and(array_keys($files))->toBe(['books/zenn-push-book-01/config.yaml', 'books/zenn-push-book-01/intro.md', 'books/zenn-push-book-01/details.md']);
    foreach ($files as $path => $contents) {
        expect($entries[$path]['content'])->toBe($contents);
        $this->assertDatabaseHas('book_github_files', ['book_id' => $book->id, 'repository' => 'owner/zenn', 'branch' => 'main', 'path' => $path, 'remote_sha' => blobShaOf($contents)]);
    }
    $event = Activity::inLog('security')->where('event', 'book.zenn_pushed')->sole();
    expect($event->subject_id)->toBe($book->id)->and($event->properties->all())->not->toHaveKey('content');
});

test('does not commit when the repository already has the same files', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);

    freshHttp([BOOK_ZENN_DIR => remoteListing(renderedFiles($book)), ...bookZennGit()]);
    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.message', __('The GitHub repository is already up to date.'));

    expect(bookCommits())->toBeEmpty();
});

test('sends only the files that changed, including a new chapter order in config.yaml', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);
    $before = renderedFiles($book);

    $book->chapters()->where('slug', 'details')->first()->replaceTranslations(['ja' => ['title' => '詳細', 'content' => '書き換えた本文']]);
    $book->chapters()->where('slug', 'intro')->update(['position' => 3]);
    freshHttp([BOOK_ZENN_DIR => remoteListing($before), ...bookZennGit()]);
    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $entries = committedTreeEntries();
    expect($entries['books/zenn-push-book-01/details.md']['content'])->toContain('書き換えた本文')
        ->and($entries['books/zenn-push-book-01/config.yaml']['content'])->toContain("  - \"details\"\n  - \"intro\"\n")
        ->and($entries)->not->toHaveKey('books/zenn-push-book-01/intro.md');
});

test('deletes the files of removed chapters but never files InkRail did not send', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);
    $before = renderedFiles($book);

    $book->chapters()->where('slug', 'details')->first()->delete();
    $remote = [...$before, 'books/zenn-push-book-01/notes.md' => 'my own notes'];
    freshHttp([BOOK_ZENN_DIR => remoteListing($remote), ...bookZennGit()]);
    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $entries = committedTreeEntries();
    expect($entries['books/zenn-push-book-01/details.md']['sha'])->toBeNull()
        ->and(array_key_exists('sha', $entries['books/zenn-push-book-01/details.md']))->toBeTrue()
        ->and($entries)->not->toHaveKey('books/zenn-push-book-01/notes.md')
        ->and($entries['books/zenn-push-book-01/config.yaml']['content'])->not->toContain('details');
    $this->assertDatabaseMissing('book_github_files', ['book_id' => $book->id, 'path' => 'books/zenn-push-book-01/details.md']);
    $this->assertDatabaseHas('book_github_files', ['book_id' => $book->id, 'path' => 'books/zenn-push-book-01/intro.md']);
});

test('refuses to overwrite a file changed or deleted on GitHub', function (string $problem, bool $recreate) {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);
    $files = renderedFiles($book);
    $book->chapters()->where('slug', 'intro')->first()->replaceTranslations(['ja' => ['title' => '導入', 'content' => '変更後']]);
    $remote = $files;
    if ($problem === 'changed') {
        $remote['books/zenn-push-book-01/intro.md'] = 'edited on GitHub';
    } else {
        unset($remote['books/zenn-push-book-01/intro.md']);
    }
    freshHttp([BOOK_ZENN_DIR => remoteListing($remote), ...bookZennGit()]);

    pushBook($this, $book, $recreate ? '?recreate=1' : '')->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(bookWrites())->toBeEmpty();
    expect(Activity::inLog('security')->where('event', 'book.zenn_push_failed')->count())->toBe(1);
})->with([
    'changed' => ['changed', false],
    'changed even when recreating is requested' => ['changed', true],
    'deleted' => ['deleted', false],
]);

test('creates a deleted file again when it is confirmed', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);
    $remote = renderedFiles($book);
    unset($remote['books/zenn-push-book-01/intro.md']);
    freshHttp([BOOK_ZENN_DIR => remoteListing($remote), ...bookZennGit()]);

    pushBook($this, $book, '?recreate=1')->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(bookCommits())->toHaveCount(1)
        ->and(array_keys(committedTreeEntries()))->toBe(['books/zenn-push-book-01/intro.md']);
    expect(Activity::inLog('security')->where('event', 'book.zenn_pushed')->latest('id')->first()->properties['recreated'])->toBeTrue();
});

test('does not adopt files that already exist for a book InkRail never sent', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => remoteListing(['books/zenn-push-book-01/config.yaml' => 'title: "someone else"']), ...bookZennGit()]);

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect(bookWrites())->toBeEmpty();
    $this->assertDatabaseCount('book_github_files', 0);
});

test('sends the images of the chapters in the same commit', function () {
    Storage::fake(ArticleImage::disk());
    $bytes = UploadedFile::fake()->image('example.png')->getContent();
    $filename = hash('sha256', $bytes).'.png';
    Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);
    $book = sendableBook($this->publisher);
    $book->chapters()->where('slug', 'intro')->first()->replaceTranslations(['ja' => ['title' => '導入', 'content' => "![図](/images/{$filename})"]]);
    Http::fake([
        BOOK_ZENN_DIR => Http::response([], 404),
        'api.github.com/repos/owner/zenn/contents/images/*?ref=head-sha' => Http::response([], 404),
        ...bookZennGit(),
    ]);

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(bookCommits())->toHaveCount(1)
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs')))->toHaveCount(1)
        ->and(committedTreeEntries())->toHaveCount(4);
});

test('refuses books that cannot be sent without calling GitHub', function (array $attributes, bool $withJapanese) {
    $book = sendableBook($this->publisher, $attributes);
    if (! $withJapanese) {
        $book->translations()->where('locale', 'ja')->delete();
    }
    Http::fake();

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'error');

    Http::assertNothingSent();
    expect(Activity::inLog('security')->where('event', 'book.zenn_push_failed')->count())->toBe(1);
})->with([
    'published' => [['is_published' => true], true],
    'paid' => [['price' => 1000], true],
    'no Japanese version' => [[], false],
]);

test('refuses to send when the repository is not configured', function () {
    config(['services.github_zenn.token' => '']);
    $book = sendableBook($this->publisher);
    Http::fake();

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'error');

    Http::assertNothingSent();
});

test('refuses to send a linked book to a different repository or branch', function (string $setting, string $value) {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);
    config(["services.github_zenn.{$setting}" => $value]);
    freshHttp([]);

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'error');

    Http::assertNothingSent();
})->with([['repository', 'owner/other'], ['branch', 'develop']]);

test('only a configured publisher can send their own book', function () {
    $book = sendableBook($this->publisher);
    Http::fake();

    $this->actingAs(User::factory()->withUsername('someone')->create())->post(route('books.zenn.push', $book))->assertForbidden();
    $this->actingAs(User::factory()->withUsername('publisher-two')->create())->post(route('books.zenn.push', $book))->assertForbidden();
    config(['articles.zenn_publishers' => ['publisher', 'second']]);
    $this->actingAs(User::factory()->withUsername('second')->create())->post(route('books.zenn.push', $book))->assertForbidden();
    auth()->logout();
    $this->post(route('books.zenn.push', $book))->assertRedirect(route('login'));

    Http::assertNothingSent();
});

test('the book page offers the send action only to publishers and explains what blocks it', function () {
    $book = sendableBook($this->publisher, ['price' => 500]);

    $this->actingAs($this->publisher)->get(route('books.show', $book))
        ->assertInertia(fn ($page) => $page->where('canPushToZenn', true)->where('zennBlocker', 'Only unpublished, free books can be sent to Zenn for now.'));
    $this->actingAs(User::factory()->create())->get(route('books.show', $book))->assertForbidden();

    $free = sendableBook($this->publisher, ['slug' => 'zenn-push-book-02']);
    $this->actingAs($this->publisher)->get(route('books.show', $free))
        ->assertInertia(fn ($page) => $page->where('canPushToZenn', true)->where('zennBlocker', null));
});

test('streams the progress without exposing credentials or content', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);

    $content = $this->actingAs($this->publisher)->withHeader('Accept', 'text/event-stream')
        ->post(route('books.zenn.push', $book))->assertOk()->streamedContent();

    expect($content)->toContain('event: request', 'HTTP 201', 'event: result', 'Saved to GitHub.')
        ->not->toContain('secret-token', '導入の本文', 'Authorization');
    expect(Activity::inLog('security')->where('event', 'book.zenn_pushed')->count())->toBe(1);
});

test('streams a terminal failure when GitHub rejects the request', function () {
    $book = sendableBook($this->publisher);
    Http::fake([BOOK_ZENN_GIT.'ref/heads/main' => Http::response([], 403)]);

    $content = $this->actingAs($this->publisher)->withHeader('Accept', 'text/event-stream')
        ->post(route('books.zenn.push', $book))->assertOk()->streamedContent();

    expect($content)->toContain('HTTP 403', '"status":"failed"', 'The book could not be saved to GitHub.')->not->toContain('secret-token');
    expect(Activity::inLog('security')->where('event', 'book.zenn_push_failed')->count())->toBe(1);
});

test('the slug of a book that was sent cannot be changed', function () {
    $book = sendableBook($this->publisher);
    $payload = ['title' => '日本語の本', 'toc_depth' => 2, 'price' => 0];
    $this->actingAs($this->publisher)->patch(route('books.update', $book), [...$payload, 'slug' => 'before-sending-01'])->assertSessionHasNoErrors();
    expect($book->fresh()->slug)->toBe('before-sending-01');
    $this->actingAs($this->publisher)->patch(route('books.update', $book), [...$payload, 'slug' => 'zenn-push-book-01']);

    $book->refresh();
    Http::fake([
        'api.github.com/repos/owner/zenn/contents/books/zenn-push-book-01?ref=head-sha' => Http::response([], 404),
        ...bookZennGit(),
    ]);
    pushBook($this, $book);

    $this->actingAs($this->publisher)->get(route('books.edit', $book))->assertInertia(fn ($page) => $page->where('slugLocked', true));
    $this->actingAs($this->publisher)->patch(route('books.update', $book), [...$payload, 'slug' => 'changed-after-send'])->assertSessionHasErrors('slug');
    $this->actingAs($this->publisher)->patch(route('books.update', $book), [...$payload, 'title' => 'Renamed', 'slug' => 'zenn-push-book-01'])->assertSessionHasNoErrors();
    expect($book->fresh()->slug)->toBe('zenn-push-book-01');
});

function storedBookCover(string $extension = 'png'): array
{
    Storage::fake(ArticleImage::disk());
    $bytes = UploadedFile::fake()->image("cover.{$extension}")->getContent();
    $filename = hash('sha256', $bytes).'.'.$extension;
    Storage::disk(ArticleImage::disk())->put('article-images/'.$filename, $bytes);

    return [$filename, $bytes];
}

test('sends the cover as cover.png next to config.yaml and remembers it', function () {
    [$filename, $bytes] = storedBookCover();
    $book = sendableBook($this->publisher, ['cover' => $filename]);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'success');

    $entries = committedTreeEntries();
    expect($entries)->toHaveKey('books/zenn-push-book-01/cover.png')
        ->and($entries['books/zenn-push-book-01/cover.png'])->toHaveKey('sha')->not->toHaveKey('content')
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs')))->toHaveCount(1);
    $this->assertDatabaseHas('book_github_files', ['book_id' => $book->id, 'path' => 'books/zenn-push-book-01/cover.png', 'remote_sha' => blobShaOf($bytes)]);

    freshHttp([BOOK_ZENN_DIR => remoteListing([...renderedFiles($book), 'books/zenn-push-book-01/cover.png' => $bytes]), ...bookZennGit()]);
    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.message', __('The GitHub repository is already up to date.'));
    expect(bookCommits())->toBeEmpty();
});

test('removing the cover deletes the cover file InkRail sent', function () {
    [$filename, $bytes] = storedBookCover('jpg');
    $book = sendableBook($this->publisher, ['cover' => $filename]);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);
    pushBook($this, $book);
    $this->assertDatabaseHas('book_github_files', ['path' => 'books/zenn-push-book-01/cover.jpg']);

    $book->update(['cover' => null]);
    freshHttp([BOOK_ZENN_DIR => remoteListing([...renderedFiles($book), 'books/zenn-push-book-01/cover.jpg' => $bytes]), ...bookZennGit()]);
    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(committedTreeEntries()['books/zenn-push-book-01/cover.jpg']['sha'])->toBeNull();
    $this->assertDatabaseMissing('book_github_files', ['path' => 'books/zenn-push-book-01/cover.jpg']);
});

test('a cover Zenn cannot use is left out without stopping the send', function (string $extension) {
    [$filename] = storedBookCover($extension);
    $book = sendableBook($this->publisher, ['cover' => $filename]);
    Http::fake([BOOK_ZENN_DIR => Http::response([], 404), ...bookZennGit()]);

    pushBook($this, $book)->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(array_keys(committedTreeEntries()))->toBe(array_keys(renderedFiles($book)));
})->with(['gif', 'webp']);

test('the export command writes the cover next to the chapters', function () {
    [$filename, $bytes] = storedBookCover();
    sendableBook($this->publisher, ['cover' => $filename]);
    $repository = sys_get_temp_dir().'/zenn-export-'.uniqid();
    mkdir($repository.'/books', 0777, true);

    $this->artisan('books:export-zenn', ['--path' => $repository])->assertSuccessful();

    expect(file_get_contents($repository.'/books/zenn-push-book-01/cover.png'))->toBe($bytes);
    File::deleteDirectory($repository);
});
