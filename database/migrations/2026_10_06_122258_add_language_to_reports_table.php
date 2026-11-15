<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // On a fresh database this runs before create_reports_table, which already includes these columns.
        if (! Schema::hasTable('reports') || Schema::hasColumn('reports', 'language')) {
            return;
        }
        Schema::table('reports', function (Blueprint $table) {
            $table->string('language', 5)->default('en')->after('industry');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
