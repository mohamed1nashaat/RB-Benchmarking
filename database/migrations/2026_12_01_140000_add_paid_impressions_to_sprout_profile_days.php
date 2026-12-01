<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Facebook and Instagram split impressions into organic and paid (boosts and ads); other networks do not. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sprout_profile_days', function (Blueprint $table) {
            $table->bigInteger('impressions_organic')->nullable()->after('impressions');
            $table->bigInteger('impressions_paid')->nullable()->after('impressions_organic');
        });
    }

    public function down(): void
    {
        Schema::table('sprout_profile_days', function (Blueprint $table) {
            $table->dropColumn(['impressions_organic', 'impressions_paid']);
        });
    }
};
