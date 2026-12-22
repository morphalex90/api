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
        Schema::table('tools_scans', function (Blueprint $table) {
            // Key of PageFetcher::USER_AGENTS the page was fetched as.
            $table->string('user_agent', 30)->default('default')->after('url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tools_scans', function (Blueprint $table) {
            $table->dropColumn('user_agent');
        });
    }
};
