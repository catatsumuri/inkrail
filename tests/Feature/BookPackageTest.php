<?php

use App\Actions\Backup\CreateArticlePackage;
use App\Actions\Backup\CreateBookPackage;
use App\Models\Activity;
use App\Models\ArticleImage;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    app()->setLocale('en');
    Storage::fake('book-package-images');
    config(['articles.image_disk' => 'book-package-images', 'inertia.ssr.enabled' => false]);
    $this->owner = User::factory()->withUsername('owner')->create();
});

afterEach(function () {
    foreach (temporaryBookPackages() as $path) {
        @unlink($path);
    }
    temporaryBookPackages(clear: true);
});

/** @return list<string> */
function temporaryBookPackages(?string $add = null, bool $clear = false): array
{
    static $paths = [];

    if ($clear) {
        $paths = [];
    }
    if ($add !== null) {
        $paths[] = $add;
    }

    return $paths;
}

function bookPackageOf(Book $book): string
{
    $path = tempnam(sys_get_temp_dir(), 'book-package-');
    app(CreateBookPackage::class)($book, $path);
    temporaryBookPackages($path);

    return $path;
}

function editedBookPackage(string $path, Closure $edit): string
{
    $copy = tempnam(sys_get_temp_dir(), 'book-package-edit-');
    copy($path, $copy);
    temporaryBookPackages($copy);
    $zip = new ZipArchive;
    $zip->open($copy);
    $edit($zip);
    $zip->close();

    return $copy;
}

function editedBookData(string $path, Closure $edit): string
{
    return editedBookPackage($path, function (ZipArchive $zip) use ($edit): void {
        $data = json_decode($zip->getFromName('data.json'), true);
        $edit($data);
        $zip->addFromString('data.json', json_encode($data));
    });
}

function importBookPackage(User $user, string $path): TestResponse
{
    return test()->actingAs($user)->post(route('books.package.import'), ['package' => new UploadedFile($path, 'package.zip', 'application/zip', null, true)]);
}

function ownedBook(User $owner, array $attributes = [], ?string $content = null): Book
{
    $book = $owner->books()->create(['slug' => 'my-book', 'topics' => ['laravel'], 'toc_depth' => 3, 'price' => 0, 'is_published' => true, 'published_at' => now()->subDay(), ...$attributes]);
    $book->translations()->create(['locale' => 'en', 'title' => 'English book', 'summary' => 'Summary']);
    $book->translations()->create(['locale' => 'ja', 'title' => '日本語の本', 'summary' => null]);
    $one = $book->chapters()->create(['slug' => 'first', 'free' => true]);
    $one->replaceTranslations(['en' => ['title' => 'First', 'content' => $content ?? 'Body one'], 'ja' => ['title' => '最初', 'content' => '本文一']]);
    $two = $book->chapters()->create(['slug' => 'second', 'free' => false]);
    $two->replaceTranslations(['ja' => ['title' => '二番目', 'content' => '本文二']]);

    return $book->fresh();
}

test('guests cannot export or import a book package, and only the owner can export', function () {
    $book = ownedBook($this->owner);
    $path = bookPackageOf($book);

    $this->get(route('books.package.export', $book))->assertRedirect(route('login'));
    $this->post(route('books.package.import'), ['package' => new UploadedFile($path, 'package.zip', 'application/zip', null, true)])->assertRedirect(route('login'));
    $this->actingAs(User::factory()->withUsername('stranger')->create())->get(route('books.package.export', $book))->assertForbidden();
    $this->actingAs($this->owner)->get(route('books.package.export', $book))->assertOk()->assertDownload();

    expect(Activity::query()->where('event', 'books.package_exported')->count())->toBe(1);
});

test('a package holds one book without the owner or GitHub links', function () {
    $book = ownedBook($this->owner);
    DB::table('book_github_files')->insert(['book_id' => $book->id, 'repository' => 'a/b', 'branch' => 'main', 'path' => 'books/my-book/config.yaml', 'remote_sha' => 'x', 'created_at' => now(), 'updated_at' => now()]);

    $zip = new ZipArchive;
    $zip->open(bookPackageOf($book));
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    $data = json_decode($zip->getFromName('data.json'), true);

    expect($manifest['scope'])->toBe('book')
        ->and($data['books'])->toHaveCount(1)
        ->and($data['books'][0]['owner'])->toBeNull()
        ->and($data['books'][0]['github_files'])->toBe([]);
});

