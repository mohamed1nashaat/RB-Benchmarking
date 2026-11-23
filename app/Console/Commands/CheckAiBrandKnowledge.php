<?php

namespace App\Console\Commands;

use App\Models\AiTrackingProfile;
use App\Services\AiTracking\BrandKnowledgeCheck;
use Illuminate\Console\Command;

class CheckAiBrandKnowledge extends Command
{
    protected $signature = 'ai:brand-check {--tenant=* : Only these client IDs} {--brand=* : Only these competitor names (the client is always checked)} {--top=5 : Competitors to check, the ones AIs named most in the last 30 days} {--engine=* : chatgpt, gemini, claude, perplexity or google_ai_mode} {--force : Ask again even if already checked this month}';

    protected $description = 'Ask each AI what it knows about the client and its main competitors, from memory and with web search, in Arabic and English';

    public function handle(BrandKnowledgeCheck $check): int
    {
        $profiles = AiTrackingProfile::where('active', true)->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('tenant_id', $ids))->get();
        foreach ($profiles as $profile) {
            $brands = $check->brandsFor($profile, (int) $this->option('top'), $this->option('brand'));
            $this->line("Client {$profile->tenant_id}: ".implode(', ', array_column($brands, 'name')));
            $s = $check->run($profile, $brands, $this->option('engine'), (bool) $this->option('force'));
            $this->info("  asked {$s['asked']}, already done this month {$s['skipped']}, failed {$s['failed']}");
        }

        return self::SUCCESS;
    }
}
