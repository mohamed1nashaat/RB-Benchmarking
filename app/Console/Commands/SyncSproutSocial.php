<?php

namespace App\Console\Commands;

use App\Models\SproutProfile;
use App\Services\SproutSocial\SproutSocialSync;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SyncSproutSocial extends Command
{
    protected $signature = 'sprout:sync {--days=7 : Re-read this many past days (numbers keep changing for a while)} {--from= : Start date (Y-m-d), overrides --days} {--to= : End date (Y-m-d), default today} {--tenant=* : Only profiles linked to these client IDs} {--linked : Only profiles linked to a client} {--no-posts : Skip posts}';

    protected $description = 'Sync Sprout Social profiles, daily organic numbers and posts for the client dashboard Social tab';

    public function handle(SproutSocialSync $sprout): int
    {
        if (! SproutSocialSync::configured()) {
            $this->warn('Sprout Social is not configured (SPROUT_SOCIAL_API_TOKEN).');

            return self::SUCCESS;
        }
        $to = $this->option('to') ?: Carbon::today()->toDateString();
        $from = $this->option('from') ?: Carbon::parse($to)->subDays(max(1, (int) $this->option('days')) - 1)->toDateString();

        $this->info('Profiles: '.$sprout->syncProfiles().' stored.');
        $ids = SproutProfile::query()
            ->when($this->option('tenant'), fn ($q, $t) => $q->whereIn('tenant_id', $t))
            ->when($this->option('linked'), fn ($q) => $q->whereNotNull('tenant_id'))
            ->pluck('customer_profile_id')->all();
        if (! $ids) {
            $this->warn('No profiles to sync.');

            return self::SUCCESS;
        }
        $this->info("Days {$from} to {$to}: ".$sprout->syncDays($from, $to, $ids).' stored for '.count($ids).' profiles.');
        if (! $this->option('no-posts')) {
            $this->info('Posts: '.$sprout->syncPosts($from, $to, $ids).' stored.');
        }

        return self::SUCCESS;
    }
}
