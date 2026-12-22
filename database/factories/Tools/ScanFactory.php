<?php

declare(strict_types=1);

namespace Database\Factories\Tools;

use App\Models\Tools\Scan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Scan>
 */
final class ScanFactory extends Factory
{
    /**
     * @var class-string<Scan>
     */
    protected $model = Scan::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'url' => fake()->url(),
            'ip_address' => fake()->ipv4(),
        ];
    }
}
