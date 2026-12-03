<?php

use App\Models\ProjectSection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_sections', function (Blueprint $table): void {
            $table->boolean('completes_tasks')->default(false)->after('position');
        });

        DB::table('project_sections')
            ->whereIn(DB::raw('LOWER(TRIM(name))'), ProjectSection::DONE_NAMES)
            ->update(['completes_tasks' => true]);
    }

    public function down(): void
    {
        Schema::table('project_sections', function (Blueprint $table): void {
            $table->dropColumn('completes_tasks');
        });
    }
};
