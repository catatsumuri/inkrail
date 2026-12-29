<?php

use App\Actions\Backup\ArchiveImages;
use App\Actions\Backup\BookPackageRejected;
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

function bookPngBytes(int $width): string
{
    ob_start();
    imagepng(imagecreatetruecolor($width, 1));

    return (string) ob_get_clean();
}

function ownedBook(User $owner, array $attributes = [], ?string $content = null): Book
{
    $book = $owner->books()->create(['slug' => 'my-test-book', 'topics' => ['laravel'], 'toc_depth' => 3, 'price' => 0, 'is_published' => true, 'published_at' => now()->subDay(), ...$attributes]);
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
    DB::table('book_github_files')->insert(['book_id' => $book->id, 'repository' => 'a/b', 'branch' => 'main', 'path' => 'books/my-test-book/config.yaml', 'remote_sha' => 'x', 'created_at' => now(), 'updated_at' => now()]);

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

    $book = Book::where('slug', 'my-test-book')->firstOrFail();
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
    importBookPackage($this->owner, $other)->assertSessionHasErrors(['package' => 'The slug "my-test-book" is already used by another book. Nothing was imported.']);

    expect(Book::count())->toBe(1)
        ->and(Activity::query()->where('event', 'books.package_import_rejected')->count())->toBe(2);
    $this->assertDatabaseCount('book_chapter_translations', 3);
});

test('the cover and chapter images travel with the package', function () {
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $cover = hash('sha256', $bytes).'.png';
    $inlineBytes = bookPngBytes(2);
    $inline = hash('sha256', $inlineBytes).'.png';
    Storage::disk('book-package-images')->put('article-images/'.$cover, $bytes);
    Storage::disk('book-package-images')->put('article-images/'.$inline, $inlineBytes);
    $book = ownedBook($this->owner, ['cover' => $cover], "![x](/images/{$inline})");
    $path = bookPackageOf($book);

    $zip = new ZipArchive;
    $zip->open($path);
    expect($zip->locateName('_files/'.$cover))->not->toBeFalse()
        ->and($zip->locateName('_files/'.$inline))->not->toBeFalse();

    DB::table('books')->delete();
    Storage::disk('book-package-images')->delete(['article-images/'.$cover, 'article-images/'.$inline]);
    $importer = User::factory()->withUsername('importer')->create();

    importBookPackage($importer, $path)->assertRedirect();

    expect(Storage::disk('book-package-images')->get('article-images/'.$cover))->toBe($bytes)
        ->and(Storage::disk('book-package-images')->get('article-images/'.$inline))->toBe($inlineBytes)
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
            'short slug' => $data['books'][0]['slug'] = 'short',
            'long summary' => $data['books'][0]['translations'][0]['summary'] = str_repeat('a', 5001),
            'duplicate topics' => $data['books'][0]['topics'] = ['PHP', 'php'],
            'no translations' => $data['books'][0]['translations'] = [],
            'untitled chapter' => $data['books'][0]['chapters'][1]['translations'][0]['title'] = '',
            'chapter count' => $data['books'][0]['chapters'] = array_map(
                fn (int $index): array => [...$data['books'][0]['chapters'][0], 'slug' => "chapter-{$index}"],
                range(1, BookChapter::MAX_PER_BOOK + 1),
            ),
        };
    });

    importBookPackage($this->owner, $bad)->assertSessionHasErrors('package');
    expect(Book::count())->toBe(0);
})->with(['toc depth', 'price', 'chapter count', 'short slug', 'long summary', 'duplicate topics', 'no translations', 'untitled chapter']);

test('a book too large to import is not exported', function () {
    $book = ownedBook($this->owner);
    config(['articles.package_max_data_bytes' => 100]);

    $this->actingAs($this->owner)->get(route('books.package.export', $book))
        ->assertRedirect(route('books.show', $book))
        ->assertInertiaFlash('toast.type', 'error');

    expect(Activity::query()->where('event', 'books.package_export_failed')->count())->toBe(1)
        ->and(Activity::query()->where('event', 'books.package_exported')->count())->toBe(0);
});

test('chapter slugs that only look alike as numbers are both imported', function () {
    $book = ownedBook($this->owner);
    foreach (['01', '1'] as $slug) {
        $book->chapters()->create(['slug' => $slug, 'free' => false])->replaceTranslations(['en' => ['title' => $slug, 'content' => '']]);
    }
    $path = bookPackageOf($book);
    DB::table('books')->delete();

    importBookPackage($this->owner, $path)->assertSessionHasNoErrors();

    expect(Book::firstOrFail()->chapters()->pluck('slug')->all())->toContain('01', '1');
});

test('a book that would not arrive intact is not exported', function (string $case, string $message) {
    $disk = Storage::disk('book-package-images');
    $disk->put('repository-images/books/a/cover.png', bookPngBytes(1));
    $hash = str_repeat('a', 64).'.png';
    $book = match ($case) {
        'missing image' => ownedBook($this->owner, [], "![x](/images/{$hash})"),
        'repository image' => ownedBook($this->owner, [], '![x](/images/books/a/cover.png =250x)'),
        'repository cover' => ownedBook($this->owner, ['cover' => 'books/a/cover.png']),
        'short slug' => ownedBook($this->owner, ['slug' => 'short']),
        'oversized image' => tap(ownedBook($this->owner, ['cover' => $hash]), fn () => $disk->put('article-images/'.$hash, str_repeat('x', ArchiveImages::MAX_IMAGE_BYTES + 1))),
    };

    expect(fn () => bookPackageOf($book))->toThrow(BookPackageRejected::class, $message);
})->with([
    ['missing image', '1 image file(s) are missing'],
    ['repository image', 'books/a/cover.png'],
    ['repository cover', 'books/a/cover.png'],
    ['short slug', 'some values are invalid'],
    ['oversized image', 'over the 5 MiB limit'],
]);

test('an example image path in the text does not stop an export', function () {
    $book = ownedBook($this->owner, [], '`![x](/images/nowhere.png)` and https://example.com/images/a.png');

    expect(bookPackageOf($book))->toBeFile();
});
