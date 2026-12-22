<?php

declare(strict_types=1);

use App\Http\Controllers\Tools\Machiavelli\GameController;
use App\Http\Controllers\Tools\Machiavelli\PlayerController;
use App\Http\Controllers\Tools\ScanController;
use App\Http\Controllers\Tools\StarController;
use Illuminate\Support\Facades\Route;

// TOOLS

Route::group(['prefix' => 'v1'], function () {
    Route::group(['prefix' => 'tools', 'middleware' => ['cors:tools', 'throttle:tools']], function () {

        Route::post('star', [StarController::class, 'store'])->middleware('throttle:tools-star'); // Create new star - POST api/v1/tools/star
        Route::get('average_star', [StarController::class, 'averageStar']); // Return average value - GET api/v1/tools/average_star

        Route::post('scans', [ScanController::class, 'store'])->middleware('throttle:tools-scan');
        Route::get('scans/{scan_uuid}', [ScanController::class, 'show']);
        Route::get('scans/{scan_uuid}/step_links', [ScanController::class, 'stepLinks']);
        Route::get('scans/{scan_uuid}/step_images', [ScanController::class, 'stepImages']);
        Route::get('scans/{scan_uuid}/step_headings', [ScanController::class, 'stepHeadings']);
        Route::get('scans/{scan_uuid}/step_meta', [ScanController::class, 'stepMeta']);
        Route::get('scans/{scan_uuid}/step_robots', [ScanController::class, 'stepRobots']);
        Route::get('scans/{scan_uuid}/step_sitemap', [ScanController::class, 'stepSitemap']);
        Route::get('scans/{scan_uuid}/step_others', [ScanController::class, 'stepOthers']);
        Route::get('scans/{scan_uuid}/step_structured_data', [ScanController::class, 'stepStructuredData']);
    });

    // MACHIAVELLI

    Route::group(['prefix' => 'tools/machiavelli', 'middleware' => ['cors:machiavelli', 'throttle:machiavelli', 'machiavelli.pin']], function () {
        Route::post('unlock', fn () => response()->noContent()); // Checks the PIN only - POST api/v1/tools/machiavelli/unlock

        Route::get('players', [PlayerController::class, 'index']);
        Route::post('players', [PlayerController::class, 'store']);
        Route::put('players/{player}', [PlayerController::class, 'update']);
        Route::delete('players/{player}', [PlayerController::class, 'destroy']);

        Route::get('games', [GameController::class, 'index']);
        Route::post('games', [GameController::class, 'store']);
        Route::put('games/{game}', [GameController::class, 'update']);
        Route::delete('games/{game}', [GameController::class, 'destroy']);
    });
});
