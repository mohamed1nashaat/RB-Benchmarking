<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sprout Social: the agency's social profiles, their daily analytics and their posts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sprout_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_profile_id')->unique();
            $table->string('network_type', 40);
            $table->string('name')->nullable();
            $table->string('native_name')->nullable();
            $table->string('link', 500)->nullable();
            $table->json('group_ids')->nullable();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();   // the client it belongs to
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sprout_profile_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_profile_id');
            $table->date('date');
            $table->bigInteger('followers')->nullable();
            $table->integer('net_follower_growth')->nullable();
            $table->bigInteger('impressions')->nullable();
            $table->bigInteger('engagements')->nullable();
            $table->bigInteger('reactions')->nullable();
            $table->bigInteger('comments')->nullable();
            $table->bigInteger('shares')->nullable();
            $table->bigInteger('link_clicks')->nullable();
            $table->bigInteger('video_views')->nullable();
            $table->integer('posts_sent')->nullable();
            $table->timestamps();
            $table->unique(['customer_profile_id', 'date']);
        });

        Schema::create('sprout_posts', function (Blueprint $table) {
            $table->id();
            $table->string('guid', 191)->unique();
            $table->unsignedBigInteger('customer_profile_id')->index();
            $table->timestamp('created_time')->index();
            $table->string('post_type', 60)->nullable();
            $table->text('text')->nullable();
            $table->string('perma_link', 1000)->nullable();
            $table->bigInteger('impressions')->nullable();
            $table->bigInteger('engagements')->nullable();
            $table->bigInteger('reactions')->nullable();
            $table->bigInteger('comments')->nullable();
            $table->bigInteger('shares')->nullable();
            $table->bigInteger('link_clicks')->nullable();
            $table->bigInteger('video_views')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sprout_posts');
        Schema::dropIfExists('sprout_profile_days');
        Schema::dropIfExists('sprout_profiles');
    }
};
