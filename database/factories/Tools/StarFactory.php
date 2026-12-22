<?php

declare(strict_types=1);

namespace Database\Factories\Tools;

use App\Models\Tools\Star;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Star>
 */
final class StarFactory extends Factory
{
    /**
     * @var class-string<Star>
     */
    protected $model = Star::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'vote' => fake()->numberBetween(1, 5),
            'ip_address' => fake()->unique()->ipv4(),
        ];
    }
}
