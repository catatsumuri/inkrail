<?php

use App\Models\Book;
use App\Models\BookTranslation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('guests are redirected to the login page', function () {
    $this->get(route('books.index'))->assertRedirect(route('login'));
    $this->get(route('books.create'))->assertRedirect(route('login'));
    $this->post(route('books.store'), ['title' => 'x'])->assertRedirect(route('login'));
});

test('authenticated users can open the books pages', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('books.index'))->assertOk();
    $this->get(route('books.create'))->assertOk();
});

test('a book is stored with its translation for the current locale', function () {
    $user = User::factory()->create();
    app()->setLocale('ja');

    $this->actingAs($user)->post(route('books.store'), [
        'title' => '最初の本',
        'slug' => 'my-first-book-01',
        'summary' => '紹介文',
        'topics' => ['zenn', 'laravel'],
        'is_published' => true,
    ])->assertRedirect(route('books.show', Book::firstOrFail()));

    $book = Book::firstOrFail();
    expect($book->user_id)->toBe($user->id)
        ->and($book->slug)->toBe('my-first-book-01')
        ->and($book->topics)->toBe(['zenn', 'laravel'])
        ->and($book->is_published)->toBeTrue()
        ->and($book->published_at)->not->toBeNull()
        ->and($book->sync_id)->not->toBeEmpty();

    $translation = BookTranslation::firstOrFail();
    expect($translation->book_id)->toBe($book->id)
        ->and($translation->locale)->toBe('ja')
        ->and($translation->title)->toBe('最初の本')
        ->and($translation->summary)->toBe('紹介文');
});

test('a blank slug is generated and a book is a draft by default', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('books.store'), ['title' => 'No slug'])
        ->assertRedirect(route('books.show', Book::firstOrFail()));

    $book = Book::firstOrFail();
    expect($book->slug)->toHaveLength(26)
        ->and($book->is_published)->toBeFalse()
        ->and($book->published_at)->toBeNull()
        ->and($book->topics)->toBe([]);
});

test('the book data is validated', function (array $data, string $field) {
    Book::factory()->create(['slug' => 'taken-slug-0001']);

    $this->actingAs(User::factory()->create())
        ->post(route('books.store'), ['title' => 'Valid', ...$data])
        ->assertSessionHasErrors($field);

    expect(Book::count())->toBe(1);
})->with([
    'missing title' => [['title' => ''], 'title'],
    'slug too short' => [['slug' => 'short'], 'slug'],
    'slug with invalid characters' => [['slug' => 'Invalid.Slug.Chars'], 'slug'],
    'slug already taken' => [['slug' => 'taken-slug-0001'], 'slug'],
    'too many topics' => [['topics' => ['a', 'b', 'c', 'd', 'e', 'f']], 'topics'],
]);

test('only the books of the user are listed', function () {
    $user = User::factory()->create();
    Book::factory()->for($user)->create(['title' => 'Mine']);
    Book::factory()->create(['title' => 'Foreign']);

    $this->actingAs($user)->get(route('books.index'))
        ->assertInertia(fn ($page) => $page
            ->component('books/index')
            ->has('books', 1)
            ->where('books.0.title', 'Mine'));
});

test('the owner can open a book page', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create(['title' => 'Mine']);

    $this->actingAs($user)->get(route('books.show', $book))
        ->assertInertia(fn ($page) => $page
            ->component('books/show')
            ->where('book.id', $book->id)
            ->where('book.title', 'Mine'));
});

test('other users and guests cannot open a book page', function () {
    $book = Book::factory()->create();

    $this->get(route('books.show', $book))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('books.show', $book))->assertForbidden();
});

test('the owner can open the book settings page', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create(['title' => 'Mine']);

    $this->actingAs($user)->get(route('books.edit', $book))
        ->assertInertia(fn ($page) => $page
            ->component('books/edit')
            ->where('book.slug', $book->slug)
            ->where('book.title', 'Mine'));
});

test('the owner can change the title and slug of a book', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create(['title' => 'Old', 'slug' => 'old-slug-000001']);

    $this->actingAs($user)->patch(route('books.update', $book), ['title' => 'New', 'slug' => 'new-slug-000001', 'toc_depth' => 3, 'price' => 1500])
        ->assertRedirect(route('books.show', $book));

    $book = $book->fresh();
    expect($book->title)->toBe('New')->and($book->slug)->toBe('new-slug-000001')->and($book->toc_depth)->toBe(3)->and($book->price)->toBe(1500);
    expect(BookTranslation::where('book_id', $book->id)->count())->toBe(1);
});

