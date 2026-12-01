<?php

namespace App\Console\Commands;

use App\Services\AiTracking\PromptTracker;
use Illuminate\Console\Command;

class AddAiPromptCountries extends Command
{
    protected $signature = 'ai:add-countries {tenant : Client ID} {countries* : Two-letter country codes, e.g. eg ae qa jo} {--top=50 : How many of the top questions to copy to each country} {--from=sa : The country the questions are asked from now}';

    protected $description = 'Ask a client\'s top tracked questions from more countries (copies them, leaving out questions about the home country)';

    public function handle(PromptTracker $tracker): int
    {
        $added = $tracker->copyToCountries((int) $this->argument('tenant'), $this->argument('countries'), (int) $this->option('top'), strtolower((string) $this->option('from')));
        foreach ($added as $cc => $n) {
            $this->info(strtoupper($cc).": {$n} questions added.");
        }
        $this->line('Raise AI_TRACKING_MAX_PROMPTS if the active questions now exceed it, or the weekly run leaves the lowest-volume ones out.');

        return self::SUCCESS;
    }
}
