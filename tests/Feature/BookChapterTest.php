<?php

use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function chapterPayload(array $overrides = []): array
{
    return [
        'slug' => 'intro-chapter',
        'free' => true,
        'translations' => [
            'ja' => ['title' => 'はじめに', 'content' => '本文'],
            'en' => ['title' => 'Introduction', 'content' => 'Body'],
        ],
        ...$overrides,
    ];
}

test('guests are redirected to the login page', function () {
    $book = Book::factory()->create();
    $chapter = BookChapter::factory()->for($book)->create();

    $this->get(route('books.chapters.create', $book))->assertRedirect(route('login'));
    $this->post(route('books.chapters.store', $book), chapterPayload())->assertRedirect(route('login'));
    $this->get(route('books.chapters.edit', [$book, $chapter]))->assertRedirect(route('login'));
});

test('the owner can open the chapter pages', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    $chapter = BookChapter::factory()->for($book)->create();

    $this->actingAs($user)->get(route('books.chapters.create', $book))
        ->assertInertia(fn ($page) => $page->component('books/chapters/create')->where('book.id', $book->id));
    $this->actingAs($user)->get(route('books.chapters.edit', [$book, $chapter]))
        ->assertInertia(fn ($page) => $page->component('books/chapters/edit')->where('chapter.id', $chapter->id)->has('chapter.translations.ja'));
});

test('a chapter is stored with a translation for each language', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();

    $this->actingAs($user)->post(route('books.chapters.store', $book), chapterPayload())->assertRedirect();

    $chapter = BookChapter::firstOrFail();
    expect($chapter->book_id)->toBe($book->id)
        ->and($chapter->slug)->toBe('intro-chapter')
        ->and($chapter->free)->toBeTrue()
        ->and($chapter->position)->toBe(1)
        ->and($chapter->translations)->toHaveCount(2)
        ->and($chapter->translations->firstWhere('locale', 'ja')->title)->toBe('はじめに')
        ->and($chapter->translations->firstWhere('locale', 'en')->content)->toBe('Body');
});

test('a blank slug is generated, the position is the last one and blank languages are skipped', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    BookChapter::factory()->for($book)->create();

    $this->actingAs($user)->post(route('books.chapters.store', $book), chapterPayload([
        'slug' => '',
        'translations' => ['ja' => ['title' => 'Only ja', 'content' => ''], 'en' => ['title' => '', 'content' => '']],
    ]))->assertSessionHasNoErrors();

    $chapter = BookChapter::latest('id')->first();
    expect($chapter->slug)->toHaveLength(26)
        ->and($chapter->position)->toBe(2)
        ->and($chapter->translations)->toHaveCount(1);
});

test('the chapter data is validated', function (array $data, string $field) {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    BookChapter::factory()->for($book)->create(['slug' => 'taken-slug']);

    $this->actingAs($user)->post(route('books.chapters.store', $book), chapterPayload($data))
        ->assertSessionHasErrors($field);

    expect(BookChapter::count())->toBe(1);
})->with([
    'slug with invalid characters' => [['slug' => 'Bad.Slug'], 'slug'],
    'slug too long' => [['slug' => str_repeat('a', 51)], 'slug'],
    'slug taken in the same book' => [['slug' => 'taken-slug'], 'slug'],
    'no title in any language' => [['translations' => ['ja' => ['title' => '', 'content' => 'x']]], 'translations'],
]);

test('the same slug can be used in another book', function () {
    $user = User::factory()->create();
    BookChapter::factory()->create(['slug' => 'shared-slug']);
    $book = Book::factory()->for($user)->create();

    $this->actingAs($user)->post(route('books.chapters.store', $book), chapterPayload(['slug' => 'shared-slug']))
        ->assertSessionHasNoErrors();

    expect(BookChapter::where('slug', 'shared-slug')->count())->toBe(2);
});

test('a book cannot have more than 100 chapters', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    BookChapter::factory()->for($book)->count(100)->create();

    $this->actingAs($user)->post(route('books.chapters.store', $book), chapterPayload())
        ->assertSessionHasErrors('translations');

    expect($book->chapters()->count())->toBe(100);
});