test('importing creates the book for the importer with chapters and translations', function () {
    $path = bookPackageOf(ownedBook($this->owner, ['cover' => null]));
    $importer = User::factory()->withUsername('importer')->create();
    DB::table('books')->delete();

    importBookPackage($importer, $path)->assertRedirect();

    $book = Book::where('slug', 'my-book')->firstOrFail();
    expect($book->user_id)->toBe($importer->id)
        ->and($book->is_published)->toBeTrue()
        ->and($book->toc_depth)->toBe(3)
        ->and($book->topics)->toBe(['laravel'])
        ->and($book->translations->pluck('title', 'locale')->all())->toBe(['en' => 'English book', 'ja' => '日本語の本'])
        ->and($book->chapters()->pluck('slug')->all())->toBe(['first', 'second'])
        ->and($book->chapters()->pluck('free')->map(fn ($free) => (bool) $free)->all())->toBe([true, false]);
    $this->assertDatabaseCount('book_chapter_translations', 3);
    $this->assertDatabaseCount('book_github_files', 0);
    expect(Activity::query()->where('event', 'books.package_imported')->count())->toBe(1);
});

test('a sync id or slug that already exists is rejected and nothing changes', function () {
    $book = ownedBook($this->owner);
    $path = bookPackageOf($book);

    importBookPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'This book already exists here. Nothing was imported.']);

    $other = editedBookData($path, function (array &$data): void {
        $data['books'][0]['sync_id'] = '00000000-0000-4000-8000-000000000001';
    });
    importBookPackage($this->owner, $other)->assertSessionHasErrors(['package' => 'The slug "my-book" is already used by another book. Nothing was imported.']);

    expect(Book::count())->toBe(1)
        ->and(Activity::query()->where('event', 'books.package_import_rejected')->count())->toBe(2);
    $this->assertDatabaseCount('book_chapter_translations', 3);
});

test('the cover and chapter images travel with the package', function () {
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $cover = hash('sha256', $bytes).'.png';
    $inline = hash('sha256', $bytes.'x').'.png';
    Storage::disk('book-package-images')->put('article-images/'.$cover, $bytes);
    $book = ownedBook($this->owner, ['cover' => $cover], "![x](/images/{$inline})");
    $path = bookPackageOf($book);

    $zip = new ZipArchive;
    $zip->open($path);
    expect($zip->locateName('_files/'.$cover))->not->toBeFalse()
        ->and($zip->locateName('_files/'.$inline))->toBeFalse();

    DB::table('books')->delete();
    Storage::disk('book-package-images')->delete('article-images/'.$cover);
    $importer = User::factory()->withUsername('importer')->create();

    importBookPackage($importer, $path)->assertRedirect();

    expect(Storage::disk('book-package-images')->get('article-images/'.$cover))->toBe($bytes)
        ->and(Book::firstOrFail()->cover)->toBe($cover)
        ->and(ArticleImage::where('path', $cover)->exists())->toBeTrue();
});

test('a tampered image is rejected and nothing is written', function () {
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $cover = hash('sha256', $bytes).'.png';
    Storage::disk('book-package-images')->put('article-images/'.$cover, $bytes);
    $path = bookPackageOf(ownedBook($this->owner, ['cover' => $cover]));
    $tampered = editedBookPackage($path, fn (ZipArchive $zip) => $zip->addFromString('_files/'.$cover, 'tampered'));
    DB::table('books')->delete();
    Storage::disk('book-package-images')->delete('article-images/'.$cover);

    importBookPackage($this->owner, $tampered)->assertSessionHasErrors('package');

    expect(Book::count())->toBe(0);
    Storage::disk('book-package-images')->assertMissing('article-images/'.$cover);
});

