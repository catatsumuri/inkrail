<?php

namespace Database\Factories;

use App\Models\Book;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Book> */
class BookFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'slug' => fake()->unique()->regexify('[a-z0-9]{16}'),
            'title' => fake()->sentence(3),
            'summary' => fake()->sentence(),
            'topics' => [],
            'is_published' => false,
        ];
    }
}
