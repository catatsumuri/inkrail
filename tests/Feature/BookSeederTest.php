<?php

use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use Database\Seeders\BookSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the book seeder creates sample books with chapters in both languages', function () {
    $user = User::factory()->create(['email' => 'test@example.com']);

    $this->seed(BookSeeder::class);

    expect($user->books()->count())->toBe(2);
    $book = Book::where('slug', 'getting-started-with-inkrail')->firstOrFail();
    expect($book->is_published)->toBeFalse()
        ->and($book->price)->toBe(0)
        ->and($book->translations->pluck('locale')->sort()->values()->all())->toBe(['en', 'ja'])
        ->and($book->chapters()->pluck('slug')->all())->toBe(['introduction', 'writing-a-chapter', 'reordering', 'wrapping-up'])
        ->and($book->chapters()->pluck('position')->all())->toBe([1, 2, 3, 4]);
    $second = Book::where('slug', 'advanced-markdown-patterns')->firstOrFail();
    expect($second->price)->toBe(0)->and($second->toc_depth)->toBe(3)->and($second->is_published)->toBeFalse();
    expect(BookChapter::all()->every(fn (BookChapter $chapter) => $chapter->translations->count() === 2))->toBeTrue();
});

test('running the book seeder again changes nothing', function () {
    User::factory()->create(['email' => 'test@example.com']);

    $this->seed(BookSeeder::class);
    $this->seed(BookSeeder::class);

    expect(Book::count())->toBe(2)->and(BookChapter::count())->toBe(6);
    $this->assertDatabaseCount('book_translations', 4);
    $this->assertDatabaseCount('book_chapter_translations', 12);
});

test('the database seeder also seeds the books', function () {
    $this->seed();

    expect(Book::count())->toBe(2);
});
