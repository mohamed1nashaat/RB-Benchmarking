{{-- Google Ads detail: live from the Google Ads API for this campaign and date range. --}}
@php
    $cur = $adAccount['currency'] ?? '';
    $n = fn ($v, $d = 0) => $v === null ? '—' : number_format((float) $v, $d);
    $money = fn ($v, $d = 2) => $v === null ? '—' : $cur.' '.number_format((float) $v, $d);
    $pct = fn ($v, $d = 1) => $v === null ? '—' : number_format((float) $v, $d).'%';
    $x = fn ($v) => $v === null ? '—' : number_format((float) $v, 2).'x';
    $data = $googleInsights['data'] ?? [];
    $ov = $data['overview']['rows'][0] ?? null;
    $isVideo = !empty($data['video']['rows']);
    $tabs = ['overview' => 'Overview', 'search' => 'Search terms', 'keywords' => 'Keywords', 'ads' => 'Ad groups & ads', 'when_where' => 'When & where', 'conversions' => 'Conversions'] + ($isVideo ? ['video' => 'Video'] : []);
    $sectionError = fn ($key) => $data[$key]['error'] ?? null;
@endphp

<div class="card p-6" @if(!$googleInsights) wire:init="loadInsights" @endif>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-base font-semibold tracking-tight text-white flex items-center gap-2">
                <x-heroicon-o-magnifying-glass-circle class="w-5 h-5 text-gray-400" />
                Google Ads detail
            </h3>
            <p class="mt-1 text-sm text-gray-500">
                Live from the Google Ads API · amounts in {{ $cur }} (the ad account's currency)
                @if($googleInsights) · {{ \Carbon\Carbon::parse($googleInsights['range'][0])->format('M j, Y') }} – {{ \Carbon\Carbon::parse($googleInsights['range'][1])->format('M j, Y') }} @endif
                · refreshed every 6 hours
            </p>
        </div>
        @if($googleInsights)
            <button type="button" wire:click="refreshInsights" wire:loading.attr="disabled" wire:target="refreshInsights" class="btn-secondary">
                <x-heroicon-o-arrow-path class="h-4 w-4 me-2" wire:loading.class="animate-spin" wire:target="refreshInsights" />
                Refresh from Google
            </button>
        @endif
    </div>

    @if(!$googleInsights)
        <div class="mt-6 flex items-center gap-3 text-sm text-gray-400">
            <x-heroicon-o-arrow-path class="h-4 w-4 animate-spin" /> Loading search terms, keywords, impression share and more from Google…
        </div>
    @else
        <nav class="mt-5 border-b border-white/10 flex gap-6 overflow-x-auto" aria-label="Google Ads detail sections">
            @foreach($tabs as $key => $label)
                <button type="button" wire:click="setInsightsTab('{{ $key }}')" aria-current="{{ $insightsTab === $key ? 'page' : 'false' }}"
                    class="whitespace-nowrap pb-3 -mb-px text-sm border-b-2 {{ $insightsTab === $key ? 'border-brand-500 text-white font-medium' : 'border-transparent text-gray-500 hover:text-gray-300' }}">{{ $label }}</button>
            @endforeach
        </nav>

        <div class="mt-5" wire:loading.class="opacity-50" wire:target="setInsightsTab,refreshInsights">
        @if($insightsTab === 'overview')
            @if(!$ov)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('overview') ?? 'Google returned no activity for this campaign in this date range.' }}</p></div>
            @else
                @php
                    // Lead campaigns usually count each conversion as value 1: ROAS would be meaningless there.
                    $valueIsCount = $ov['conversions'] > 0 && $ov['value'] <= $ov['conversions'] * 1.01;
                @endphp
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                    @foreach([
                        ['Impressions', $n($ov['impressions'])], ['Clicks', $n($ov['clicks'])], ['CTR', $pct($ov['ctr'], 2)],
                        ['Avg. CPC', $money($ov['cpc'])], ['Cost', $money($ov['cost'])], ['Conversions', $n($ov['conversions'], 1)],
                        ['Conv. rate', $pct($ov['cvr'], 2)], ['Cost / conv.', $money($ov['cpa'])], ['Conv. value', $money($ov['value'])],
                        ['ROAS', $valueIsCount ? 'n/a' : $x($ov['roas'])], ['All conversions', $n($ov['all_conversions'], 1)], ['View-through conv.', $n($ov['view_through'])],
                    ] as [$label, $value])
                        <div class="rounded-lg border border-white/8 bg-white/[0.02] px-3 py-2.5">
                            <p class="kpi-label">{{ $label }}</p>
                            <p class="mt-1 text-lg font-semibold text-white tabular-nums">{{ $value }}</p>
                        </div>
                    @endforeach
                </div>

                @if($valueIsCount)
                    <p class="mt-2 text-xs text-gray-500">ROAS is not shown: conversions here carry a value of 1 each (lead counts, not revenue).</p>
                @endif
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                    <div>
                        <h4 class="text-sm font-semibold text-white">Impression share</h4>
                        @if($ov['impression_share'] === null)
                            <p class="mt-2 text-sm text-gray-500">Impression share is reported for Search and Shopping campaigns only.</p>
                        @else
                            <p class="mt-1 text-xs text-gray-500">Share of eligible searches where the ads showed, and why the rest were missed.</p>
                            <div class="mt-3 space-y-3">
                                @foreach([
                                    ['Impression share', $ov['impression_share'], 'bg-brand-500'],
                                    ['Lost to budget', $ov['lost_budget'], 'bg-amber-500'],
                                    ['Lost to ad rank', $ov['lost_rank'], 'bg-gray-500'],
                                    ['Top of page share', $ov['top_share'], 'bg-brand-500/70'],
                                    ['Absolute top share', $ov['abs_top_share'], 'bg-brand-500/50'],
                                ] as [$label, $v, $color])
                                    <div>
                                        <div class="flex justify-between text-xs"><span class="text-gray-400">{{ $label }}</span><span class="text-white tabular-nums">{{ $pct($v) }}</span></div>
                                        <div class="mt-1 h-2 rounded-full bg-white/8 overflow-hidden"><div class="h-2 rounded-full {{ $color }}" style="width: {{ min(100, max(0, (float) $v)) }}%"></div></div>
                                    </div>
                                @endforeach
                            </div>
                            @php $lb = (float) $ov['lost_budget']; $lr = (float) $ov['lost_rank']; @endphp
                            @if($lb >= 10 || $lr >= 10)
                                <p class="mt-3 text-xs text-gray-400 leading-relaxed">
                                    @if($lb >= 10)<span class="text-amber-400">{{ $pct($lb, 0) }} of searches were missed because the budget ran out</span>; a higher budget would show the ads more often. @endif
                                    @if($lr >= 10)<span class="text-gray-300">{{ $pct($lr, 0) }} were lost to ad rank</span>: better Quality Score or higher bids. @endif
                                </p>
                            @endif
                        @endif
                    </div>
                    <div>
                        <h4 class="text-sm font-semibold text-white">Budget &amp; bidding</h4>
                        <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-3 text-sm">
                            <div><dt class="kpi-label">Status</dt><dd class="mt-0.5 text-white">{{ $ov['status'] }}</dd></div>
                            <div><dt class="kpi-label">Campaign type</dt><dd class="mt-0.5 text-white">{{ $ov['channel'] }}</dd></div>
                            <div><dt class="kpi-label">Budget</dt><dd class="mt-0.5 text-white">{{ $ov['budget'] !== null ? $money($ov['budget'], 0).' / '.strtolower($ov['budget_period']) : '—' }}</dd></div>
                            <div><dt class="kpi-label">Bid strategy</dt><dd class="mt-0.5 text-white">{{ $ov['bidding'] }}</dd></div>
                            <div><dt class="kpi-label">Target CPA</dt><dd class="mt-0.5 text-white">{{ $money($ov['target_cpa']) }}</dd></div>
                            <div><dt class="kpi-label">Target ROAS</dt><dd class="mt-0.5 text-white">{{ $ov['target_roas'] !== null ? $pct($ov['target_roas'] * 100, 0) : '—' }}</dd></div>
                            <div><dt class="kpi-label">Start</dt><dd class="mt-0.5 text-white">{{ $ov['start'] ?? '—' }}</dd></div>
                            <div><dt class="kpi-label">End</dt><dd class="mt-0.5 text-white">{{ $ov['end'] ?? 'No end date' }}</dd></div>
                        </dl>
                    </div>
                </div>
            @endif

        @elseif($insightsTab === 'search')
            @php $rows = $data['search_terms']['rows'] ?? []; $waste = collect($rows)->filter(fn ($r) => $r['conversions'] == 0 && $r['cost'] > 0); @endphp
            @if(!$rows)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('search_terms') ?? 'No search terms for this campaign in this date range (Search campaigns only).' }}</p></div>
            @else
                @if($waste->count())
                    <p class="mb-3 text-sm text-gray-400"><span class="text-amber-400 font-medium">{{ $waste->count() }} of the top {{ count($rows) }} search terms</span> spent {{ $money($waste->sum('cost')) }} with no conversions. These are candidates for negative keywords.</p>
                @endif
                <div class="overflow-x-auto rounded-xl">
                    <table class="data-table w-full">
                        <thead><tr><th>Search term</th><th>Ad group</th><th>Status</th><th class="text-end">Impr.</th><th class="text-end">Clicks</th><th class="text-end">CTR</th><th class="text-end">Cost</th><th class="text-end">Conv.</th><th class="text-end">Cost / conv.</th></tr></thead>
                        <tbody>
                        @foreach($rows as $r)
                            <tr>
                                <td class="font-medium whitespace-normal min-w-[180px]" dir="auto">{{ $r['term'] }}</td>
                                <td class="text-gray-400">{{ $r['ad_group'] }}</td>
                                <td class="text-gray-400">{{ $r['status'] === 'None' ? '—' : $r['status'] }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['impressions']) }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['clicks']) }}</td>
                                <td class="text-end tabular-nums">{{ $pct($r['ctr'], 2) }}</td>
                                <td class="text-end tabular-nums">{{ $money($r['cost']) }}</td>
                                <td class="text-end tabular-nums {{ $r['conversions'] == 0 && $r['cost'] > 0 ? 'text-amber-400' : '' }}">{{ $n($r['conversions'], 1) }}</td>
                                <td class="text-end tabular-nums">{{ $money($r['cpa']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-gray-500">Top {{ count($rows) }} search terms by cost.</p>
            @endif

        @elseif($insightsTab === 'keywords')
            @php $rows = $data['keywords']['rows'] ?? []; $scored = collect($rows)->filter(fn ($r) => $r['qs']); $avgQs = $scored->sum('impressions') ? $scored->sum(fn ($r) => $r['qs'] * $r['impressions']) / $scored->sum('impressions') : null; @endphp
            @if(!$rows)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('keywords') ?? 'No keywords for this campaign in this date range (Search campaigns only).' }}</p></div>
            @else
                @if($avgQs)
                    <p class="mb-3 text-sm text-gray-400">Impression-weighted Quality Score: <span class="font-semibold {{ $avgQs >= 7 ? 'text-green-400' : ($avgQs >= 4 ? 'text-amber-400' : 'text-red-400') }}">{{ number_format($avgQs, 1) }} / 10</span>. Low scores raise the cost per click and lose ad rank.</p>
                @endif
                <div class="overflow-x-auto rounded-xl">
                    <table class="data-table w-full">
                        <thead><tr><th>Keyword</th><th>Match</th><th class="text-end">QS</th><th>Expected CTR</th><th>Ad relevance</th><th>Landing page</th><th class="text-end">Impr.</th><th class="text-end">Clicks</th><th class="text-end">CTR</th><th class="text-end">Avg. CPC</th><th class="text-end">Conv.</th><th class="text-end">Cost / conv.</th></tr></thead>
                        <tbody>
                        @foreach($rows as $r)
                            @php $qsColor = !$r['qs'] ? 'text-gray-500' : ($r['qs'] >= 7 ? 'text-green-400' : ($r['qs'] >= 4 ? 'text-amber-400' : 'text-red-400')); $q = fn ($v) => $v === 'Below average' ? 'text-red-400' : ($v === 'Above average' ? 'text-green-400' : 'text-gray-400'); @endphp
                            <tr>
                                <td class="font-medium whitespace-normal min-w-[160px]" dir="auto">{{ $r['keyword'] }} @if($r['status'] !== 'Enabled')<span class="text-xs text-gray-500">({{ strtolower($r['status']) }})</span>@endif</td>
                                <td class="text-gray-400">{{ $r['match'] }}</td>
                                <td class="text-end font-semibold tabular-nums {{ $qsColor }}">{{ $r['qs'] ?? '—' }}</td>
                                <td class="{{ $q($r['expected_ctr']) }}">{{ $r['expected_ctr'] }}</td>
                                <td class="{{ $q($r['ad_relevance']) }}">{{ $r['ad_relevance'] }}</td>
                                <td class="{{ $q($r['landing_page']) }}">{{ $r['landing_page'] }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['impressions']) }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['clicks']) }}</td>
                                <td class="text-end tabular-nums">{{ $pct($r['ctr'], 2) }}</td>
                                <td class="text-end tabular-nums">{{ $money($r['cpc']) }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['conversions'], 1) }}</td>
                                <td class="text-end tabular-nums">{{ $money($r['cpa']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

        @elseif($insightsTab === 'ads')
            @php $groups = $data['ad_groups']['rows'] ?? []; $ads = $data['ads']['rows'] ?? []; @endphp
            <h4 class="text-sm font-semibold text-white mb-2">Ad groups</h4>
            @if(!$groups)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('ad_groups') ?? 'No ad groups with activity in this date range.' }}</p></div>
            @else
                <div class="overflow-x-auto rounded-xl">
                    <table class="data-table w-full">
                        <thead><tr><th>Ad group</th><th>Status</th><th class="text-end">Impr.</th><th class="text-end">Clicks</th><th class="text-end">CTR</th><th class="text-end">Cost</th><th class="text-end">Conv.</th><th class="text-end">Conv. rate</th><th class="text-end">Cost / conv.</th></tr></thead>
                        <tbody>
                        @foreach($groups as $r)
                            <tr>
                                <td class="font-medium" dir="auto">{{ $r['name'] }}</td><td class="text-gray-400">{{ $r['status'] }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['impressions']) }}</td><td class="text-end tabular-nums">{{ $n($r['clicks']) }}</td>
                                <td class="text-end tabular-nums">{{ $pct($r['ctr'], 2) }}</td><td class="text-end tabular-nums">{{ $money($r['cost']) }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['conversions'], 1) }}</td><td class="text-end tabular-nums">{{ $pct($r['cvr'], 2) }}</td>
                                <td class="text-end tabular-nums">{{ $money($r['cpa']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <h4 class="text-sm font-semibold text-white mt-6 mb-2">Ads</h4>
            @if(!$ads)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('ads') ?? 'No ads with activity in this date range.' }}</p></div>
            @else
                <div class="overflow-x-auto rounded-xl">
                    <table class="data-table w-full">
                        <thead><tr><th>Ad</th><th>Ad strength</th><th>Status</th><th class="text-end">Impr.</th><th class="text-end">Clicks</th><th class="text-end">CTR</th><th class="text-end">Conv.</th><th class="text-end">Cost / conv.</th></tr></thead>
                        <tbody>
                        @foreach($ads as $r)
                            <tr>
                                <td class="whitespace-normal min-w-[260px]">
                                    <p class="font-medium" dir="auto">{{ $r['headline'] }}</p>
                                    <p class="text-xs text-gray-500">{{ $r['type'] }} · {{ $r['ad_group'] }}@if($r['url']) · <span class="break-all">{{ \Illuminate\Support\Str::limit(preg_replace('/\?.*/', '', $r['url']), 50) }}</span>@endif</p>
                                </td>
                                <td class="{{ in_array($r['strength'], ['Poor', 'Average']) ? 'text-amber-400' : ($r['strength'] === 'Excellent' || $r['strength'] === 'Good' ? 'text-green-400' : 'text-gray-400') }}">{{ $r['strength'] }}</td>
                                <td class="text-gray-400">{{ $r['status'] }}</td>
                                <td class="text-end tabular-nums">{{ $n($r['impressions']) }}</td><td class="text-end tabular-nums">{{ $n($r['clicks']) }}</td>
                                <td class="text-end tabular-nums">{{ $pct($r['ctr'], 2) }}</td><td class="text-end tabular-nums">{{ $n($r['conversions'], 1) }}</td>
                                <td class="text-end tabular-nums">{{ $money($r['cpa']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

        @elseif($insightsTab === 'when_where')
            @php
                $devices = $data['devices']['rows'] ?? []; $days = $data['weekdays']['rows'] ?? []; $hours = collect($data['hours']['rows'] ?? [])->keyBy('hour'); $locs = $data['locations']['rows'] ?? [];
                $maxHour = max(1, $hours->max('clicks') ?? 1); $maxDay = max(1, collect($days)->max('clicks') ?? 1); $devCost = max(0.0001, collect($devices)->sum('cost'));
            @endphp
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div>
                    <h4 class="text-sm font-semibold text-white mb-2">Devices</h4>
                    @if(!$devices)
                        <p class="text-sm text-gray-500">{{ $sectionError('devices') ?? 'No device data.' }}</p>
                    @else
                        <div class="overflow-x-auto rounded-xl">
                            <table class="data-table w-full">
                                <thead><tr><th>Device</th><th class="text-end">Cost share</th><th class="text-end">Clicks</th><th class="text-end">CTR</th><th class="text-end">Conv.</th><th class="text-end">Cost / conv.</th></tr></thead>
                                <tbody>
                                @foreach(collect($devices)->sortByDesc('cost') as $r)
                                    <tr><td class="font-medium">{{ $r['label'] }}</td><td class="text-end tabular-nums">{{ $pct($r['cost'] / $devCost * 100, 0) }}</td><td class="text-end tabular-nums">{{ $n($r['clicks']) }}</td><td class="text-end tabular-nums">{{ $pct($r['ctr'], 2) }}</td><td class="text-end tabular-nums">{{ $n($r['conversions'], 1) }}</td><td class="text-end tabular-nums">{{ $money($r['cpa']) }}</td></tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
                <div>
                    <h4 class="text-sm font-semibold text-white mb-2">Day of week <span class="text-xs font-normal text-gray-500">clicks · conversions</span></h4>
                    @if(!$days)
                        <p class="text-sm text-gray-500">{{ $sectionError('weekdays') ?? 'No day-of-week data.' }}</p>
                    @else
                        <div class="space-y-2">
                            @foreach($days as $r)
                                <div class="grid grid-cols-[90px_1fr_auto] items-center gap-3 text-xs">
                                    <span class="text-gray-400">{{ $r['label'] }}</span>
                                    <div class="h-2 rounded-full bg-white/8 overflow-hidden"><div class="h-2 rounded-full bg-brand-500" style="width: {{ $r['clicks'] / $maxDay * 100 }}%"></div></div>
                                    <span class="text-white tabular-nums">{{ $n($r['clicks']) }} · {{ $n($r['conversions'], 1) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            <h4 class="text-sm font-semibold text-white mt-6 mb-2">Hour of day <span class="text-xs font-normal text-gray-500">darker = more clicks; hover for detail</span></h4>
            @if($hours->isEmpty())
                <p class="text-sm text-gray-500">{{ $sectionError('hours') ?? 'No hourly data.' }}</p>
            @else
                <div class="grid grid-cols-12 sm:grid-cols-24 gap-1" style="grid-template-columns: repeat(24, minmax(0, 1fr));">
                    @for($h = 0; $h < 24; $h++)
                        @php $r = $hours->get($h); $c = $r['clicks'] ?? 0; @endphp
                        <div class="text-center">
                            <div class="h-8 rounded bg-brand-500" style="opacity: {{ $c ? 0.15 + 0.85 * $c / $maxHour : 0.06 }}" title="{{ sprintf('%02d:00', $h) }} · {{ $n($c) }} clicks · {{ $n($r['conversions'] ?? 0, 1) }} conv. · {{ $money($r['cost'] ?? 0) }}"></div>
                            @if($h % 3 === 0)<span class="text-[10px] text-gray-500">{{ $h }}</span>@endif
                        </div>
                    @endfor
                </div>
            @endif
            <h4 class="text-sm font-semibold text-white mt-6 mb-2">Locations</h4>
            @if(!$locs)
                <p class="text-sm text-gray-500">{{ $sectionError('locations') ?? 'No location data.' }}</p>
            @else
                <div class="overflow-x-auto rounded-xl">
                    <table class="data-table w-full">
                        <thead><tr><th>Region</th><th class="text-end">Impr.</th><th class="text-end">Clicks</th><th class="text-end">CTR</th><th class="text-end">Cost</th><th class="text-end">Conv.</th><th class="text-end">Cost / conv.</th></tr></thead>
                        <tbody>
                        @foreach($locs as $r)
                            <tr><td class="font-medium">{{ $r['label'] }}</td><td class="text-end tabular-nums">{{ $n($r['impressions']) }}</td><td class="text-end tabular-nums">{{ $n($r['clicks']) }}</td><td class="text-end tabular-nums">{{ $pct($r['ctr'], 2) }}</td><td class="text-end tabular-nums">{{ $money($r['cost']) }}</td><td class="text-end tabular-nums">{{ $n($r['conversions'], 1) }}</td><td class="text-end tabular-nums">{{ $money($r['cpa']) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

        @elseif($insightsTab === 'conversions')
            @php $rows = $data['conversions']['rows'] ?? []; @endphp
            @if(!$rows)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('conversions') ?? 'No conversions were recorded for this campaign in this date range. Check that conversion tracking is set up for this account.' }}</p></div>
            @else
                <p class="mb-3 text-sm text-gray-400">Which conversion actions this campaign drove. "Conversions" counts only actions used for bidding; "All conversions" includes secondary actions.</p>
                <div class="overflow-x-auto rounded-xl">
                    <table class="data-table w-full">
                        <thead><tr><th>Conversion action</th><th>Category</th><th class="text-end">Conversions</th><th class="text-end">All conversions</th><th class="text-end">Value</th></tr></thead>
                        <tbody>
                        @foreach($rows as $r)
                            <tr><td class="font-medium" dir="auto">{{ $r['action'] }}</td><td class="text-gray-400">{{ $r['category'] }}</td><td class="text-end tabular-nums">{{ $n($r['conversions'], 1) }}</td><td class="text-end tabular-nums">{{ $n($r['all_conversions'], 1) }}</td><td class="text-end tabular-nums">{{ $money($r['value']) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

        @elseif($insightsTab === 'video')
            @php $v = $data['video']['rows'][0] ?? null; @endphp
            @if(!$v)
                <div class="empty-state"><p class="empty-message">{{ $sectionError('video') ?? 'No video data.' }}</p></div>
            @else
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    @foreach([['Views', $n($v['views'])], ['View rate', $pct($v['view_rate'])], ['Avg. CPV', $money($v['cpv'], 4)], ['Cost', $money($v['cost'])]] as [$label, $value])
                        <div class="rounded-lg border border-white/8 bg-white/[0.02] px-3 py-2.5"><p class="kpi-label">{{ $label }}</p><p class="mt-1 text-lg font-semibold text-white tabular-nums">{{ $value }}</p></div>
                    @endforeach
                </div>
                <h4 class="text-sm font-semibold text-white mt-6 mb-2">How much of the video people watched</h4>
                <div class="space-y-2 max-w-xl">
                    @foreach(['25%' => $v['p25'], '50%' => $v['p50'], '75%' => $v['p75'], '100%' => $v['p100']] as $label => $rate)
                        <div class="grid grid-cols-[60px_1fr_60px] items-center gap-3 text-xs">
                            <span class="text-gray-400">{{ $label }}</span>
                            <div class="h-2 rounded-full bg-white/8 overflow-hidden"><div class="h-2 rounded-full bg-brand-500" style="width: {{ min(100, $rate) }}%"></div></div>
                            <span class="text-white tabular-nums text-end">{{ $pct($rate) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        @endif
        </div>
    @endif
</div>
