<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\AiVisibilityLiveSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** The AI Visibility report's GA4 and Search Console numbers for every client that has them, without anyone pressing "Sync live data". */
class SyncAiVisibilityGa4 extends Command
{
    protected $signature = 'ai:sync-ga4 {--tenant=* : Only these client IDs}';

    protected $description = 'Sync GA4 and Search Console into the AI Visibility report for every client with a GA4 property or Search Console site';

    public function handle(AiVisibilityLiveSync $sync): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->get()
            ->filter(fn ($t) => filled(data_get($t->settings, 'seo.ga4_property_id')) || filled(data_get($t->settings, 'seo.search_console_site')));
        $failed = 0;

        foreach ($tenants as $tenant) {
            $integration = AiVisibilityLiveSync::integrationFor($tenant);
            if (! $integration) {
                $this->warn("Client {$tenant->id}: no Google connection. Press \"Sync live data\" once in its AI tab.");
                $failed++;

                continue;
            }
            try {
                $n = $sync->sync($tenant, $integration);
                $n === null ? $this->warn("Client {$tenant->id}: ".AiVisibilityLiveSync::NO_DATA) : $this->info("Client {$tenant->id}: {$n} rows or tables updated");
                $failed += $n === null ? 1 : 0;
            } catch (\Throwable $e) {
                $failed++;
                $this->error("Client {$tenant->id}: ".$e->getMessage());
                Log::error('ai:sync-ga4 failed', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
            }
        }

        return $failed && $failed === $tenants->count() ? self::FAILURE : self::SUCCESS;
    }
}
