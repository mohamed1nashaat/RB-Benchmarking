{{-- Social tab: organic social numbers from Sprout Social (App\Services\SproutSocial\SocialReport). --}}
@if($activeTabIndex === 4)
@php
    $S = $social;
    $n = fn ($v) => $v === null ? '—' : ($v >= 1000000 ? number_format($v / 1000000, 1).'M' : ($v >= 10000 ? number_format($v / 1000, 1).'K' : number_format($v)));
    $pc = fn ($v, $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $chg = function ($k, $invert = false) use ($S) {
        $v = $S['change'][$k] ?? null;
        if ($v === null) {
            return '';
        }
        $cls = abs($v) < 0.005 ? '' : (($v > 0) !== $invert ? 'positive' : 'negative');

        return '<span class="kpi-change '.$cls.'" title="vs '.e($S['prevLabel']).'">'.($v > 0 ? '+' : '').number_format($v * 100, 1).'%</span>';
    };
    $series = [
        'impressions' => ['Impressions', $S['daily'] ?? []],
        'engagements' => ['Engagements', $S['daily'] ?? []],
        'net_follower_growth' => ['Net new followers', $S['daily'] ?? []],
        'video_views' => ['Video views', $S['daily'] ?? []],
    ];
    // Server-rendered bar chart per metric; Alpine switches between them.
    $chart = function (string $key) use ($S, $n) {
        $rows = $S['daily'] ?? [];
        $vals = array_map(fn ($r) => $r[$key], $rows);
        $max = max(1, ...array_map(fn ($v) => abs((int) $v), $vals ?: [0]));
        $w = 760; $h = 180; $pad = 46; $cnt = max(1, count($rows));
        $bw = ($w - $pad) / $cnt;
        $out = '<svg viewBox="0 0 '.$w.' '.($h + 22).'" class="w-full h-auto" role="img" aria-label="'.e($key).' per day">';
        foreach ([0, 0.5, 1] as $g) {
            $y = $h - $g * ($h - 8);
            $out .= '<line x1="'.$pad.'" x2="'.$w.'" y1="'.$y.'" y2="'.$y.'" stroke="currentColor" stroke-opacity=".08"/>';
            $out .= '<text x="'.($pad - 4).'" y="'.($y + 3).'" text-anchor="end" font-size="9" fill="currentColor" fill-opacity=".45">'.e($n((int) round($max * $g))).'</text>';
        }
        foreach ($rows as $i => $r) {
            $v = $r[$key];
            if ($v === null) {
                continue;
            }
            $bh = max(1, abs($v) / $max * ($h - 8));
            $x = $pad + $i * $bw + $bw * 0.15;
            $out .= '<rect x="'.round($x, 1).'" y="'.round($h - $bh, 1).'" width="'.round(max(1, $bw * 0.7), 1).'" height="'.round($bh, 1).'" rx="1.5" fill="'.($v < 0 ? '#f97316' : '#EF4444').'" fill-opacity=".85"><title>'.e(\Carbon\Carbon::parse($r['date'])->format('D j M').': '.number_format($v)).'</title></rect>';
        }
        $step = max(1, (int) ceil($cnt / 8));
        foreach ($rows as $i => $r) {
            if ($i % $step === 0) {
                $out .= '<text x="'.round($pad + $i * $bw + $bw / 2, 1).'" y="'.($h + 15).'" text-anchor="middle" font-size="9" fill="currentColor" fill-opacity=".45">'.e(\Carbon\Carbon::parse($r['date'])->format('j M')).'</text>';
            }
        }

        return $out.'</svg>';
    };
@endphp
<div class="space-y-6" data-testid="social-tab">
    {{-- Period and profiles --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            @foreach(\App\Livewire\Pages\ClientDashboard::AI_PRESETS as $key => $label)
                <button type="button" wire:click="setSocialPeriod('{{ $key }}')" class="btn-secondary text-xs {{ $socialPreset === $key ? '!border-brand-500 !text-brand-400' : '' }}" style="padding:5px 10px">{{ $label }}</button>
            @endforeach
            <input type="date" wire:model.live="socialFrom" class="input-field text-xs" style="width:auto;padding:5px 8px" aria-label="From">
            <span class="text-gray-500 text-xs">to</span>
            <input type="date" wire:model.live="socialTo" class="input-field text-xs" style="width:auto;padding:5px 8px" aria-label="To">
        </div>
        <button type="button" wire:click="$toggle('socialLinkOpen')" class="btn-secondary" data-testid="social-profiles">{{ $socialLinkOpen ? 'Done' : 'Sprout profiles' }} ({{ $S['profiles'] }})</button>
    </div>

    @if($socialLinkOpen)
        <div class="card p-5" data-testid="social-link-panel">
            <h3 class="text-sm font-semibold text-gray-100">Sprout Social profiles for {{ $dashboardData['client']['name'] }}</h3>
            <p class="text-xs text-gray-500 mt-1 mb-4">Tick the profiles that belong to this client. A profile linked to another client shows its name; unlink it there first. A newly linked profile brings in its last 12 months straight away, then syncs every morning.</p>
            @if(! $sproutReady)
                <p class="text-sm text-amber-400">Sprout Social is not connected: SPROUT_SOCIAL_API_TOKEN is missing from the server settings.</p>
            @elseif(! $sproutProfiles)
                <p class="text-sm text-gray-400">No profiles stored yet. They appear after the first sync (<code>php artisan sprout:sync</code>).</p>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2">
                    @foreach($sproutProfiles as $p)
                        @php $mine = $p['tenantId'] === $clientId; $other = $p['tenantId'] && ! $mine; @endphp
                        <label wire:key="sp-{{ $p['id'] }}" class="flex items-start gap-2 p-2 rounded-lg border {{ $mine ? 'border-brand-500/40 bg-brand-500/5' : 'border-white/8' }} {{ $other ? 'opacity-50' : 'cursor-pointer' }}">
                            <input type="checkbox" class="mt-1" @checked($mine) @disabled($other) wire:click="toggleSproutProfile({{ $p['id'] }})">
                            <span class="text-sm leading-tight"><span class="text-gray-100" dir="auto">{{ $p['name'] ?: $p['handle'] ?: 'Unnamed profile' }}</span><br><span class="text-xs text-gray-500">{{ $p['network'] }}{{ $p['handle'] && $p['handle'] !== $p['name'] ? ' · '.$p['handle'] : '' }}{{ $other ? ' · linked to '.$p['tenant'] : '' }}</span></span>
                        </label>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if(! $S['profiles'])
        <div class="card p-8 text-center">
            <h3 class="text-base font-semibold text-gray-100">No social profiles linked</h3>
            <p class="text-sm text-gray-400 mt-2">Open <b>Sprout profiles</b> and tick this client's Facebook, Instagram, X, LinkedIn, TikTok or YouTube accounts from Sprout Social.</p>
        </div>
    @elseif(! $S['hasData'])
        <div class="card p-8 text-center">
            <h3 class="text-base font-semibold text-gray-100">No numbers for {{ $S['label'] }}</h3>
            <p class="text-sm text-gray-400 mt-2">Sprout Social has no daily numbers for the linked profiles in this period yet{{ $S['syncedAt'] ? ' (last sync '.\Carbon\Carbon::parse($S['syncedAt'])->diffForHumans().')' : '' }}. Pick another period or wait for the morning sync.</p>
        </div>
    @else
        <p class="text-xs text-gray-500 -mt-2">{{ $S['label'] }} · {{ $S['profiles'] }} {{ \Illuminate\Support\Str::plural('profile', $S['profiles']) }} from Sprout Social · changes compare with {{ $S['prevLabel'] }}{{ $S['syncedAt'] ? ' · synced '.\Carbon\Carbon::parse($S['syncedAt'])->diffForHumans() : '' }}</p>

        {{-- Headline numbers --}}
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            @foreach([
                ['Followers', $n($S['kpis']['followers']), 'followers', 'Audience at the end of the period, all linked profiles'],
                ['Net new followers', $n($S['kpis']['net_follower_growth']), 'net_follower_growth', 'Followers gained minus lost'],
                ['Impressions', $n($S['kpis']['impressions']), 'impressions', 'Times content was shown, boosts and ads included where the network counts them'.($S['noImpressions'] ? ' ('.implode(', ', $S['noImpressions']).' not included: no impressions from the network)' : '')],
                ['Engagements', $n($S['kpis']['engagements']), 'engagements', 'Reactions, comments, shares, clicks and saves'],
                ['Engagement rate', $pc($S['kpis']['rate'], 2), 'rate', 'Engagements per impression, on profiles that report impressions'],
                ['Video views', $n($S['kpis']['video_views']), 'video_views', 'Video and reel views'],
                ['Link clicks', $n($S['kpis']['link_clicks']), 'link_clicks', 'Clicks on links in posts (networks that report them)'],
                ['Posts published', $n($S['kpis']['posts_sent']), 'posts_sent', 'Posts sent from the linked profiles'],
            ] as [$label, $value, $key, $help])
                <div class="kpi-card" title="{{ $help }}">
                    <p class="kpi-label">{{ $label }}</p>
                    <p class="kpi-value mt-1">{{ $value }}</p>
                    <p class="mt-1 text-xs text-gray-500">{!! $chg($key) !!}@if($key === 'impressions' && ($S['kpis']['paidShare'] ?? null) !== null)<span class="ms-1">· {{ $pc($S['kpis']['paidShare'], 0) }} paid</span>@endif</p>
                </div>
            @endforeach
        </div>

        {{-- Daily chart --}}
        <div class="card p-5" x-data="{ m: 'impressions' }">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <h3 class="text-sm font-semibold text-gray-100">Per day</h3>
                <div class="flex flex-wrap gap-1">
                    @foreach($series as $key => [$label])
                        <button type="button" @click="m = '{{ $key }}'" :class="m === '{{ $key }}' ? '!border-brand-500 !text-brand-400' : ''" class="btn-secondary text-xs" style="padding:4px 9px">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            <div class="text-gray-300">
                @foreach($series as $key => $_)
                    <div x-show="m === '{{ $key }}'" @if($key !== 'impressions') style="display:none" @endif>{!! $chart($key) !!}</div>
                @endforeach
            </div>
        </div>

        {{-- By network --}}
        <div class="card p-5 overflow-x-auto">
            <h3 class="text-sm font-semibold text-gray-100 mb-3">By network</h3>
            <table class="w-full text-sm min-w-[720px]">
                <thead><tr class="text-xs text-gray-500 text-left">
                    <th class="py-2 pe-3 font-medium">Profile</th><th class="py-2 px-3 font-medium text-right">Followers</th><th class="py-2 px-3 font-medium text-right">Net new</th><th class="py-2 px-3 font-medium text-right">Impressions</th><th class="py-2 px-3 font-medium text-right" title="Share of impressions from boosts and ads (Facebook and Instagram report it)">Paid</th><th class="py-2 px-3 font-medium text-right">Engagements</th><th class="py-2 px-3 font-medium text-right">Eng. rate</th><th class="py-2 px-3 font-medium text-right">Video views</th><th class="py-2 ps-3 font-medium text-right">Posts</th>
                </tr></thead>
                <tbody>
                @foreach($S['byProfile'] as $p)
                    <tr class="border-t border-white/5">
                        <td class="py-2 pe-3"><span class="text-gray-100">{{ $p['label'] }}</span> <span class="text-xs text-gray-500" dir="auto">{{ $p['handle'] ?: $p['name'] }}</span></td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $n($p['followers']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $p['net_follower_growth'] === null ? '—' : ($p['net_follower_growth'] > 0 ? '+' : '').number_format($p['net_follower_growth']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $n($p['impressions']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums text-gray-400">{{ $p['paidShare'] === null ? '—' : $pc($p['paidShare'], 0) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $n($p['engagements']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $pc($p['rate'], 2) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $n($p['video_views']) }}</td>
                        <td class="py-2 ps-3 text-right tabular-nums">{{ $n($p['posts_sent']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="text-xs text-gray-500 mt-3">Impressions include boosted posts and ads where the network counts them on the page; Paid shows that share for Facebook and Instagram. TikTok counts promoted views in its totals without a split.</p>
            @if($S['noImpressions'])<p class="text-xs text-gray-500 mt-1">{{ implode(', ', $S['noImpressions']) }}: the network does not give impressions to Sprout Social, so it is left out of impressions and engagement rate.</p>@endif
        </div>

        {{-- Top posts --}}
        <div class="card p-5">
            <h3 class="text-sm font-semibold text-gray-100">Top posts by engagements</h3>
            <p class="text-xs text-gray-500 mb-3">{{ number_format($S['postCount']) }} {{ \Illuminate\Support\Str::plural('post', $S['postCount']) }} published in the period; lifetime numbers as of the last sync.</p>
            @forelse($S['topPosts'] as $i => $p)
                <div class="flex items-start gap-3 py-3 border-t border-white/5">
                    <span class="text-xs text-gray-500 tabular-nums w-5 pt-0.5">{{ $i + 1 }}</span>
                    <div class="flex-1 min-w-0">
                        <p class="text-xs text-gray-500">{{ $p['label'] }} · {{ \Carbon\Carbon::parse($p['created'])->format('j M Y') }}{{ $p['type'] ? ' · '.ucwords(strtolower(str_replace('_', ' ', $p['type']))) : '' }}</p>
                        <p class="text-sm text-gray-200 mt-0.5 line-clamp-2" dir="auto">{{ \Illuminate\Support\Str::limit(trim((string) $p['text']) ?: '(no text)', 220) }}</p>
                        <p class="text-xs text-gray-400 mt-1">{{ $n($p['impressions']) }} impressions · {{ $n($p['engagements']) }} engagements{{ $p['rate'] !== null ? ' ('.$pc($p['rate'], 1).')' : '' }}{{ $p['video_views'] ? ' · '.$n($p['video_views']).' views' : '' }}</p>
                    </div>
                    @if($p['link'])<a href="{{ $p['link'] }}" target="_blank" rel="noopener" class="btn-secondary text-xs shrink-0" style="padding:4px 9px">Open</a>@endif
                </div>
            @empty
                <p class="text-sm text-gray-400">No posts published by the linked profiles in this period.</p>
            @endforelse
        </div>
    @endif
</div>
@endif