test('a book can keep its own slug but not take another one', function () {
    $user = User::factory()->create();
    Book::factory()->create(['slug' => 'taken-slug-0001']);
    $book = Book::factory()->for($user)->create(['slug' => 'my-own-slug-001']);

    $this->actingAs($user)->patch(route('books.update', $book), ['title' => 'Same slug', 'slug' => 'my-own-slug-001', 'toc_depth' => 2, 'price' => 0])
        ->assertSessionHasNoErrors();
    $this->actingAs($user)->patch(route('books.update', $book), ['title' => 'Taken', 'slug' => 'taken-slug-0001', 'toc_depth' => 2, 'price' => 0])
        ->assertSessionHasErrors('slug');
    $this->actingAs($user)->patch(route('books.update', $book), ['title' => '', 'slug' => 'short'])
        ->assertSessionHasErrors(['title', 'slug']);
});

test('other users cannot open or change a book', function () {
    $book = Book::factory()->create(['title' => 'Theirs']);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('books.edit', $book))->assertForbidden();
    $this->actingAs($user)->patch(route('books.update', $book), ['title' => 'Mine', 'slug' => 'mine-slug-00001', 'toc_depth' => 2, 'price' => 0])->assertForbidden();
    expect($book->fresh()->title)->toBe('Theirs');
});

test('a new book starts with a table of contents depth of 2 and no price', function () {
    $this->actingAs(User::factory()->create())->post(route('books.store'), ['title' => 'Defaults']);

    $book = Book::firstOrFail();
    expect($book->toc_depth)->toBe(2)->and($book->price)->toBe(0);
});

test('the table of contents depth and the price are validated', function (array $data, string $field) {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();

    $this->actingAs($user)->patch(route('books.update', $book), ['title' => 'T', 'slug' => $book->slug, ...$data])
        ->assertSessionHasErrors($field);
})->with([
    'depth too large' => [['toc_depth' => 4, 'price' => 0], 'toc_depth'],
    'negative depth' => [['toc_depth' => -1, 'price' => 0], 'toc_depth'],
    'price below 200' => [['toc_depth' => 2, 'price' => 100], 'price'],
    'price above 5000' => [['toc_depth' => 2, 'price' => 5100], 'price'],
    'price not in steps of 100' => [['toc_depth' => 2, 'price' => 250], 'price'],
]);

test('the owner can change the summary, topics and publication state of a book', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create(['summary' => 'Old', 'topics' => ['old']]);
    $payload = ['title' => $book->title, 'slug' => $book->slug, 'toc_depth' => 2, 'price' => 0];

    $this->actingAs($user)->patch(route('books.update', $book), [...$payload, 'summary' => 'New summary', 'topics' => ['a', 'b'], 'is_published' => true])
        ->assertRedirect(route('books.show', $book));

    $book = $book->fresh();
    expect($book->summary)->toBe('New summary')
        ->and($book->topics)->toBe(['a', 'b'])
        ->and($book->is_published)->toBeTrue()
        ->and($book->published_at)->not->toBeNull();

    $publishedAt = $book->published_at;
    $this->actingAs($user)->patch(route('books.update', $book), [...$payload, 'is_published' => true]);
    expect($book->fresh()->published_at->equalTo($publishedAt))->toBeTrue();

    $this->actingAs($user)->patch(route('books.update', $book), [...$payload, 'summary' => null, 'is_published' => false]);
    $book = $book->fresh();
    expect($book->summary)->toBeNull()
        ->and($book->is_published)->toBeFalse()
        ->and($book->published_at)->toBeNull();
});

test('the topics of a book are limited to five', function () {
    $user = User::factory()->create();
    $book = Book::factory()->for($user)->create();

    $this->actingAs($user)->patch(route('books.update', $book), [
        'title' => 'T', 'slug' => $book->slug, 'toc_depth' => 2, 'price' => 0,
        'topics' => ['a', 'b', 'c', 'd', 'e', 'f'],
    ])->assertSessionHasErrors('topics');
});
