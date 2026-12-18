<?php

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
        Schema::table('teams', function (Blueprint $table) {
            $table->string('asana_gid', 32)->nullable()->index()->after('description');
        });

        Schema::table('asana_syncs', function (Blueprint $table) {
            $table->json('summary')->nullable()->after('results');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('asana_syncs', function (Blueprint $table) {
            $table->dropColumn('summary');
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->dropIndex(['asana_gid']);
            $table->dropColumn('asana_gid');
        });
    }
};
