<?php

declare(strict_types=1);

namespace Database\Factories\Tools\Machiavelli;

use App\Models\Tools\Machiavelli\Player;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Player>
 */
final class PlayerFactory extends Factory
{
    /**
     * @var class-string<Player>
     */
    protected $model = Player::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake('it_IT')->unique()->firstName() . ' ' . mb_strtoupper(fake()->randomLetter()) . '.',
        ];
    }
}
