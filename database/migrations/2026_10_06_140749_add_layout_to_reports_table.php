<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // On a fresh database this runs before create_reports_table, which already includes these columns.
        if (! Schema::hasTable('reports') || Schema::hasColumn('reports', 'layout')) {
            return;
        }
        Schema::table('reports', function (Blueprint $table) {
            $table->json('layout')->nullable()->after('sections');
            $table->string('client_name', 255)->nullable()->after('name');
            $table->string('share_token', 64)->nullable()->unique()->after('sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['layout', 'client_name', 'share_token']);
        });
    }
};
