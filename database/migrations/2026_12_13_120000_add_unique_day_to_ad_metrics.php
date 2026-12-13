<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One metrics row per ad account, campaign and day.
 *
 * The checksum was the only unique key, so loads that built the checksum differently
 * stored the same day twice and doubled the spend. Existing duplicates must be removed
 * before this runs; the migration stops and says how many there are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('ad_metrics')
            ->select('ad_account_id', 'ad_campaign_id', 'date')
            ->groupBy('ad_account_id', 'ad_campaign_id', 'date')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException("ad_metrics has {$duplicates} account/campaign/day groups with more than one row; remove the duplicates first.");
        }

        Schema::table('ad_metrics', function (Blueprint $table) {
            $table->unique(['ad_account_id', 'ad_campaign_id', 'date'], 'ad_metrics_account_campaign_date_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ad_metrics', function (Blueprint $table) {
            $table->dropUnique('ad_metrics_account_campaign_date_unique');
        });
    }
};
