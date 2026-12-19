<?php

use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

function publicBook(array $attributes = [], int $chapters = 3): Book
{
    $book = Book::factory()->for(User::factory()->create())->create(['is_published' => true, 'slug' => 'public-book-01', ...$attributes]);
    $book->translations()->delete();
    $book->translations()->create(['locale' => 'ja', 'title' => '公開の本', 'summary' => '紹介']);
    foreach (range(1, $chapters) as $number) {
        $chapter = BookChapter::factory()->for($book)->create(['slug' => "chapter-{$number}", 'position' => $number]);
        $chapter->translations()->delete();
        $chapter->replaceTranslations(['ja' => ['title' => "章{$number}", 'content' => "本文{$number}"]]);
    }

    return $book->fresh();
}

test('published books are listed and have a table of contents', function () {
    publicBook();

    $this->get(route('public.books.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('books/public-index')->where('books.total', 1)->where('books.data.0.chapters_count', 3));
    $this->get(route('public.books.show', 'public-book-01'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('books/public-show')->where('book.title', '公開の本')->where('book.chapters.0.title', '章1')->where('book.chapters.2.readable', true));
});

test('books that are not public stay hidden', function (array $attributes) {
    publicBook($attributes);

    $this->get(route('public.books.index'))->assertInertia(fn ($page) => $page->where('books.total', 0));
    $this->get(route('public.books.show', 'public-book-01'))->assertNotFound();
    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-1']))->assertNotFound();
})->with([
    'a draft' => [['is_published' => false]],
    'a scheduled book' => [['published_at' => now()->addDay()]],
]);

test('a chapter links to its neighbours in order', function () {
    publicBook();

    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-1']))->assertOk()
        ->assertInertia(fn ($page) => $page->component('books/public-chapter')->where('chapter.content', '本文1')->where('book.tocDepth', 2)->where('book.chapters.1.slug', 'chapter-2')->where('chapter.previous', null)->where('chapter.next.slug', 'chapter-2'));
    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-3']))
        ->assertInertia(fn ($page) => $page->where('chapter.previous.slug', 'chapter-2')->where('chapter.next', null));
});

test('a paid book opens only its free chapters', function () {
    $book = publicBook(['price' => 500]);
    $book->chapters()->where('slug', 'chapter-1')->update(['free' => true]);

    $this->get(route('public.books.show', 'public-book-01'))
        ->assertInertia(fn ($page) => $page->where('book.chapters.0.readable', true)->where('book.chapters.1.readable', false));
    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-1']))->assertOk()
        ->assertInertia(fn ($page) => $page->where('chapter.next', null));
    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-2']))->assertNotFound();
});

test('a chapter of another book is not found', function () {
    publicBook();
    $other = publicBook(['slug' => 'other-book-0001'], 1);
    $other->chapters()->update(['slug' => 'only-here']);

    $this->get(route('public.books.chapter', ['public-book-01', 'only-here']))->assertNotFound();
});

test('the language can be chosen and falls back to the available one', function () {
    $book = publicBook();
    $book->translations()->create(['locale' => 'en', 'title' => 'Public book', 'summary' => null]);

    $this->get(route('public.books.show', ['book' => 'public-book-01', 'lang' => 'en']))
        ->assertInertia(fn ($page) => $page->where('book.title', 'Public book'));
    $this->get(route('public.books.chapter', ['book' => 'public-book-01', 'chapter' => 'chapter-1', 'lang' => 'en']))
        ->assertInertia(fn ($page) => $page->where('chapter.title', '章1')->where('chapter.resolvedLocale', 'ja'));
    $this->get(route('public.books.show', ['book' => 'public-book-01', 'lang' => 'xx']))->assertSessionHasErrors('lang');
});

test('demo mode shows only books of the showcase owner', function () {
    config(['app.demo_mode' => true]);
    publicBook();

    $this->get(route('public.books.show', 'public-book-01'))->assertNotFound();

    Book::query()->first()->user->forceFill(['is_showcase_owner' => true])->save();
    $this->get(route('public.books.show', 'public-book-01'))->assertOk();
});

test('the welcome page offers books only when one is public', function () {
    config(['articles.home_page' => 'welcome']);
    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('hasPublicBooks', false));

    publicBook();
    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('hasPublicBooks', true));
});

test('the table of contents and chapter pages load only the opened chapter\'s body', function () {
    publicBook();

    DB::enableQueryLog();
    $this->get(route('public.books.show', 'public-book-01'))->assertOk();
    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-2']))->assertOk();
    $bodies = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'from "book_chapter_translations"') && preg_match('/"book_chapter_id" in \\([^)]*,/', $sql) === 1 && ! str_contains($sql, '"book_chapter_id", "locale", "title"'));

    expect($bodies)->toBeEmpty();
});

test('the chosen language is handed to the pages and kept by pagination', function () {
    Book::factory()->for(User::factory()->create())->count(21)->create(['is_published' => true]);
    publicBook();

    $this->get(route('public.books.index', ['lang' => 'en']))
        ->assertInertia(fn ($page) => $page->where('forcedLocale', 'en')->where('books.next_page_url', fn (string $url) => str_contains($url, 'lang=en')));
    $this->get(route('public.books.show', ['book' => 'public-book-01', 'lang' => 'en']))->assertInertia(fn ($page) => $page->where('forcedLocale', 'en'));
    $this->get(route('public.books.chapter', ['book' => 'public-book-01', 'chapter' => 'chapter-1', 'lang' => 'en']))->assertInertia(fn ($page) => $page->where('forcedLocale', 'en'));
    $this->get(route('public.books.show', 'public-book-01'))->assertInertia(fn ($page) => $page->where('forcedLocale', null));
});

test('chapter pages carry the book cover for the side menu', function () {
    publicBook(['cover' => 'side.png']);

    $this->get(route('public.books.chapter', ['public-book-01', 'chapter-1']))
        ->assertInertia(fn ($page) => $page->where('book.cover_url', '/images/side.png'));
});