test('the owner can update a chapter and keep its own slug', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    $chapter = BookChapter::factory()->for($book)->create(['slug' => 'old-slug']);

    $this->actingAs($user)->patch(route('books.chapters.update', [$book, $chapter]), chapterPayload(['slug' => 'old-slug', 'free' => false]))
        ->assertSessionHasNoErrors();
    $chapter = $chapter->fresh();
    expect($chapter->free)->toBeFalse()->and($chapter->translations)->toHaveCount(2);

    $this->actingAs($user)->patch(route('books.chapters.update', [$book, $chapter]), chapterPayload(['slug' => 'new-slug']));
    expect($chapter->fresh()->slug)->toBe('new-slug');
});

test('the owner can delete a chapter', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    $chapter = BookChapter::factory()->for($book)->create();

    $this->actingAs($user)->delete(route('books.chapters.destroy', [$book, $chapter]))
        ->assertRedirect(route('books.show', $book));

    expect(BookChapter::count())->toBe(0);
    $this->assertDatabaseCount('book_chapter_translations', 0);
});

test('the chapters can be reordered', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    [$a, $b, $c] = BookChapter::factory()->for($book)->count(3)->create()->all();

    $this->actingAs($user)->patch(route('books.chapters.reorder', $book), ['order' => [$c->id, $a->id, $b->id]])
        ->assertSessionHasNoErrors();

    expect($book->chapters()->pluck('id')->all())->toBe([$c->id, $a->id, $b->id])
        ->and($c->fresh()->position)->toBe(1);
});

test('a reorder must list exactly the chapters of the book', function (callable $order) {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    $chapters = BookChapter::factory()->for($book)->count(2)->create();
    $foreign = BookChapter::factory()->create();

    $this->actingAs($user)->patch(route('books.chapters.reorder', $book), ['order' => $order($chapters, $foreign)])
        ->assertSessionHasErrors('order');

    expect($book->chapters()->pluck('id')->all())->toBe($chapters->pluck('id')->all());
})->with([
    'missing chapter' => [fn ($chapters) => [$chapters[1]->id]],
    'foreign chapter' => [fn ($chapters, $foreign) => [$chapters[0]->id, $foreign->id]],
    'duplicate' => [fn ($chapters) => [$chapters[0]->id, $chapters[0]->id]],
]);

test('other users cannot touch the chapters of a book', function () {
    $book = Book::factory()->create();
    $chapter = BookChapter::factory()->for($book)->create();
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('books.chapters.create', $book))->assertForbidden();
    $this->actingAs($user)->post(route('books.chapters.store', $book), chapterPayload())->assertForbidden();
    $this->actingAs($user)->get(route('books.chapters.edit', [$book, $chapter]))->assertForbidden();
    $this->actingAs($user)->patch(route('books.chapters.update', [$book, $chapter]), chapterPayload())->assertForbidden();
    $this->actingAs($user)->delete(route('books.chapters.destroy', [$book, $chapter]))->assertForbidden();
    $this->actingAs($user)->patch(route('books.chapters.reorder', $book), ['order' => [$chapter->id]])->assertForbidden();

    expect(BookChapter::count())->toBe(1);
});

test('a chapter of another book is not found through this book', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    $foreign = BookChapter::factory()->for(Book::factory()->for($user))->create();

    $this->actingAs($user)->get(route('books.chapters.edit', [$book, $foreign]))->assertNotFound();
    $this->actingAs($user)->delete(route('books.chapters.destroy', [$book, $foreign]))->assertNotFound();
});

test('the book page lists its chapters in order', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();
    $second = BookChapter::factory()->for($book)->create(['position' => 2]);
    $first = BookChapter::factory()->for($book)->create(['position' => 1]);

    $this->actingAs($user)->get(route('books.show', $book))
        ->assertInertia(fn ($page) => $page->has('chapters', 2)
            ->where('chapters.0.id', $first->id)
            ->where('chapters.1.id', $second->id));
});
