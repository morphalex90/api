<?php

declare(strict_types=1);

namespace App\Models\Tools\Machiavelli;

use Database\Factories\Tools\Machiavelli\PlayerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property int|null $games_count
 * @property int|null $wins_count
 * @property int|string|null $total_points
 * @property float|string|null $average_points
 * @property object{points: int|null} $pivot
 */
final class Player extends Model
{
    /** @use HasFactory<PlayerFactory> */
    use HasFactory;

    protected $table = 'tools_machiavelli_players';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
    ];

    /**
     * @return BelongsToMany<Game, $this>
     */
    public function games(): BelongsToMany
    {
        return $this->belongsToMany(Game::class, 'tools_machiavelli_game_player')->withPivot('points');
    }

    /**
     * @return HasMany<Game, $this>
     */
    public function wins(): HasMany
    {
        return $this->hasMany(Game::class, 'winner_id');
    }
}
