{{-- Forecast per platform: each platform's own cost per result, and how the budget splits. --}}
@if(!empty($result['platform_breakdown']))
    @php
        $pb = $result['platform_breakdown'];
        $isTarget = ($result['input']['mode'] ?? '') === 'target_to_budget';
        $resLabel = $result['predictions']['average']['primary_result']['label'] ?? 'Results';
        $awareness = in_array($result['input']['objective'] ?? '', ['awareness', 'reach', 'impressions'], true);
        $cpr = fn ($v) => $v === null ? '—' : ($awareness ? 'SAR '.number_format($v * 1000, 2).' CPM' : 'SAR '.number_format($v, 2));
        $pnames = ['facebook' => 'Meta', 'google' => 'Google', 'tiktok' => 'TikTok', 'snapchat' => 'Snapchat', 'linkedin' => 'LinkedIn'];
        $split = collect($pb)->map(fn ($p) => ($pnames[$p['platform']] ?? ucfirst($p['platform'])).' '.round($p['share'] * 100).'%')->implode(', ');
    @endphp
    <div class="card overflow-hidden min-w-0">
        <div class="px-5 pt-5 pb-3">
            <h3 class="text-base font-semibold tracking-tight text-white flex items-center gap-2">
                <x-heroicon-o-squares-2x2 class="h-5 w-5 text-gray-400" /> By platform
            </h3>
            <p class="mt-1 text-sm text-gray-500">
                Platforms differ a lot in cost per {{ strtolower(rtrim($resLabel, 's')) }}, so each one is forecast on its own.
                @if(count($pb) > 1) The total above follows how you have actually split spend: {{ $split }}. Pick platforms in the filters to plan a different mix. @endif
            </p>
        </div>
        <div class="overflow-x-auto">
            <table class="data-table w-full">
                <thead>
                    <tr>
                        <th>Platform</th>
                        @if(count($pb) > 1)<th class="text-end">Share</th><th class="text-end">Budget</th><th class="text-end">{{ $resLabel }}</th>@endif
                        <th class="text-end">Cost per {{ $awareness ? '1,000' : 'result' }}</th>
                        <th class="text-end" title="{{ $isTarget ? 'Budget needed if you ran everything on this one platform' : $resLabel.' you would get if you ran everything on this one platform' }}">{{ count($pb) > 1 ? 'This platform only' : ($isTarget ? 'Budget' : $resLabel) }}</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($pb as $p)
                    <tr>
                        <td class="!whitespace-normal">
                            <span class="inline-flex items-center gap-2 font-medium whitespace-nowrap"><x-platform-icon :platform="$p['platform']" size="h-4 w-4" /> {{ $pnames[$p['platform']] ?? ucfirst($p['platform']) }}</span>
                            <span class="mt-0.5 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-gray-500">
                                {{ $p['campaigns'] }} {{ $p['campaigns'] === 1 ? 'campaign' : 'campaigns' }} · {{ $p['clients'] }} {{ $p['clients'] === 1 ? 'client' : 'clients' }}
                                <span class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold uppercase {{ $p['confidence'] === 'high' ? 'bg-green-500/15 text-green-400' : ($p['confidence'] === 'medium' ? 'bg-amber-500/15 text-amber-400' : 'bg-red-500/15 text-red-400') }}">{{ $p['confidence'] }}</span>
                            </span>
                        </td>
                        @if(count($pb) > 1)
                            <td class="text-end tabular-nums">{{ round($p['share'] * 100) }}%</td>
                            <td class="text-end tabular-nums">{{ $this->formatCurrency($p['budget']) }}</td>
                            <td class="text-end tabular-nums">{{ $this->formatNumber(round($p['results'])) }}</td>
                        @endif
                        <td class="text-end tabular-nums">
                            <span class="font-semibold">{{ $cpr($p['cpr']['average']) }}</span>
                            @if(abs($p['cpr']['poor'] - $p['cpr']['excellent']) > 0.005)<span class="block text-xs text-gray-500">{{ $cpr($p['cpr']['excellent']) }} – {{ $cpr($p['cpr']['poor']) }}</span>@endif
                        </td>
                        <td class="text-end tabular-nums">{{ $isTarget ? $this->formatCurrency($p['alone_budget']) : $this->formatNumber(round($p['alone_results'])) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
