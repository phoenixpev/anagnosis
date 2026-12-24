<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Vendor>
 */
class VendorFactory extends Factory
{
    protected $model = Vendor::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => sprintf('%s-%s', Str::slug($name), fake()->unique()->regexify('[a-z0-9]{4}')),
            'email' => fake()->safeEmail(),
            'tax_ref' => 'GB'.fake()->numerify('#########'),
            'country_code' => 'GB',
        ];
    }
}
