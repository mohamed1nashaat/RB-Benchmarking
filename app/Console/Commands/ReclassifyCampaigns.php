<?php

namespace App\Console\Commands;

use App\Models\AdCampaign;
use App\Services\CampaignClassifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fixes campaign classification written by older sync logic:
 * - Sub-Category values that are not one of the account category's sub-categories (all platforms)
 * - Google: numeric channel codes, "Google" placeholders, missing objective/funnel/journey,
 *   and Search/Shopping/PMax campaigns wrongly marked awareness/TOF.
 * Fields a person set by hand (manual_fields) are never touched. Dry run unless --apply.
 */
class ReclassifyCampaigns extends Command
{
    protected $signature = 'campaigns:reclassify {--apply : Write the changes (default is a dry run)} {--sample=15 : Example changes to print} {--platform= : Only this platform (e.g. google)}';

    protected $description = 'Re-derive campaign Sub-Category, Google objective/funnel/journey/channel, and Meta/Snapchat/TikTok objective/funnel';

    public function handle(): int
    {
        CampaignClassifier::flushCache();
        $apply = (bool) $this->option('apply');
        $changes = [];
        $counts = ['sub_industry' => 0, 'channel_type' => 0, 'objective' => 0, 'funnel_stage' => 0, 'user_journey' => 0];

        $campaigns = AdCampaign::withoutGlobalScopes()->with('adAccount.integration')->get();
        foreach ($campaigns as $c) {
            if (! $c->adAccount) {
                continue;
            }
            if ($this->option('platform') && $c->adAccount->integration?->platform !== $this->option('platform')) {
                continue;
            }
            $locked = (array) ($c->manual_fields ?? []);
            $new = [];

            $sub = CampaignClassifier::resolveSubCategory($c->sub_industry, $c->name, $c->adAccount);
            if ($sub !== false && $sub !== $c->sub_industry && ! in_array('sub_industry', $locked, true)) {
                $new['sub_industry'] = $sub;
            }

            if ($c->adAccount->integration?->platform === 'google') {
                $cls = CampaignClassifier::google($c->channel_type, $c->name, (array) data_get($c->campaign_config, 'optimization_goals', []), $c->adAccount->industry);
                $wasPlaceholder = $c->channel_type === 'Google' || $c->channel_type === null || ctype_digit((string) $c->channel_type);
                $wronglyAwareness = $c->objective === 'awareness'
                    && in_array($cls['channel'], ['SEARCH', 'SHOPPING', 'PERFORMANCE_MAX', 'SMART', 'LOCAL_SERVICES'], true);

                if ($cls['channel'] && $cls['channel'] !== $c->channel_type) {
                    $new['channel_type'] = $cls['channel'];
                }
                if (! in_array('objective', $locked, true) && $cls['objective'] && $cls['objective'] !== $c->objective && ($c->objective === null || $wronglyAwareness || ($wasPlaceholder && $c->objective === 'awareness'))) {
                    $new['objective'] = $cls['objective'];
                }
                $objective = $new['objective'] ?? $c->objective;
                $funnel = CampaignClassifier::googleFunnel($cls['channel'], (string) $c->name, $objective);
                if (! in_array('funnel_stage', $locked, true) && $funnel && $funnel !== $c->funnel_stage) {
                    $new['funnel_stage'] = $funnel;
                }
                if (! in_array('user_journey', $locked, true) && ! $c->user_journey) {
                    $new['user_journey'] = 'landing_page';
                }
            }

            // Meta / Snapchat / TikTok: use the advertiser's own objective on the platform.
            if (in_array($c->adAccount->integration?->platform, ['facebook', 'snapchat', 'tiktok'], true)) {
                $po = CampaignClassifier::platformObjective($c->adAccount->integration->platform, CampaignClassifier::rawPlatformObjective((array) $c->campaign_config));
                if ($po) {
                    if (! in_array('objective', $locked, true) && $po['objective'] !== $c->objective) {
                        $new['objective'] = $po['objective'];
                    }
                    if (! in_array('funnel_stage', $locked, true) && $po['funnel'] !== $c->funnel_stage) {
                        $new['funnel_stage'] = $po['funnel'];
                    }
                }
            }

            if ($new) {
                foreach (array_keys($new) as $f) {
                    $counts[$f]++;
                }
                $changes[] = [$c, $new];
            }
        }

        $this->info(($apply ? 'Applying' : 'Dry run').': '.count($changes).' of '.$campaigns->count().' campaigns change.');
        foreach ($counts as $f => $n) {
            $this->line("  {$f}: {$n}");
        }
        foreach (array_slice($changes, 0, (int) $this->option('sample')) as [$c, $new]) {
            $diff = collect($new)->map(fn ($v, $k) => "{$k}: ".($c->{$k} ?? '∅').' → '.($v ?? '∅'))->implode(' | ');
            $this->line("  #{$c->id} ".mb_substr($c->name, 0, 45)." — {$diff}");
        }

        if ($apply && $changes) {
            DB::transaction(function () use ($changes) {
                foreach ($changes as [$c, $new]) {
                    // Write directly: these values are already final, so skip the model's re-derivation.
                    DB::table('ad_campaigns')->where('id', $c->id)->update($new + ['updated_at' => now()]);
                }
            });
            $this->info('Done.');
        }

        return self::SUCCESS;
    }
}
