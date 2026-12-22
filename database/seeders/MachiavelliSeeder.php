<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Tools\Machiavelli\Game;
use App\Models\Tools\Machiavelli\Player;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lots of realistic Machiavelli data for local development and load testing:
 * a group of regular players plus occasional guests, evenings of several games
 * spread over three years, optional points, and a few soft-deleted games.
 */
final class MachiavelliSeeder extends Seeder
{
    private const PLAYERS = 60;

    private const GAMES = 25_000;

    private const CHUNK = 1_000;

    public function run(): void
    {
        $players = Player::factory()->count(self::PLAYERS)->create();
        $playerIds = $players->pluck('id')->all();

        // Regulars play most games; some players are strong, some weak
        $regulars = array_slice($playerIds, 0, 12);
        $skill = array_combine($playerIds, array_map(fn (): int => fake()->numberBetween(1, 10), $playerIds));

        // One example through the factory API (also exercises it)
        Game::factory()->for($players->first(), 'winner')->withPlayers($players->take(4))->create();

        $start = Carbon::now()->subYears(3);
        $seconds = Carbon::now()->getTimestamp() - $start->getTimestamp();
        $now = Carbon::now();

        for ($offset = 0; $offset < self::GAMES; $offset += self::CHUNK) {
            $games = [];
            $tables = [];

            for ($i = 0; $i < self::CHUNK; $i++) {
                $size = fake()->randomElement([2, 3, 3, 4, 4, 4, 5, 5, 6]);
                $pool = fake()->boolean(85) ? $regulars : $playerIds;
                $table = fake()->randomElements($pool, min($size, count($pool)));

                $weights = array_map(fn (int $id): int => $skill[$id], $table);
                $winnerId = $this->weightedPick($table, $weights);
                $playedAt = $start->copy()->addSeconds(fake()->numberBetween(0, $seconds));

                $games[] = [
                    'winner_id' => $winnerId,
                    'played_at' => $playedAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => fake()->boolean(2) ? $now : null,
                ];
                $tables[] = $table;
            }

            DB::transaction(function () use ($games, $tables): void {
                $firstId = $this->insertGames($games);

                $pivot = [];
                foreach ($tables as $index => $table) {
                    $gameId = $firstId + $index;
                    $withPoints = fake()->boolean(70); // points recorded for ~70% of games
                    foreach ($table as $playerId) {
                        $isWinner = $playerId === $games[$index]['winner_id'];
                        $pivot[] = [
                            'game_id' => $gameId,
                            'player_id' => $playerId,
                            'points' => $isWinner || ! $withPoints ? null : fake()->numberBetween(1, 120),
                        ];
                    }
                }

                foreach (array_chunk($pivot, 2_000) as $rows) {
                    DB::table('tools_machiavelli_game_player')->insert($rows);
                }
            });

            $this->command?->getOutput()->write('.');
        }

        $this->command?->newLine();
    }

    /**
     * Bulk insert and return the first new id. Ids of a single multi-row insert are
     * consecutive: MySQL reports the first one, SQLite the last one.
     *
     * @param  list<array<string, mixed>>  $games
     */
    private function insertGames(array $games): int
    {
        DB::table('tools_machiavelli_games')->insert($games);
        $lastInsertId = (int) DB::getPdo()->lastInsertId();

        return DB::getDriverName() === 'sqlite' ? $lastInsertId - count($games) + 1 : $lastInsertId;
    }

    /**
     * @param  list<int>  $items
     * @param  list<int>  $weights
     */
    private function weightedPick(array $items, array $weights): int
    {
        $roll = fake()->numberBetween(1, array_sum($weights));
        foreach ($items as $index => $item) {
            $roll -= $weights[$index];
            if ($roll <= 0) {
                return $item;
            }
        }

        return $items[array_key_last($items)];
    }
}
