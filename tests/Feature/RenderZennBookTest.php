<?php

use App\Actions\Zenn\RenderZennBook;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use Database\Seeders\BookSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

function makeBook(array $attributes = []): Book
{
    $book = Book::factory()->create([
        'slug' => 'zenn-export-book-01', 'topics' => ['laravel', 'zenn'], 'toc_depth' => 3, 'price' => 0, 'is_published' => false,
        ...$attributes,
    ]);
    $book->translations()->delete();
    $book->translations()->create(['locale' => 'ja', 'title' => '日本語の本', 'summary' => '紹介 "文"']);
    $book->translations()->create(['locale' => 'en', 'title' => 'English book', 'summary' => 'Summary']);

    return $book->refresh();
}

function makeChapter(Book $book, string $slug, array $translations, bool $free = false): BookChapter
{
    $chapter = $book->chapters()->create(['slug' => $slug, 'free' => $free]);
    $chapter->replaceTranslations($translations);

    return $chapter;
}

test('a book is rendered as a Zenn config and one file per chapter in order', function () {
    $book = makeBook();
    makeChapter($book, 'second', ['ja' => ['title' => '二番目', 'content' => "本文\n"]]);
    makeChapter($book, '2024', ['ja' => ['title' => '数字のslug', 'content' => 'no newline'], 'en' => ['title' => 'Numeric', 'content' => 'x']], free: true);

    $rendered = app(RenderZennBook::class)($book);

    expect(array_keys($rendered['files']))->toBe([
        'books/zenn-export-book-01/config.yaml',
        'books/zenn-export-book-01/second.md',
        'books/zenn-export-book-01/2024.md',
    ]);
    expect($rendered['files']['books/zenn-export-book-01/config.yaml'])->toBe(
        "title: \"日本語の本\"\nsummary: \"紹介 \\\"文\\\"\"\ntopics: [\"laravel\",\"zenn\"]\npublished: false\nprice: 0\ntoc_depth: 3\ninkrail_id: \"{$book->sync_id}\"\nchapters:\n  - \"second\"\n  - \"2024\"\n",
    );
    expect($rendered['files']['books/zenn-export-book-01/second.md'])->toBe("---\ntitle: \"二番目\"\n---\n\n本文\n");
    expect($rendered['files']['books/zenn-export-book-01/2024.md'])->toBe("---\ntitle: \"数字のslug\"\nfree: true\n---\n\nno newline\n");
    expect($rendered['skipped'])->toBe([]);
});

test('chapters without a Japanese title are skipped and an empty book has no chapters', function () {
    $book = makeBook(['is_published' => true, 'price' => 1200]);
    makeChapter($book, 'english-only', ['en' => ['title' => 'English', 'content' => 'x']]);

    $rendered = app(RenderZennBook::class)($book);

    expect($rendered['skipped'])->toBe(['english-only'])
        ->and(array_keys($rendered['files']))->toBe(['books/zenn-export-book-01/config.yaml'])
        ->and($rendered['files']['books/zenn-export-book-01/config.yaml'])->toContain("published: true\nprice: 1200\n")
        ->toEndWith("chapters: []\n");
});

test('a book without a Japanese version is not rendered', function () {
    $book = Book::factory()->create();
    $book->translations()->delete();
    $book->translations()->create(['locale' => 'en', 'title' => 'English only']);

    expect(app(RenderZennBook::class)($book->refresh()))->toBeNull();
});

test('the export command writes the seeded books into a Zenn repository', function () {
    User::factory()->create(['email' => 'test@example.com']);
    $this->seed(BookSeeder::class);
    $repository = sys_get_temp_dir().'/zenn-export-'.uniqid();
    File::ensureDirectoryExists($repository.'/books');

    $this->artisan('books:export-zenn', ['--path' => $repository])->assertSuccessful();

    expect(File::exists($repository.'/books/getting-started-with-inkrail/config.yaml'))->toBeTrue()
        ->and(File::exists($repository.'/books/getting-started-with-inkrail/introduction.md'))->toBeTrue()
        ->and(File::exists($repository.'/books/advanced-markdown-patterns/diagrams.md'))->toBeTrue();
    expect(File::get($repository.'/books/getting-started-with-inkrail/config.yaml'))
        ->toContain("title: \"InkRail をはじめよう\"\n", "published: false\nprice: 0\n");

    File::deleteDirectory($repository);
});

test('the export command can export one book and reports problems', function () {
    $book = makeBook();
    $repository = sys_get_temp_dir().'/zenn-export-'.uniqid();
    File::ensureDirectoryExists($repository.'/books');

    $this->artisan('books:export-zenn', ['slug' => 'missing-book-slug', '--path' => $repository])->assertFailed();
    $this->artisan('books:export-zenn', ['slug' => $book->slug, '--path' => $repository.'/nowhere'])->assertFailed();
    $this->artisan('books:export-zenn', ['slug' => $book->slug, '--path' => $repository])->assertSuccessful();

    expect(File::exists($repository.'/books/zenn-export-book-01/config.yaml'))->toBeTrue();

    File::deleteDirectory($repository);
});
