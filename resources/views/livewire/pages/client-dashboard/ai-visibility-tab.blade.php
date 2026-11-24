@if($activeTabIndex === 3 || $activeTabIndex === 4)
@php
    // Tab 4 (Semrush AI Visibility) shows the same report from Semrush only: no settings or comparison page.
    $avSemrushTab = $activeTabIndex === 4;
    $avSection = $avSemrushTab ? 'overview' : $aiVisibilitySection;
@endphp
@php
    $allMonths = collect($aiMonths ?? []);
    $months = $aiPeriodMonths > 0 ? $allMonths->take(-$aiPeriodMonths) : $allMonths;
    $latestM = $months->last();
    $prevM = $months->slice(-2, 1)->first();
    $monthLabels = $months->pluck('month')->map(fn($m) => \Carbon\Carbon::parse($m)->format('M Y'))->values();
    $totalAiImpr = $months->sum('ai_impressions');
    $totalAiSess = $months->sum('ai_sessions');
    $totalAiRev = $months->sum('ai_revenue');
    $totalAiKE = $months->sum('ai_key_events');
    $clarityCit = $aiSnapshot['clarity_citations'] ?? null;
    $aiDelta = fn($a, $b) => (!isset($a) || !isset($b) || (float)$b == 0.0) ? null : round(($a - $b) / $b * 100, 1);
    $impressionsDelta = $aiDelta($latestM['ai_impressions'] ?? null, $prevM['ai_impressions'] ?? null);
    $sessionsDelta = $aiDelta($latestM['ai_sessions'] ?? null, $prevM['ai_sessions'] ?? null);
    $revDelta = $aiDelta($latestM['ai_revenue'] ?? null, $prevM['ai_revenue'] ?? null);
    $keDelta = $aiDelta($latestM['ai_key_events'] ?? null, $prevM['ai_key_events'] ?? null);
    // Overview and comparisons need summary fields only, not the full response exports.
    $comparisonReportMonth = \App\Models\SemrushReport::where('tenant_id', $clientId)->max('report_month');
    $comparisonReports = \App\Models\SemrushReport::where('tenant_id', $clientId)->where('report_month', $comparisonReportMonth)
        ->get(['domain', 'is_client', 'metrics', 'report_month'])->keyBy('domain');
    $clientReport = $comparisonReports->firstWhere('is_client', true);
    $clientSemrush = $clientReport?->metrics ?? [];
    $clientSnapshotMatches = !$comparisonReportMonth || ($aiSnapshot['report_month'] ?? null) === $comparisonReportMonth;
    $semrushScore = ($clientSnapshotMatches ? ($aiSnapshot['semrush_score'] ?? null) : null) ?? $clientSemrush['overall_score'] ?? null;
    $snapshotLabel = $comparisonReportMonth ?? $aiSnapshot['report_month'] ?? 'No snapshot';
    $trafficLabel = $months->isNotEmpty() ? \Carbon\Carbon::parse($months->first()['month'])->format('M Y').' – '.\Carbon\Carbon::parse($months->last()['month'])->format('M Y') : 'No traffic data';
    $metricSum = fn($rows, $key) => collect($rows)->contains(fn($row) => isset($row[$key])) ? collect($rows)->sum($key) : null;
    $allEntities = collect([[
        'name' => $dashboardData['client']['name'] ?? 'Client', 'is_client' => true, 'comp_id' => null,
        'domain' => $clientReport?->domain, 'semrush_score' => $semrushScore,
        'topics' => ($clientSnapshotMatches ? ($aiSnapshot['semrush_topics_count'] ?? null) : null) ?? $clientSemrush['topics'] ?? null,
        'prompts' => ($clientSnapshotMatches ? ($aiSnapshot['semrush_prompts_count'] ?? null) : null) ?? $clientSemrush['prompts'] ?? null,
        'mentions' => $clientSemrush['mentions'] ?? null, 'citations' => $clientSemrush['citations'] ?? null,
        'cited_pages' => $clientSemrush['cited_pages'] ?? null, 'cited_sources' => $clientSemrush['cited_sources'] ?? null,
        'monthly_audience' => $clientSemrush['monthly_audience'] ?? null, 'estimated_gemini_visits' => $clientSemrush['estimated_gemini_visits'] ?? null,
        'ai_impressions' => $metricSum($aiMonths ?? [], 'ai_impressions'), 'ai_sessions' => $metricSum($aiMonths ?? [], 'ai_sessions'), 'clarity' => $clarityCit,
    ]]);
    foreach ($competitors ?? [] as $comp) {
        $host = preg_replace('/^www\./', '', strtolower(parse_url(str_contains($comp['website'] ?? '', '://') ? $comp['website'] : 'https://'.($comp['website'] ?? ''), PHP_URL_HOST) ?? ''));
        $m = $comparisonReports->get($host)?->metrics ?? [];
        $v = $comp['latest_visibility'] ?? [];
        $matchingVisibility = !$comparisonReportMonth || ($v['report_month'] ?? null) === $comparisonReportMonth;
        $allEntities->push([
            'name' => $comp['name'], 'is_client' => false, 'comp_id' => $comp['id'], 'domain' => $host,
            'semrush_score' => ($matchingVisibility ? ($v['semrush_score'] ?? null) : null) ?? $m['overall_score'] ?? null,
            'topics' => ($matchingVisibility ? ($v['semrush_topics_count'] ?? null) : null) ?? $m['topics'] ?? null, 'prompts' => $m['prompts'] ?? null,
            'mentions' => $m['mentions'] ?? null, 'citations' => $m['citations'] ?? null,
            'cited_pages' => $m['cited_pages'] ?? null, 'cited_sources' => $m['cited_sources'] ?? null,
            'monthly_audience' => $m['monthly_audience'] ?? null, 'estimated_gemini_visits' => $m['estimated_gemini_visits'] ?? null,
            'ai_impressions' => $metricSum($comp['visibility'] ?? [], 'ai_impressions'), 'ai_sessions' => $metricSum($comp['visibility'] ?? [], 'ai_sessions'), 'clarity' => $v['clarity_citations'] ?? null,
        ]);
    }
    $entitiesWithScore = $allEntities->filter(fn($e) => $e['semrush_score'] !== null)->sortByDesc('semrush_score')->values();
