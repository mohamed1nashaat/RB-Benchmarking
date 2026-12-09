<?php

namespace App\Console\Commands;

use App\Models\AiTrackingProfile;
use App\Services\AiTracking\AiEngineClient;
use App\Services\AiTracking\PromptTracker;
use Illuminate\Console\Command;

class TrackAiPrompts extends Command
{
    protected $signature = 'ai:track-prompts {--tenant=* : Only these client IDs} {--engine=* : chatgpt, gemini, perplexity, claude, google_ai_overview, google_ai_mode or ollama} {--limit= : Max prompts per client} {--force : Ask again even if already asked this month} {--seed : Copy Semrush prompts in first} {--rescore : Only re-score saved answers against the current competitor names; asks no AI} {--sentiment : With --rescore, also rate the tone of named brands that have none yet (Ollama)}';

    protected $description = 'Ask each client\'s tracked prompts to ChatGPT, Gemini and Perplexity and record mentions, rank and citations';

    public function handle(PromptTracker $tracker): int
    {
        if ($this->option('rescore')) {
            $profiles = AiTrackingProfile::when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('tenant_id', $ids))->get();
            foreach ($profiles as $profile) {
                $s = $tracker->rescore($profile, (bool) $this->option('sentiment'));
                $this->info("Client {$profile->tenant_id}: re-scored {$s['answers']} answers, {$s['changed']} changed.");
            }

            return self::SUCCESS;
        }

        $available = AiEngineClient::available();
        if (! $available) {
            $this->warn('No AI engine has an API key. Set OPENAI_API_KEY, GEMINI_API_KEY, PERPLEXITY_API_KEY or DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD in .env.');
        }

        if ($this->option('seed')) {
            foreach ($this->option('tenant') as $id) {
                $this->info("Client {$id}: added ".$tracker->seedFromSemrush((int) $id, (int) ($this->option('limit') ?: config('services.ai_tracking.max_prompts', 50))).' Semrush prompts.');
            }
        }
        if (! $available) {
            return self::SUCCESS;
        }

        $profiles = AiTrackingProfile::where('active', true)
            ->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('tenant_id', $ids))->get();

        foreach ($profiles as $profile) {
            $engines = $tracker->enginesFor($profile, $this->option('engine'));
            $this->line("Client {$profile->tenant_id}: ".implode(', ', array_map([AiEngineClient::class, 'label'], $engines)));
            $stats = $tracker->run($profile, $this->option('engine'), (bool) $this->option('force'), $this->option('limit') ? (int) $this->option('limit') : null);
            $this->info("  asked {$stats['asked']}, already done this month {$stats['skipped']}, failed {$stats['failed']}");
        }

        return self::SUCCESS;
    }
}
