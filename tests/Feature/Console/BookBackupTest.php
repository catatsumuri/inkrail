<?php

use App\Actions\Backup\CreateArticleBackup;
use App\Models\ArticleImage;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookGithubFile;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $this->backupPath = sys_get_temp_dir().'/book-backup-'.uniqid().'.zip';
});

afterEach(function () {
    File::delete($this->backupPath);
});

function backedUpBook(User $owner): Book
{
    $book = Book::factory()->for($owner)->create(['slug' => 'backed-up-book-01', 'topics' => ['laravel'], 'toc_depth' => 1, 'price' => 0]);
    $book->translations()->delete();
    $book->translations()->create(['locale' => 'ja', 'title' => '本', 'summary' => '紹介']);
    $book->translations()->create(['locale' => 'en', 'title' => 'Book', 'summary' => null]);
    foreach (['second' => 2, 'first' => 1] as $slug => $position) {
        $chapter = BookChapter::factory()->for($book)->create(['slug' => $slug, 'position' => $position, 'free' => $position === 1]);
        $chapter->translations()->delete();
        $chapter->replaceTranslations(['ja' => ['title' => "章{$slug}", 'content' => "本文{$slug}"], 'en' => ['title' => $slug, 'content' => "body {$slug}"]]);
    }
    $book->githubFiles()->create(['repository' => 'o/zenn', 'branch' => 'main', 'path' => 'books/backed-up-book-01/config.yaml', 'remote_sha' => str_repeat('a', 40)]);

    return $book->fresh();
}

function wipeBooks(): void
{
    Book::query()->delete();
    ArticleImage::query()->delete();
}

test('a backup restores books with chapters, translations and file records', function () {
    $book = backedUpBook(User::factory()->withUsername('writer')->create());
    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();
    wipeBooks();

    $this->artisan('articles:restore', ['path' => $this->backupPath])->assertSuccessful();

    $restored = Book::first();
    expect($restored->sync_id)->toBe($book->sync_id)
        ->and($restored->slug)->toBe('backed-up-book-01')
        ->and($restored->topics)->toBe(['laravel'])
        ->and($restored->toc_depth)->toBe(1)
        ->and($restored->translations->pluck('title', 'locale')->all())->toEqual(['ja' => '本', 'en' => 'Book'])
        ->and(DB::table('book_chapters')->where('book_id', $restored->id)->orderBy('position')->pluck('slug')->all())->toBe(['first', 'second'])
        ->and(DB::table('book_chapters')->where('slug', 'first')->value('free'))->toBe(1)
        ->and(DB::table('book_chapter_translations')->where('locale', 'ja')->orderBy('id')->pluck('content')->all())->toBe(['本文first', '本文second'])
        ->and(BookGithubFile::count())->toBe(1);
});

test('restoring over an existing book replaces its chapters', function () {
    $book = backedUpBook(User::factory()->withUsername('writer')->create());
    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();
    BookChapter::factory()->for($book)->create(['slug' => 'extra', 'position' => 3]);
    $book->chapters()->where('slug', 'first')->first()->replaceTranslations(['ja' => ['title' => '変更', 'content' => '変更']]);

    $this->artisan('articles:restore', ['path' => $this->backupPath])->assertSuccessful();

    expect(Book::count())->toBe(1)
        ->and(BookChapter::count())->toBe(2)
        ->and(DB::table('book_chapter_translations')->where('title', '変更')->exists())->toBeFalse();
});

test('books whose owner is gone go to the --user option', function () {
    backedUpBook(User::factory()->withUsername('gone')->create());
    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();
    wipeBooks();
    User::query()->delete();
    User::factory()->create();
    $heir = User::factory()->withUsername('heir')->create();

    $this->artisan('articles:restore', ['path' => $this->backupPath, '--user' => 'heir'])->assertSuccessful();

    expect(Book::first()->user_id)->toBe($heir->id);
});

test('a slug used by a different book aborts the restore without changes', function () {
    $owner = User::factory()->withUsername('writer')->create();
    backedUpBook($owner);
    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();
    wipeBooks();
    Book::factory()->for($owner)->create(['slug' => 'backed-up-book-01']);

    $this->artisan('articles:restore', ['path' => $this->backupPath])
        ->expectsOutputToContain('already used by a different book')
        ->assertFailed();

    expect(Book::count())->toBe(1)->and(BookChapter::count())->toBe(0);
});

test('file records are not restored from another environment', function () {
    backedUpBook(User::factory()->withUsername('writer')->create());
    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();
    wipeBooks();
    config(['app.url' => 'https://another.example.test']);

    $this->artisan('articles:restore', ['path' => $this->backupPath])
        ->expectsOutputToContain('book GitHub file record(s) from another environment were not restored')
        ->assertSuccessful();

    expect(Book::count())->toBe(1)->and(BookGithubFile::count())->toBe(0);
});

test('an archive in the old format is rejected', function () {
    $zip = new ZipArchive;
    $zip->open($this->backupPath, ZipArchive::CREATE);
    $zip->addFromString('manifest.json', json_encode(['format' => 2, 'source_id' => CreateArticleBackup::sourceId()]));
    $zip->addFromString('data.json', '{}');
    $zip->close();

    $this->artisan('articles:restore', ['path' => $this->backupPath])->expectsOutputToContain('Unsupported backup format')->assertFailed();
});

test('an image that only a chapter references is still backed up', function () {
    $book = backedUpBook(User::factory()->withUsername('writer')->create());
    $path = str_repeat('b', 64).'.png';
    Storage::disk('public')->put('article-images/'.$path, 'png-bytes');
    $book->chapters()->first()->replaceTranslations(['ja' => ['title' => '画像', 'content' => "![図](/images/{$path})"]]);

    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();

    $zip = new ZipArchive;
    $zip->open($this->backupPath);
    expect($zip->locateName(CreateArticleBackup::FILES_DIRECTORY.$path))->not->toBeFalse();
    $zip->close();
});

test('a book cover survives a backup and an image only the cover references is backed up', function () {
    $book = backedUpBook(User::factory()->withUsername('writer')->create());
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $path = hash('sha256', $png).'.png';
    Storage::disk('public')->put('article-images/'.$path, $png);
    $book->update(['cover' => $path]);

    $this->artisan('articles:backup', ['--output' => $this->backupPath])->assertSuccessful();
    $zip = new ZipArchive;
    $zip->open($this->backupPath);
    expect($zip->locateName(CreateArticleBackup::FILES_DIRECTORY.$path))->not->toBeFalse();
    $zip->close();

    wipeBooks();
    $this->artisan('articles:restore', ['path' => $this->backupPath])->assertSuccessful();

    expect(Book::first()->cover)->toBe($path);
});
