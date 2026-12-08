<?php

namespace App\Console\Commands;

use App\Models\AiTrackedPrompt;
use App\Models\AiTrackingProfile;
use App\Services\AiTracking\AiEngineClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

class FetchAiSearchVolumes extends Command
{
    protected $signature = 'ai:search-volumes {--tenant=* : Only these client IDs} {--force : Fetch again even if fetched in the last 25 days}';

    protected $description = 'Monthly Google searches for each tracked question in the country it is asked from (DataForSEO, about $0.08 per 1,000 questions). The AI report estimates impressions from them when Search Console has none.';

    public function handle(AiEngineClient $client): int
    {
        if (! AiEngineClient::dataForSeoReady()) {
            $this->error('DataForSEO has no login.');

            return self::FAILURE;
        }
        $tenants = $this->option('tenant') ?: AiTrackingProfile::where('active', true)->pluck('tenant_id')->all();
        $since = Carbon::today()->subDays(25)->toDateString();
        foreach ($tenants as $tenantId) {
            $rows = AiTrackedPrompt::where('tenant_id', $tenantId)->where('active', true)
                ->when(! $this->option('force'), fn ($q) => $q->where(fn ($w) => $w->whereNull('search_volume_on')->orWhere('search_volume_on', '<', $since)))
                ->get();
            foreach ($rows->groupBy(fn ($r) => strtolower((string) $r->country) ?: 'sa') as $cc => $group) {
                // DataForSEO allows 12 of these a minute: space them out, and wait a minute once if the limit is hit anyway.
                $vols = null;
                for ($try = 0; $try < 2 && $vols === null; $try++) {
                    try {
                        $vols = $client->searchVolumes($group->pluck('prompt')->all(), $cc);
                    } catch (\Throwable $e) {
                        $limited = preg_match('/40202|429|rates limit/i', $e->getMessage());
                        if (! $limited || $try === 1) {
                            $this->error("Client {$tenantId}, ".strtoupper($cc).': '.mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200));
                            break;
                        }
                        Sleep::sleep(61);
                    }
                }
                Sleep::sleep(6);
                if ($vols === null) {
                    continue;
                }
                $found = 0;
                foreach ($group as $row) {
                    $k = AiEngineClient::volumeKeyword($row->prompt);
                    $v = $k !== null ? ($vols[$k] ?? 0) : null;
                    $found += $v ? 1 : 0;
                    $row->update(['search_volume' => $v, 'search_volume_on' => Carbon::today()->toDateString()]);
                }
                $this->line("Client {$tenantId}, ".strtoupper($cc).": {$group->count()} questions, {$found} with Google searches, ".number_format($group->sum('search_volume')).' searches a month.');
            }
        }

        return self::SUCCESS;
    }
}
