<?php

namespace Database\Factories;

use App\Models\Book;
use App\Models\BookChapter;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BookChapter> */
class BookChapterFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'book_id' => Book::factory(),
            'slug' => fake()->unique()->regexify('[a-z0-9]{12}'),
            'free' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (BookChapter $chapter): void {
            if ($chapter->translations()->doesntExist()) {
                $chapter->replaceTranslations(['ja' => ['title' => fake()->sentence(3), 'content' => fake()->paragraph()]]);
            }
        });
    }
}
