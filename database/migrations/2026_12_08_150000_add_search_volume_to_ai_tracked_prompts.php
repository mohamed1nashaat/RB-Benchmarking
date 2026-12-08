<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * search_volume: monthly Google searches for the question in the country it is asked from (ai:search-volumes).
     * 'volume' stays the priority score; copies made by ai:add-countries carry the home country's volume there,
     * so only original rows start with a search volume.
     */
    public function up(): void
    {
        Schema::table('ai_tracked_prompts', function (Blueprint $table) {
            $table->unsignedInteger('search_volume')->nullable()->after('volume');
            $table->date('search_volume_on')->nullable()->after('search_volume');
        });
        DB::table('ai_tracked_prompts')->whereNotNull('volume')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', 'not like', 'countries-%'))
            ->update(['search_volume' => DB::raw('volume')]);
    }

    public function down(): void
    {
        Schema::table('ai_tracked_prompts', function (Blueprint $table) {
            $table->dropColumn(['search_volume', 'search_volume_on']);
        });
    }
};