@endphp
<div class="ai-workspace" data-testid="ai-visibility-workspace">
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:10px">
        @if($avSection === 'settings')
            <button type="button" wire:click="setAiVisibilitySection('overview')" class="btn-secondary">Back to report</button>
        @else
            {{-- Period: one field. Opens quick periods, "last N days" (like Shopify) and custom dates. --}}
            @php
                $periodNames = ['7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 3 months', '6m' => 'Last 6 months', '12m' => 'Last 12 months', 'this_month' => 'This month', 'last_month' => 'Last month'];
                $periodName = $aiPreset === 'days' && $aiDays ? 'Last '.$aiDays.' days' : ($periodNames[$aiPreset] ?? 'Custom');
                $periodDates = $aiFrom && $aiTo ? \App\Services\AiVisibilityPartOne::rangeLabel($aiFrom, $aiTo) : '';
            @endphp
            <div class="ai-period" data-testid="ai-period" x-data="{ open: false }" @keydown.escape.window="open = false" style="position:relative">
                <button type="button" @click="open = !open" :aria-expanded="open.toString()" aria-haspopup="dialog" class="input-field"
                    style="display:inline-flex;align-items:center;gap:8px;width:auto;cursor:pointer;padding:6px 12px;white-space:nowrap">
                    <x-heroicon-o-calendar-days class="w-4 h-4" style="opacity:.7" />
                    <span style="font-weight:600">{{ $periodName }}</span>
                    @if($periodDates)<span style="color:var(--ai-muted)">{{ $periodDates }}</span>@endif
                    <x-heroicon-o-chevron-down class="w-3.5 h-3.5" style="opacity:.6" />
                </button>
                <style>.ai-period-pop{background:#161b22}html[data-theme="light"] .ai-period-pop{background:#fff}</style>
                <div x-show="open" x-cloak @click.outside="open = false" role="dialog" aria-label="Choose a period" class="ai-period-pop"
                    style="position:absolute;right:0;top:calc(100% + 6px);z-index:40;width:min(300px,calc(100vw - 32px));border:1px solid var(--ai-border);border-radius:12px;box-shadow:0 12px 32px rgba(0,0,0,.3);padding:8px">
                    @foreach($periodNames as $key => $lbl)
                        <button type="button" wire:click="setAiPeriod('{{ $key }}')" @click="open = false"
                            style="display:flex;width:100%;justify-content:space-between;align-items:center;padding:7px 10px;border:0;cursor:pointer;border-radius:8px;font-size:13px;text-align:left;color:var(--ai-text);{{ $aiPreset === $key ? 'background:rgba(239,68,68,.14);font-weight:600' : 'background:transparent' }}">
                            <span>{{ $lbl }}</span>@if($aiPreset === $key)<x-heroicon-o-check class="w-4 h-4" style="color:#EF4444" />@endif
                        </button>
                    @endforeach
                    <div style="border-top:1px solid var(--ai-border);margin:8px 0;padding-top:10px;display:flex;align-items:center;gap:8px;font-size:13px;color:var(--ai-text);padding-left:10px">
                        Last
                        <input type="number" min="1" max="400" inputmode="numeric" wire:model.live.debounce.600ms="aiDays" value="{{ $aiDays }}" placeholder="N" aria-label="Last number of days"
                            class="input-field" style="width:76px;padding:5px 8px;{{ $aiPreset === 'days' ? 'border-color:#EF4444' : '' }}">
                        days
                    </div>
                    <div style="border-top:1px solid var(--ai-border);margin-top:8px;padding:10px 10px 4px">
                        <span class="micro-label">Custom dates</span>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:6px">
                            <input type="date" wire:model.live="aiFrom" value="{{ $aiFrom }}" aria-label="From" class="input-field" style="padding:5px 8px;min-width:0" max="{{ $aiTo ?: now()->toDateString() }}">
                            <input type="date" wire:model.live="aiTo" value="{{ $aiTo }}" aria-label="To" class="input-field" style="padding:5px 8px;min-width:0" min="{{ $aiFrom }}" max="{{ now()->toDateString() }}">
                        </div>
                    </div>
                </div>
            </div>
            @if($avSemrushTab)
            @elseif($avSection === 'semrush')
                <button type="button" wire:click="setAiVisibilitySection('overview')" class="btn-secondary">Back to report</button>
            @else
                <button type="button" wire:click="setAiVisibilitySection('semrush')" class="btn-secondary" data-testid="ai-compare-semrush">Compare with Semrush</button>
                <button type="button" wire:click="setAiVisibilitySection('settings')" class="btn-secondary">Data &amp; settings</button>
            @endif
        @endif
    </div>

    @if($avSection === 'settings')
        <div class="space-y-6 mt-6" data-ai-section="settings">
            @include('livewire.pages.client-dashboard.ai-data-settings')
            <div>@include('livewire.pages.client-dashboard.ai-competitors')</div>
            <div x-data="{ open: false }">
                <button type="button" class="btn-secondary" @click="open = !open" :aria-expanded="open.toString()" aria-controls="air-explorer"><span x-text="open ? 'Hide topic & prompt explorer' : 'Show topic & prompt explorer'">Show topic &amp; prompt explorer</span></button>
                <div id="air-explorer" x-show="open" x-cloak class="mt-4">
                    @if($comparisonReports->isNotEmpty())
                        @include('livewire.pages.client-dashboard.semrush-exports')
                    @elseif(!empty($aiSnapshot['semrush_top_topics']))
                        @include('livewire.pages.client-dashboard.ai-legacy-topics')
                    @else
                        <div class="card ai-empty-state"><h3>No topic or prompt exports yet</h3><p>Imported Semrush records will appear here.</p></div>
                    @endif
                </div>
            </div>
        </div>
    @elseif($avSemrushTab)
        @if($aiSemrush ?? null)
        <div wire:key="avs-{{ $aiSemrush['month'] }}" data-ai-section="semrush-report">
            @include('livewire.pages.client-dashboard.ai-report.av', ['av' => $aiSemrush, 'avTitle' => 'Semrush AI Visibility Report'])
        </div>
        @endif
    @elseif($avSection === 'semrush' && ($aiCompare ?? null))
        <div wire:key="avc-{{ $aiCompare['from'] }}-{{ $aiCompare['to'] }}" data-ai-section="semrush">
            @include('livewire.pages.client-dashboard.ai-report.semrush-compare', ['cmp' => $aiCompare])
        </div>
    @elseif($aiPartOne)
        <div wire:key="av-{{ $aiPartOne['month'] }}" data-ai-section="report">
            @include('livewire.pages.client-dashboard.ai-report.av', ['av' => $aiPartOne])
        </div>
    @endif
    @include('livewire.pages.client-dashboard.ai-snapshot-form')
</div>
@endif
