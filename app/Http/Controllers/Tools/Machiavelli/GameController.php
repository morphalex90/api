<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tools\Machiavelli;

use App\Http\Controllers\Controller;
use App\Models\Tools\Machiavelli\Game;
use App\Models\Tools\Machiavelli\Player;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class GameController extends Controller
{
    /**
     * List games, most recent first.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'player_id' => ['nullable', 'integer'],
        ]);

        $games = Game::query()
            ->with('players')
            ->when($request->integer('player_id'), fn ($query, int $playerId) => $query->whereRelation('players', 'tools_machiavelli_players.id', $playerId))
            ->orderByDesc('played_at')
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json([
            'data' => $games->getCollection()->map(fn (Game $game): array => $this->format($game)),
            'meta' => [
                'current_page' => $games->currentPage(),
                'last_page' => $games->lastPage(),
                'total' => $games->total(),
            ],
        ]);
    }

    /**
     * Record a finished game. Points for losers are optional.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateGame($request);

        $game = DB::transaction(function () use ($validated): Game {
            $game = Game::create([
                'winner_id' => $validated['winner_id'],
                'played_at' => $validated['played_at'] ?? now(),
            ]);

            $game->players()->attach($this->pivotData($validated));

            return $game;
        });

        return response()->json(['data' => $this->format($game->load('players'))], 201);
    }

    /**
     * Edit a recorded game: players, winner, points and date.
     */
    public function update(Request $request, Game $game): JsonResponse
    {
        $validated = $this->validateGame($request);

        DB::transaction(function () use ($game, $validated): void {
            $game->update([
                'winner_id' => $validated['winner_id'],
                'played_at' => $validated['played_at'] ?? $game->played_at,
            ]);

            $game->players()->sync($this->pivotData($validated));
        });

        return response()->json(['data' => $this->format($game->load('players'))]);
    }

    /**
     * Delete a game (e.g. recorded by mistake).
     */
    public function destroy(Game $game): JsonResponse
    {
        $game->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array{winner_id: int, played_at?: string|null, players: list<array{id: int, points?: int|null}>}
     */
    private function validateGame(Request $request): array
    {
        /** @var array{winner_id: int, played_at?: string|null, players: list<array{id: int, points?: int|null}>} $validated */
        $validated = $request->validate([
            'winner_id' => ['required', 'integer', Rule::exists(Player::class, 'id')],
            'played_at' => ['nullable', 'date'],
            'players' => ['required', 'array', 'min:2'],
            'players.*.id' => ['required', 'integer', 'distinct', Rule::exists(Player::class, 'id')],
            'players.*.points' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        // The "integer" rule also accepts numeric strings: normalize so the strict comparisons below hold.
        $validated['winner_id'] = (int) $validated['winner_id'];
        $validated['players'] = array_map(fn (array $player): array => [
            'id' => (int) $player['id'],
            'points' => isset($player['points']) ? (int) $player['points'] : null,
        ], $validated['players']);

        validator($validated, [])->after(function (Validator $validator) use ($validated): void {
            if (! in_array($validated['winner_id'], array_column($validated['players'], 'id'), true)) {
                $validator->errors()->add('winner_id', 'The winner must be one of the players.');
            }
        })->validate();

        return $validated;
    }

    /**
     * Pivot rows keyed by player id. The winner never has points.
     *
     * @param  array{winner_id: int, players: list<array{id: int, points?: int|null}>}  $validated
     * @return array<int, array{points: int|null}>
     */
    private function pivotData(array $validated): array
    {
        $rows = [];
        foreach ($validated['players'] as $player) {
            $rows[$player['id']] = [
                'points' => $player['id'] === $validated['winner_id'] ? null : ($player['points'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function format(Game $game): array
    {
        return [
            'id' => $game->id,
            'winner_id' => $game->winner_id,
            'played_at' => $game->played_at->toIso8601String(),
            'players' => $game->players->map(fn (Player $player): array => [
                'id' => $player->id,
                'name' => $player->name,
                'points' => $player->pivot->points,
            ])->values(),
        ];
    }
}
