<?php

namespace Database\Factories;

use App\Models\ArticleReferrer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArticleReferrer>
 */
class ArticleReferrerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'host' => fake()->unique()->domainName(),
            'count' => 1,
            'last_seen_at' => now(),
        ];
    }
}
