<?php

declare(strict_types=1);

use App\Models\Tools\Star;

beforeEach(function () {
    config([
        'cors.groups.tools' => ['https://tools.test'],
        'cors.allowed_origins' => ['https://tools.test'],
    ]);
    $this->withHeaders(['Origin' => 'https://tools.test']);
});

test('stores one vote per ip', function () {
    $this->postJson('/api/v1/tools/star', ['vote' => 4])->assertOk();
    $this->postJson('/api/v1/tools/star', ['vote' => 5])->assertForbidden();

    expect(Star::count())->toBe(1)
        ->and(Star::first()->vote)->toBe(4);
});

test('rejects invalid votes', function (mixed $vote) {
    $this->postJson('/api/v1/tools/star', ['vote' => $vote])->assertUnprocessable();
})->with([0, 6, 2.5, 'abc', null]);

test('returns the average', function () {
    Star::factory()->create(['vote' => 4]);
    Star::factory()->create(['vote' => 5]);

    $this->getJson('/api/v1/tools/average_star')
        ->assertOk()
        ->assertJson(['count' => 2, 'average' => '4.50']);
});
