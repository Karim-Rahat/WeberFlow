<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables that keep the Asana id of imported records, so a repeated import updates instead of duplicating.
     *
     * @var list<string>
     */
    private array $tables = ['projects', 'project_sections', 'tasks', 'comments', 'attachments'];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->string('asana_gid', 32)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['asana_gid']);
                $table->dropColumn('asana_gid');
            });
        }
    }
};
