<?php

declare(strict_types=1);

namespace App\Models\Tools\Machiavelli;

use Database\Factories\Tools\Machiavelli\GameFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $winner_id
 * @property \Illuminate\Support\Carbon $played_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Player> $players
 */
final class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'tools_machiavelli_games';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'winner_id',
        'played_at',
    ];

    /**
     * @return BelongsTo<Player, $this>
     */
    public function winner(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'winner_id');
    }

    /**
     * @return BelongsToMany<Player, $this>
     */
    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'tools_machiavelli_game_player')->withPivot('points');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'played_at' => 'datetime',
        ];
    }
}
