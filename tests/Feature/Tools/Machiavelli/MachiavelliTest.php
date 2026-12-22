<?php

declare(strict_types=1);

use App\Http\Middleware\MachiavelliPin;
use App\Models\Tools\Machiavelli\Game;
use App\Models\Tools\Machiavelli\Player;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    config([
        'cors.groups.tools' => ['https://tools.test'],
        'cors.groups.machiavelli' => ['https://frontend.test'],
        'cors.allowed_origins' => ['https://tools.test', 'https://frontend.test'],
        'services.machiavelli.pin_hash' => Hash::make('2468'),
    ]);
    $this->withHeaders(['Origin' => 'https://frontend.test', 'X-Machiavelli-Pin' => '2468']);
});

test('rejects requests from unknown origins', function () {
    $this->withHeader('Origin', 'https://evil.example')
        ->getJson('/api/v1/tools/machiavelli/players')
        ->assertUnauthorized();
});

test('keeps tools and machiavelli origin whitelists separate', function () {
    $this->withHeader('Origin', 'https://tools.test')
        ->getJson('/api/v1/tools/machiavelli/players')
        ->assertUnauthorized();

    $this->withHeader('Origin', 'https://frontend.test')
        ->getJson('/api/v1/tools/average_star')
        ->assertUnauthorized();

    $this->withHeader('Origin', 'https://tools.test')
        ->getJson('/api/v1/tools/average_star')
        ->assertOk();
});

