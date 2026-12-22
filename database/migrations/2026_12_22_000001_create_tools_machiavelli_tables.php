<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tools_machiavelli_players', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->timestamps();
        });

        Schema::create('tools_machiavelli_games', function (Blueprint $table) {
            $table->id();
            $table->foreignId('winner_id')->constrained('tools_machiavelli_players')->restrictOnDelete();
            $table->timestamp('played_at')->index();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tools_machiavelli_game_player', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained('tools_machiavelli_games')->cascadeOnDelete();
            $table->foreignId('player_id')->constrained('tools_machiavelli_players')->restrictOnDelete();
            $table->unsignedSmallInteger('points')->nullable();
            $table->unique(['game_id', 'player_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tools_machiavelli_game_player');
        Schema::dropIfExists('tools_machiavelli_games');
        Schema::dropIfExists('tools_machiavelli_players');
    }
};
