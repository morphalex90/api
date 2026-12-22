<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Every scan step looks the scan up by uuid.
        Schema::table('tools_scans', function (Blueprint $table) {
            $table->unique('uuid');
        });

        // One vote per IP: keep the first vote of any duplicates left by past races, then enforce it.
        $keep = DB::table('tools_stars')->selectRaw('MIN(id) as id')->groupBy('ip_address')->pluck('id');
        DB::table('tools_stars')->whereNotIn('id', $keep)->delete();

        Schema::table('tools_stars', function (Blueprint $table) {
            $table->unique('ip_address');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tools_stars', function (Blueprint $table) {
            $table->dropUnique(['ip_address']);
        });

        Schema::table('tools_scans', function (Blueprint $table) {
            $table->dropUnique(['uuid']);
        });
    }
};
