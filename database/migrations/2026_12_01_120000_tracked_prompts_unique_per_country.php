<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The same question may be tracked once per asking country. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_tracked_prompts', function (Blueprint $table) {
            // Add the new index first: the tenant foreign key needs an index that starts with tenant_id.
            $table->unique(['tenant_id', 'prompt_hash', 'country'], 'ai_tracked_prompts_tenant_hash_country_unique');
        });
        Schema::table('ai_tracked_prompts', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'prompt_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_tracked_prompts', function (Blueprint $table) {
            $table->unique(['tenant_id', 'prompt_hash']);
        });
        Schema::table('ai_tracked_prompts', function (Blueprint $table) {
            $table->dropUnique('ai_tracked_prompts_tenant_hash_country_unique');
        });
    }
};
