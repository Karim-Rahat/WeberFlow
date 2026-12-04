<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Formatted comments keep the editor's document next to the plain-text body used by email and search.
     */
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->json('content')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('content');
        });
    }
};
