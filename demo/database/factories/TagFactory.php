<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tag>
 */
class TagFactory extends Factory
{
    protected $model = Tag::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $word = fake()->unique()->word();

        return [
            'name' => ucfirst($word),
            'slug' => sprintf('%s-%s', Str::slug($word), fake()->unique()->regexify('[a-z0-9]{3}')),
            'color' => fake()->randomElement(['#0284c7', '#0f766e', '#16a34a', '#7c3aed', '#64748b']),
        ];
    }
}