test('creates, renames and lists players', function () {
    $id = $this->postJson('/api/v1/tools/machiavelli/players', ['name' => 'Piero'])
        ->assertCreated()
        ->json('data.id');

    $this->postJson('/api/v1/tools/machiavelli/players', ['name' => 'Piero'])
        ->assertUnprocessable();

    $this->putJson("/api/v1/tools/machiavelli/players/{$id}", ['name' => 'Pier'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Pier');

    $this->getJson('/api/v1/tools/machiavelli/players')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.games', 0);
});

test('records a game with optional points and computes stats', function () {
    [$anna, $bruno, $carla] = collect(['Anna', 'Bruno', 'Carla'])->map(fn ($name) => Player::create(['name' => $name]));

    $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $anna->id,
        'players' => [
            ['id' => $anna->id, 'points' => 50],
            ['id' => $bruno->id, 'points' => 30],
            ['id' => $carla->id],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.winner_id', $anna->id)
        ->assertJsonPath('data.players.0.points', null);

    $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $bruno->id,
        'players' => [
            ['id' => $anna->id, 'points' => 10],
            ['id' => $bruno->id],
        ],
    ])->assertCreated();

    $players = collect($this->getJson('/api/v1/tools/machiavelli/players')->json('data'))->keyBy('name');

    expect($players['Anna'])->toMatchArray(['games' => 2, 'wins' => 1, 'win_rate' => 50, 'total_points' => 10, 'average_points' => 10])
        ->and($players['Bruno'])->toMatchArray(['games' => 2, 'wins' => 1, 'total_points' => 30, 'average_points' => 30])
        ->and($players['Carla'])->toMatchArray(['games' => 1, 'wins' => 0, 'total_points' => 0, 'average_points' => null]);

    $this->getJson("/api/v1/tools/machiavelli/games?player_id={$carla->id}")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

test('validates game payload', function () {
    [$anna, $bruno, $carla] = collect(['Anna', 'Bruno', 'Carla'])->map(fn ($name) => Player::create(['name' => $name]));

    $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $carla->id,
        'players' => [['id' => $anna->id], ['id' => $bruno->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('winner_id');

    $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $anna->id,
        'players' => [['id' => $anna->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('players');

    $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $anna->id,
        'players' => [['id' => $anna->id], ['id' => $anna->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('players.0.id');
});

test('deletes games and protects players with games', function () {
    [$anna, $bruno] = collect(['Anna', 'Bruno'])->map(fn ($name) => Player::create(['name' => $name]));

    $gameId = $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $anna->id,
        'players' => [['id' => $anna->id], ['id' => $bruno->id, 'points' => 5]],
    ])->json('data.id');

    $this->deleteJson("/api/v1/tools/machiavelli/players/{$anna->id}")->assertConflict();

    $this->deleteJson("/api/v1/tools/machiavelli/games/{$gameId}")->assertNoContent();
    expect(Game::count())->toBe(0)
        ->and(Game::withTrashed()->count())->toBe(1);

    // Soft-deleted game: hidden from stats and history, but still blocks player deletion
    $this->getJson('/api/v1/tools/machiavelli/games')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/tools/machiavelli/players')->assertJsonPath('data.0.games', 0);
    $this->deleteJson("/api/v1/tools/machiavelli/players/{$anna->id}")->assertConflict();
    $this->putJson("/api/v1/tools/machiavelli/games/{$gameId}", [
        'winner_id' => $anna->id,
        'players' => [['id' => $anna->id], ['id' => $bruno->id]],
    ])->assertNotFound();
});

test('updates a game players, winner and points', function () {
    [$anna, $bruno, $carla] = collect(['Anna', 'Bruno', 'Carla'])->map(fn ($name) => Player::create(['name' => $name]));

    $gameId = $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => $anna->id,
        'played_at' => '2026-12-20T20:00:00Z',
        'players' => [['id' => $anna->id], ['id' => $bruno->id, 'points' => 5]],
    ])->json('data.id');

    $this->putJson("/api/v1/tools/machiavelli/games/{$gameId}", [
        'winner_id' => $carla->id,
        'players' => [['id' => $bruno->id, 'points' => 12], ['id' => $carla->id, 'points' => 99]],
    ])->assertOk()
        ->assertJsonPath('data.winner_id', $carla->id)
        ->assertJsonPath('data.played_at', '2026-12-20T20:00:00+00:00')
        ->assertJsonCount(2, 'data.players');

    $players = collect($this->getJson('/api/v1/tools/machiavelli/players')->json('data'))->keyBy('name');

    expect($players['Anna']['games'])->toBe(0)
        ->and($players['Bruno']['total_points'])->toBe(12)
        ->and($players['Carla'])->toMatchArray(['wins' => 1, 'total_points' => 0]);

    $this->putJson("/api/v1/tools/machiavelli/games/{$gameId}", [
        'winner_id' => $anna->id,
        'players' => [['id' => $bruno->id], ['id' => $carla->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('winner_id');
});

test('filters player stats by period', function () {
    [$anna, $bruno] = collect(['Anna', 'Bruno'])->map(fn ($name) => Player::create(['name' => $name]));

    foreach ([['2025-06-10T20:00:00Z', $anna], ['2026-12-01T20:00:00Z', $bruno], ['2026-12-31T22:30:00Z', $bruno]] as [$playedAt, $winner]) {
        $this->postJson('/api/v1/tools/machiavelli/games', [
            'winner_id' => $winner->id,
            'played_at' => $playedAt,
            'players' => [['id' => $anna->id, 'points' => 10], ['id' => $bruno->id, 'points' => 20]],
        ])->assertCreated();
    }

    $stats = fn (string $query) => collect($this->getJson("/api/v1/tools/machiavelli/players?{$query}")->assertOk()->json('data'))->keyBy('name');

    expect($stats('')['Bruno'])->toMatchArray(['games' => 3, 'wins' => 2]);

    // December 2026 in Rome (UTC+1): last game is 2026-12-31 23:30 local, still December.
    $december = $stats('from=' . urlencode('2026-12-01T00:00:00+01:00') . '&to=' . urlencode('2027-01-01T00:00:00+01:00'));
    expect($december['Bruno'])->toMatchArray(['games' => 2, 'wins' => 2])
        ->and($december['Anna'])->toMatchArray(['games' => 2, 'wins' => 0, 'total_points' => 20, 'average_points' => 10]);

    expect($stats('from=2025-01-01&to=2026-01-01')['Anna'])->toMatchArray(['games' => 1, 'wins' => 1]);

    $this->getJson('/api/v1/tools/machiavelli/players?from=2026-02-01&to=2026-01-01')
        ->assertUnprocessable()->assertJsonValidationErrors('to');
});

test('requires the PIN', function () {
    $this->withHeader('X-Machiavelli-Pin', '')
        ->getJson('/api/v1/tools/machiavelli/players')
        ->assertUnauthorized();

    $this->withHeader('X-Machiavelli-Pin', '0000')
        ->postJson('/api/v1/tools/machiavelli/unlock')
        ->assertUnauthorized();

    $this->withHeader('X-Machiavelli-Pin', '2468')
        ->postJson('/api/v1/tools/machiavelli/unlock')
        ->assertNoContent();
});

test('blocks everything when the PIN is not configured', function () {
    config(['services.machiavelli.pin_hash' => null]);

    $this->getJson('/api/v1/tools/machiavelli/players')->assertServiceUnavailable();
});

test('locks out an IP after too many wrong PINs', function () {
    foreach (range(1, 10) as $attempt) {
        $this->withHeader('X-Machiavelli-Pin', "wrong{$attempt}")
            ->postJson('/api/v1/tools/machiavelli/unlock')
            ->assertUnauthorized();
    }

    // Even the right PIN is refused while locked out
    $this->withHeader('X-Machiavelli-Pin', '2468')
        ->postJson('/api/v1/tools/machiavelli/unlock')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    // Another visitor (different real IP behind Cloudflare) is not affected
    $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
        ->withHeaders(['X-Machiavelli-Pin' => '2468', 'X-Forwarded-For' => '203.0.113.7'])
        ->postJson('/api/v1/tools/machiavelli/unlock')
        ->assertNoContent();
});

test('echoes the allowed origin in CORS headers', function () {
    $this->getJson('/api/v1/tools/machiavelli/players')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'https://frontend.test')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');

    $this->call('OPTIONS', '/api/v1/tools/machiavelli/games', server: [
        'HTTP_ORIGIN' => 'https://frontend.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-machiavelli-pin',
    ])->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://frontend.test');
});

test('paginates players when a page is requested', function () {
    foreach (range(1, 25) as $number) {
        Player::create(['name' => sprintf('Player %02d', $number)]);
    }

    $this->getJson('/api/v1/tools/machiavelli/players')
        ->assertOk()
        ->assertJsonCount(25, 'data')
        ->assertJsonMissingPath('meta');

    $this->getJson('/api/v1/tools/machiavelli/players?page=2')
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('data.0.name', 'Player 21')
        ->assertJsonPath('meta', ['current_page' => 2, 'last_page' => 2, 'total' => 25]);

    $this->getJson('/api/v1/tools/machiavelli/players?page=0')->assertUnprocessable();
});

test('remembers a verified PIN only until the PIN changes', function () {
    $newPinHash = Hash::make('new-pin');
    $this->postJson('/api/v1/tools/machiavelli/unlock')->assertNoContent();

    // Verified PIN is cached: no second bcrypt check needed
    $realHasher = Hash::getFacadeRoot();
    Hash::shouldReceive('check')->never();
    $this->postJson('/api/v1/tools/machiavelli/unlock')->assertNoContent();
    Hash::swap($realHasher);

    // PIN changed on the server: the old PIN is rejected immediately
    config(['services.machiavelli.pin_hash' => $newPinHash]);
    $this->postJson('/api/v1/tools/machiavelli/unlock')->assertUnauthorized();
    $this->withHeader('X-Machiavelli-Pin', 'new-pin')->postJson('/api/v1/tools/machiavelli/unlock')->assertNoContent();
});

test('locks out everyone after too many wrong PINs across all IPs', function () {
    // Wrong PINs from many different real IPs, each under the per-IP limit
    foreach (range(1, MachiavelliPin::GLOBAL_MAX_FAILED_ATTEMPTS) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
            ->withHeaders(['X-Machiavelli-Pin' => "wrong{$attempt}", 'X-Forwarded-For' => '203.0.113.' . intdiv($attempt, 5)])
            ->postJson('/api/v1/tools/machiavelli/unlock')
            ->assertUnauthorized();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
        ->withHeaders(['X-Machiavelli-Pin' => '2468', 'X-Forwarded-For' => '198.51.100.1'])
        ->postJson('/api/v1/tools/machiavelli/unlock')
        ->assertTooManyRequests();
});

test('accepts player ids sent as strings', function () {
    [$anna, $bruno] = collect(['Anna', 'Bruno'])->map(fn ($name) => Player::create(['name' => $name]));

    $this->postJson('/api/v1/tools/machiavelli/games', [
        'winner_id' => (string) $anna->id,
        'players' => [
            ['id' => (string) $anna->id, 'points' => '7'],
            ['id' => (string) $bruno->id, 'points' => '12'],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.players.0.points', null)
        ->assertJsonPath('data.players.1.points', 12);
});