test('malformed packages are rejected', function (string $case) {
    $path = bookPackageOf(ownedBook($this->owner));
    DB::table('books')->delete();

    $bad = match ($case) {
        'duplicate chapter slug' => editedBookData($path, function (array &$data): void {
            $data['books'][0]['chapters'][1]['slug'] = 'first';
        }),
        'unexpected file' => editedBookPackage($path, fn (ZipArchive $zip) => $zip->addFromString('evil.php', '<?php')),
        'broken json' => editedBookPackage($path, fn (ZipArchive $zip) => $zip->addFromString('data.json', '{nope')),
        'bad cover name' => editedBookData($path, function (array &$data): void {
            $data['books'][0]['cover'] = '../../x.png';
        }),
        'article package' => (function () {
            $article = $this->owner->articles()->create(['slug' => 'an-article', 'is_published' => true, 'published_at' => now()->subDay()]);
            $article->replaceTranslations(['en' => ['title' => 'T', 'content' => 'C']]);
            $out = tempnam(sys_get_temp_dir(), 'article-package-');
            temporaryBookPackages($out);
            app(CreateArticlePackage::class)($article->fresh(), $out);

            return $out;
        })(),
    };

    importBookPackage($this->owner, $bad)->assertSessionHasErrors('package');
    expect(Book::count())->toBe(0);
})->with(['duplicate chapter slug', 'unexpected file', 'broken json', 'bad cover name', 'article package']);

test('GitHub file records in a package are ignored', function () {
    $path = editedBookData(bookPackageOf(ownedBook($this->owner)), function (array &$data): void {
        $data['books'][0]['github_files'] = [['repository' => 'a/b', 'branch' => 'main', 'path' => 'x', 'remote_sha' => 'y']];
    });
    DB::table('books')->delete();

    importBookPackage($this->owner, $path)->assertRedirect();

    $this->assertDatabaseCount('book_github_files', 0);
});

test('a book package is not accepted as an article package', function () {
    $path = bookPackageOf(ownedBook($this->owner));

    $this->actingAs($this->owner)->post(route('articles.package.import'), ['package' => new UploadedFile($path, 'package.zip', 'application/zip', null, true)])
        ->assertSessionHasErrors(['package' => 'The file is not a valid InkRail article package.']);
});

test('a sandbox user imports a published book as unpublished', function () {
    $path = bookPackageOf(ownedBook($this->owner));
    DB::table('books')->delete();
    $sandbox = User::factory()->withUsername('sandboxer')->create(['is_sandbox' => true]);

    importBookPackage($sandbox, $path)->assertRedirect();

    expect(Book::firstOrFail()->is_published)->toBeFalse()->and(Book::firstOrFail()->published_at)->toBeNull();
});

test('a book the edit forms accept survives a round trip', function () {
    $book = ownedBook($this->owner, ['slug' => 'my_first--book_', 'toc_depth' => 0, 'price' => 5000]);
    $book->chapters()->create(['slug' => '_chapter_1', 'free' => false])
        ->replaceTranslations(['en' => ['title' => '', 'content' => 'Untitled body'], 'ja' => ['title' => '題', 'content' => '']]);
    $path = bookPackageOf($book);
    DB::table('books')->delete();

    importBookPackage($this->owner, $path)->assertSessionHasNoErrors();

    $imported = Book::firstOrFail();
    expect($imported->slug)->toBe('my_first--book_')
        ->and($imported->toc_depth)->toBe(0)
        ->and($imported->price)->toBe(5000)
        ->and($imported->chapters()->pluck('slug'))->toContain('_chapter_1');
    $this->assertDatabaseHas('book_chapter_translations', ['title' => '', 'content' => 'Untitled body']);
});

test('values the edit forms refuse are refused on import', function (string $case) {
    $path = bookPackageOf(ownedBook($this->owner));
    DB::table('books')->delete();
    $bad = editedBookData($path, function (array &$data) use ($case): void {
        match ($case) {
            'toc depth' => $data['books'][0]['toc_depth'] = 4,
            'price' => $data['books'][0]['price'] = 1,
            'chapter count' => $data['books'][0]['chapters'] = array_map(
                fn (int $index): array => [...$data['books'][0]['chapters'][0], 'slug' => "chapter-{$index}"],
                range(1, BookChapter::MAX_PER_BOOK + 1),
            ),
        };
    });

    importBookPackage($this->owner, $bad)->assertSessionHasErrors('package');
    expect(Book::count())->toBe(0);
})->with(['toc depth', 'price', 'chapter count']);

test('a book too large to import is not exported', function () {
    $book = ownedBook($this->owner);
    config(['articles.package_max_data_bytes' => 100]);

    $this->actingAs($this->owner)->get(route('books.package.export', $book))
        ->assertRedirect(route('books.show', $book))
        ->assertInertiaFlash('toast.type', 'error');

    expect(Activity::query()->where('event', 'books.package_export_failed')->count())->toBe(1)
        ->and(Activity::query()->where('event', 'books.package_exported')->count())->toBe(0);
});
