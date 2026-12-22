<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tools\Machiavelli;

use App\Http\Controllers\Controller;
use App\Models\Tools\Machiavelli\Player;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PlayerController extends Controller
{
    /**
     * List players with their stats, optionally limited to games played in [from, to).
     * Returns every player, or 20 per page when a "page" parameter is given.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after:from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Player::query()->orderBy('name')->orderBy('id');

        if (! $request->filled('page')) {
            $players = $query->get();

            return response()->json(['data' => $this->withStats($players, $request)]);
        }

        $page = $query->paginate(20);

        return response()->json([
            'data' => $this->withStats($page->getCollection(), $request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Create a new player.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique(Player::class, 'name')],
        ]);

        $player = Player::create(['name' => mb_trim($validated['name'])]);

        return response()->json(['data' => $this->format($player)], 201);
    }

    /**
     * Rename a player.
     */
    public function update(Request $request, Player $player): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique(Player::class, 'name')->ignore($player->id)],
        ]);

        $player->update(['name' => mb_trim($validated['name'])]);

        return response()->json(['data' => $this->format($player)]);
    }

    /**
     * Delete a player who never played a game (deleted games included).
     */
    public function destroy(Player $player): JsonResponse
    {
        if ($player->games()->withTrashed()->exists()) {
            return response()->json(['message' => 'Player has games and cannot be deleted.'], 409);
        }

        $player->delete();

        return response()->json(null, 204);
    }

    /**
     * Stats for the given players in one grouped query over the game/player rows
     * (non-deleted games only, optionally within [from, to)).
     *
     * @param  Collection<int, Player>  $players
     * @return SupportCollection<int, array<string, mixed>>
     */
    private function withStats(Collection $players, Request $request): SupportCollection
    {
        $from = $request->date('from')?->utc();
        $to = $request->date('to')?->utc();

        $stats = DB::table('tools_machiavelli_game_player as gp')
            ->join('tools_machiavelli_games as g', 'g.id', '=', 'gp.game_id')
            ->whereNull('g.deleted_at')
            ->when($from, fn (QueryBuilder $q) => $q->where('g.played_at', '>=', $from))
            ->when($to, fn (QueryBuilder $q) => $q->where('g.played_at', '<', $to))
            ->whereIn('gp.player_id', $players->modelKeys())
            ->groupBy('gp.player_id')
            ->select('gp.player_id')
            ->selectRaw('COUNT(*) as games_count')
            ->selectRaw('SUM(CASE WHEN g.winner_id = gp.player_id THEN 1 ELSE 0 END) as wins_count')
            ->selectRaw('SUM(gp.points) as total_points')
            ->selectRaw('AVG(gp.points) as average_points')
            ->get()
            ->keyBy('player_id');

        return $players->map(function (Player $player) use ($stats): array {
            $row = $stats->get($player->id);
            $player->games_count = (int) ($row->games_count ?? 0);
            $player->wins_count = (int) ($row->wins_count ?? 0);
            $player->total_points = $row->total_points ?? 0;
            $player->average_points = $row->average_points ?? null;

            return $this->format($player);
        })->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function format(Player $player): array
    {
        $gamesCount = (int) ($player->games_count ?? 0);
        $winsCount = (int) ($player->wins_count ?? 0);

        return [
            'id' => $player->id,
            'name' => $player->name,
            'games' => $gamesCount,
            'wins' => $winsCount,
            'win_rate' => $gamesCount > 0 ? round($winsCount / $gamesCount * 100, 1) : 0,
            'total_points' => (int) ($player->total_points ?? 0),
            'average_points' => $player->average_points !== null ? round((float) $player->average_points, 1) : null,
        ];
    }
}
