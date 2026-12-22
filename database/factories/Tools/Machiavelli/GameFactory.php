<?php

declare(strict_types=1);

namespace Database\Factories\Tools\Machiavelli;

use App\Models\Tools\Machiavelli\Game;
use App\Models\Tools\Machiavelli\Player;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;

/**
 * @extends Factory<Game>
 */
final class GameFactory extends Factory
{
    /**
     * @var class-string<Game>
     */
    protected $model = Game::class;

    /**
     * Define the model's default state. Use withPlayers() to attach the table.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'winner_id' => Player::factory(),
            'played_at' => fake()->dateTimeBetween('-2 years'),
        ];
    }

    /**
     * Attach the winner plus the given opponents, with leftover points for some of them.
     *
     * @param  Collection<int, Player>  $opponents
     */
    public function withPlayers(Collection $opponents, float $pointsChance = 0.7): static
    {
        return $this->afterCreating(function (Game $game) use ($opponents, $pointsChance): void {
            $rows = [$game->winner_id => ['points' => null]];

            foreach ($opponents->where('id', '!=', $game->winner_id) as $opponent) {
                $rows[$opponent->id] = ['points' => fake()->boolean((int) ($pointsChance * 100)) ? fake()->numberBetween(1, 120) : null];
            }

            $game->players()->attach($rows);
        });
    }
}
