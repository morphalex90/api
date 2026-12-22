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
            // Output of ScanRunner::run(). Null for scans created before results were stored.
            $table->json('results')->nullable()->after('ip_address');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tools_scans', function (Blueprint $table) {
            $table->dropColumn('results');
        });
    }
};
