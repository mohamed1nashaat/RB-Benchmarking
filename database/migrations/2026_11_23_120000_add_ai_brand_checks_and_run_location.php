<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The country each tracked answer was actually asked from (null = the AI took no location).
        Schema::table('ai_prompt_runs', function (Blueprint $table) {
            $table->string('location', 8)->nullable()->after('engine');
        });

        // Brand knowledge check: what each AI says when asked about a brand directly,
        // once from memory (no web search) and once with web search, in Arabic and English.
        Schema::create('ai_brand_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('brand');
            $table->boolean('is_client')->default(false);
            $table->string('engine', 32);
            $table->string('mode', 8);        // memory | web
            $table->char('language', 2);      // ar | en
            $table->string('location', 8)->nullable();
            $table->string('model')->nullable();
            $table->date('run_on');
            $table->string('status', 10)->default('ok');
            $table->text('prompt');
            $table->longText('answer')->nullable();
            $table->json('facts')->nullable();
            $table->json('sources')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'brand', 'engine', 'mode', 'language', 'run_on'], 'ai_brand_checks_unique');
            $table->index(['tenant_id', 'run_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_brand_checks');
        Schema::table('ai_prompt_runs', function (Blueprint $table) {
            $table->dropColumn('location');
        });
    }
};
