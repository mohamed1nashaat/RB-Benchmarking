{{-- AI Visibility Report, Part 1. Structure follows the agreed alshifa-ai-visibility-report.html; data from App\Services\AiVisibilityPartOne. --}}
@php
    $V = $av['visibility'];
    $T = $av['traffic'];
    $TR = $av['tracker'];
    $B = collect($av['brands'])->keyBy('key');
    // The client, or one of its own brands when it has several: drawn in red and bold.
    $isMine = fn ($k) => $B[$k]['mine'] ?? ($B[$k]['client'] ?? false);
    $client = $av['client'];
    $int = fn ($v) => $v === null ? '—' : number_format(round($v));
    $pct = fn ($v, $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    // Country flags are images (flag-icons, public/flags): Windows does not draw flag emoji.
    $flag = fn (string $cc) => preg_match('/^[a-z]{2}$/', $cc = strtolower($cc)) && is_file(public_path('flags/4x3/'.$cc.'.svg'))
        ? '<img class="av-flag" src="'.asset('flags/4x3/'.$cc.'.svg').'" alt="" width="18" height="14">' : '';
    $nb = fn ($v) => $v === null ? '—' : $v;
    $isTrk = ($V['source'] ?? null) === 'tracker';
    $noSem = 'No AI answers for '.$av['monthLabel'].': the monthly tracker did not run that month and no Semrush capture covers it.';
    $G = $V['volume']['gsc'] ?? null;
    $gscSpan = $G && $G['partial'] && $G['to'] ? $G['from'].' to '.$G['to'] : null;

    // Bars: rows [[label, value, ?key]], value scaled to the largest unless $abs.
    $bars = function (array $rows, callable $fmt, array $o = []) {
        $max = max(array_map(fn ($r) => $r[1], $rows) ?: [0]) ?: 1;
        $h = '';
        foreach ($rows as $r) {
            $w = max(1, min(100, ! empty($o['abs']) ? $r[1] * 100 : $r[1] / $max * 100));
            $me = isset($o['me']) && ($o['me'])($r);
            $h .= '<div class="av-br'.($me ? ' me' : '').(! empty($o['cls']) ? ' '.$o['cls'] : '').'"><span class="lb">'.e($r[0]).'</span><span class="vl">'.e($fmt($r[1])).'</span>'
                .'<div class="tk"><div class="fl'.(! empty($o['fill']) ? ' '.$o['fill'] : '').'" style="width:'.round($w, 2).'%"></div></div></div>';
        }

        return $h;
    };

    // Donut / pie, 130px, slices [label, value, colour, tip].
    $donut = function (array $items, bool $inner, ?string $center = null) {
        $S = 130; $R = $S / 2; $ri = $inner ? $R - 18 : 0;
        $total = array_sum(array_column($items, 1));
        $svg = '<svg width="'.$S.'" height="'.$S.'" viewBox="0 0 '.$S.' '.$S.'" role="img">';
        $items = array_values(array_filter($items, fn ($d) => $d[1] > 0));
        if ($total > 0 && count($items) === 1) {
            $d = $items[0];
            $svg .= $inner
                ? '<path data-tip="'.e($d[3]).'" fill="'.$d[2].'" fill-rule="evenodd" d="M'.$R.',0A'.$R.','.$R.' 0 1 1 '.$R.','.$S.'A'.$R.','.$R.' 0 1 1 '.$R.',0ZM'.$R.','.($R - $ri).'A'.$ri.','.$ri.' 0 1 0 '.$R.','.($R + $ri).'A'.$ri.','.$ri.' 0 1 0 '.$R.','.($R - $ri).'Z"/>'
                : '<circle data-tip="'.e($d[3]).'" cx="'.$R.'" cy="'.$R.'" r="'.$R.'" fill="'.$d[2].'"/>';
        } elseif ($total > 0) {
            $a0 = -M_PI / 2;
            $p = fn ($r, $a) => round($R + $r * cos($a), 3).','.round($R + $r * sin($a), 3);
            foreach ($items as $d) {
                $a1 = $a0 + $d[1] / $total * M_PI * 2; $pad = 0.012;
                $s = $a0 + $pad; $e = $a1 - $pad; $large = ($e - $s) > M_PI ? 1 : 0;
                $path = $inner
                    ? 'M'.$p($R, $s).'A'.$R.','.$R.' 0 '.$large.' 1 '.$p($R, $e).'L'.$p($ri, $e).'A'.$ri.','.$ri.' 0 '.$large.' 0 '.$p($ri, $s).'Z'
                    : 'M'.$R.','.$R.'L'.$p($R, $s).'A'.$R.','.$R.' 0 '.$large.' 1 '.$p($R, $e).'Z';
                $svg .= '<path data-tip="'.e($d[3]).'" d="'.$path.'" fill="'.$d[2].'"/>';
                $a0 = $a1;
            }
        }
        if ($center !== null) {
            $svg .= '<text x="'.$R.'" y="'.$R.'" text-anchor="middle" dominant-baseline="central" style="font-size:17px;fill:var(--fg)">'.e($center).'</text>';
        }

        return $svg.'</svg>';
    };
    $legend = fn (array $items) => implode('', array_map(fn ($d) => '<div><i style="background:'.$d[2].'"></i><span'.(! empty($d[3]) ? ' class="me"' : '').'>'.e($d[0]).'</span><span class="v">'.e($d[1]).'</span></div>', $items));
    $keys = fn (array $labels, array $before = []) => implode('', array_map(fn ($t, $i) => '<span><i style="background:'.\App\Services\AiVisibilityPartOne::SERIES[$i % 6].'"></i>'.($before[$i] ?? '').e($t).'</span>', $labels, array_keys($labels)));

    $niceMax = function ($v) {
        if ($v <= 0) return 1;
        $p = pow(10, floor(log10($v)));
        foreach ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $m) if ($m * $p >= $v) return $m * $p;
        return 10 * $p;
    };
    // Grouped bars: groups = brands, bars = series. $values[brandKey][seriesIndex].
    $grouped = function (array $groupKeys, array $series, array $values, bool $isPct) use ($B, $isMine, $niceMax, $int, $pct) {
        $W = 1100; $H = 240; $m = ['t' => 12, 'r' => 8, 'b' => 30, 'l' => 44];
        // Many brands: names that do not fit under their bars are cut to 24 characters and slanted, and the chart grows to fit them.
        $label = fn ($k) => \Illuminate\Support\Str::limit($B[$k]['name'], 24, '…');
        $slant = count($groupKeys) && collect($groupKeys)->contains(fn ($k) => mb_strlen($label($k)) * 6.6 > ($W - 52) / count($groupKeys) * 0.95);
        if ($slant) {
            $grow = (int) ceil(collect($groupKeys)->max(fn ($k) => mb_strlen($label($k))) * 6.6 * 0.42);
            $m['b'] += $grow; $H += $grow;
        }
        $all = []; foreach ($groupKeys as $k) foreach ($values[$k] ?? [] as $v) $all[] = $v;
        $max = $niceMax(max($all ?: [0]));
        $y = fn ($v) => $H - $m['b'] - $v / $max * ($H - $m['b'] - $m['t']);
        $svg = '<svg width="100%" viewBox="0 0 '.$W.' '.$H.'" role="img">';
        for ($i = 0; $i <= 4; $i++) {
            $v = $max * $i / 4; $yy = round($y($v), 2);
            $svg .= '<line x1="'.$m['l'].'" x2="'.($W - $m['r']).'" y1="'.$yy.'" y2="'.$yy.'" stroke="var(--grid)"'.($i ? ' stroke-dasharray="3 3"' : '').'/>';
            $svg .= '<text x="'.($m['l'] - 6).'" y="'.$yy.'" text-anchor="end" dominant-baseline="central">'.($isPct ? round($v * 100).'%' : $int($v)).'</text>';
        }
        $n = max(1, count($groupKeys));
        $gw = ($W - $m['l'] - $m['r']) / $n; $inner = $gw * 0.78; $bw = $inner / max(1, count($series));
        foreach (array_values($groupKeys) as $gi => $k) {
            $gx = $m['l'] + $gi * $gw + ($gw - $inner) / 2;
            $isMe = $isMine($k);
            $lx = round($m['l'] + $gi * $gw + $gw / 2, 2); $ly = $H - $m['b'] + ($slant ? 12 : 18);
            $svg .= '<text x="'.$lx.'" y="'.$ly.'" text-anchor="'.($slant ? 'end' : 'middle').'"'.($slant ? ' transform="rotate(-35 '.$lx.' '.$ly.')"' : '').($isMe ? ' style="fill:var(--fg);font-weight:600"' : '').'>'.e($label($k)).'<title>'.e($B[$k]['name']).'</title></text>';
            foreach ($values[$k] ?? [] as $si => $v) {
                $svg .= '<rect data-tip="'.e($B[$k]['name'].' · '.$series[$si].': '.($isPct ? $pct($v) : $int($v))).'" x="'.round($gx + $si * $bw + $bw * 0.06, 2).'" width="'.round($bw * 0.88, 2).'" y="'.round($y($v), 2).'" height="'.round(max(0, $y(0) - $y($v)), 2).'" rx="2" fill="'.\App\Services\AiVisibilityPartOne::SERIES[$si % 6].'"/>';
            }
        }

        return $svg.'</svg>';
    };
    $heat = function (array $rows) use ($pct) {
        $h = '';
        foreach ($rows as [$topic, $vals]) {
            $lead = max(array_map(fn ($v) => $v ?? -1, $vals));
            $h .= '<tr><td>'.e($topic).'</td>';
            foreach ($vals as $v) {
                $h .= $v === null
                    ? '<td>—</td>'
                    : '<td class="'.($v === $lead ? 'top' : '').'" style="background:rgba(var(--heat),'.number_format(0.08 + 0.8 * min(1, $v / 0.5), 2).')">'.$pct($v, 0).'</td>';
            }
            $h .= '</tr>';
        }

        return $h;
    };
    $tip = 'x-data="{t:\'\',x:0,y:0,s:false,mv(ev){const e=ev.target.closest(\'[data-tip]\');if(!e){this.s=false;return;}const r=this.$root.getBoundingClientRect();this.t=e.dataset.tip;this.s=true;this.$nextTick(()=>{this.x=Math.max(0,Math.min(ev.clientX-r.left+12,this.$root.clientWidth-this.$refs.tip.offsetWidth-4));this.y=Math.max(0,ev.clientY-r.top-34);});}}" @pointermove="mv($event)" @pointerleave="s=false"';
    $tipBox = '<div class="av-tip" x-ref="tip" :style="`display:${s?\'block\':\'none\'};left:${x}px;top:${y}px`" x-text="t"></div>';
    $mk = $V['available'] ? $V['market'] : null;
    $marketNote = $mk && $mk['missing'] ? '<p class="av-note">No prompt export yet for '.e(implode(', ', $mk['missing'])).', so '.(count($mk['missing']) > 1 ? 'they are' : 'it is').' not in this chart.</p>' : '';
    $heatHead = '<tr><th>Topic</th>'.collect($V['heatKeys'] ?? collect($av['brands'])->pluck('key'))->map(fn ($k) => '<th'.($isMine($k) ? ' class="me"' : '').'>'.e($B[$k]['name']).'</th>')->implode('').'</tr>';

    // Eye icon on every box: how the number is worked out, where it comes from, what it is for.
    $vol = $V['volume'] ?? [];
    $semSrc = ! $V['available']
        ? 'No tracker answers and no Semrush capture for '.$av['monthLabel'].'.'
        : ($isTrk
            ? 'Monthly AI question tracker: '.number_format($V['answers']).' answers to '.number_format($V['prompts']).' tracked questions in '.$av['monthLabel'].' (runs on '.implode(', ', $V['runDates']).'), from '.implode(', ', array_column($V['llm'], 0)).'. The simulated open model is left out.'
            : 'Semrush AI Visibility exports (being replaced; the tracker has no answers for this month), captured '.$V['captured'].'. For '.$client.': '.number_format($V['answers']).' answers to '.number_format($V['prompts']).' prompts on '.implode(', ', array_column($V['llm'], 0)).'.');
    $ownN = collect($mk['brands'] ?? [])->filter(fn ($k) => $isMine($k) && ! $B[$k]['client'])->count();
    $peerN = collect($mk['brands'] ?? [])->filter(fn ($k) => ($B[$k]['group'] ?? null) === 'peer')->count();
    $mkSrc = ! $mk ? '' : ($isTrk ? ($ownN
            ? ' Each of '.$client.'\'s '.$ownN.' brands is counted on its own, next to its '.(count($mk['brands']) - $ownN - $peerN).' main competitors (the first in the Competitors tab order)'.($peerN ? ' and its '.$peerN.' global peers' : '').'.'
            : ' '.$client.' and its '.(count($mk['brands']) - 1).' main competitors are counted (the first in the Competitors tab order).')
        : ' Brands with a prompt export: '.collect($mk['brands'])->map(fn ($k) => $B[$k]['name'])->implode(', ').'.'.($mk['missing'] ? ' Not included yet: '.implode(', ', $mk['missing']).'.' : ''));
    $menHow = $isTrk
        ? 'Mentions: tracker answers that name '.$client.'. Citations: answers that link to one of '.$client.'\'s pages. The questions are asked once a month, so each month adds one run; a longer period counts every run in it.'
        : 'Mentions: answers in the Semrush prompts export that name '.$client.'. Citations: answers that link to one of '.$client.'\'s pages.';
    $impHow = ($vol['impSource'] ?? null) === 'gsc'
        ? 'Impressions: how often Google showed '.$client.'\'s site inside AI Overviews and AI Mode, counted by Search Console. Observed, not estimated'.($gscSpan ? '; this month\'s export covers '.$gscSpan.' only' : '').'.'
        : (($vol['impSource'] ?? null) === 'semrush'
            ? 'Impressions: no Search Console numbers for this month, so this is Semrush\'s estimate: each topic\'s monthly searches ('.number_format($vol['demand'] ?? 0).' across '.number_format($vol['topics'] ?? 0).' topics) times the share of AI answers naming '.$client.', added up.'
            : (($vol['impSource'] ?? null) === 'estimate'
                ? 'Impressions: no Search Console numbers for this period, so this is an estimate: each tracked question\'s monthly Google searches in the country it is asked from ('.number_format($vol['est']['searches']).' searches across '.number_format($vol['est']['questions']).' questions that have any), times the share of AI answers to it that name '.$client.', added up.'
                : 'Impressions: no Search Console numbers for this period, and the tracked questions have no Google search volumes yet.'));
    $trSrc = 'Monthly prompt tracker: the tracked questions are asked on the 1st of every month on each AI source and the full answers are stored. '.number_format($TR['answers']).' answers in '.$av['monthLabel'].'.';
    $nbHow = 'Only questions that name no tracked brand count, so brand searches do not inflate anyone\'s share.';
    $why = [
        'vol' => [
            $impHow.' '.$menHow,
            (($vol['impSource'] ?? null) === 'gsc' ? 'Impressions: Google Search Console (AI Overviews and AI Mode), from the workbook in Data & settings. '
                : (($vol['impSource'] ?? null) === 'estimate' ? 'Impressions: Google Ads monthly search volumes from DataForSEO, refreshed on the 3rd of each month. ' : '')).$semSrc,
            'The size of '.$client.'\'s presence in AI answers. Compare it month to month.',
        ],
        'sov' => [
            $isTrk ? 'Each brand\'s mentions plus citations across every tracker answer this month, divided by the total for '.$client.' and its main competitors. Brands no AI named are left out of the chart.' : 'Each brand\'s mentions plus citations, divided by the total for every tracked brand that has a Semrush summary.',
            $isTrk ? $semSrc : 'Semrush brand summaries, one per brand (being replaced).'.($V['available'] && $V['sovMissing'] ? ' No summary yet for '.implode(', ', $V['sovMissing']).'.' : ''),
            'How much of the AI conversation '.$client.' owns against competitors.',
        ],
        'sent' => [
            'A language model reads every tracker answer that names '.$client.' and rates the tone positive, neutral or negative. Each bar is that tone\'s answers divided by all rated answers; the big number is the positive share.',
            $trSrc,
            'Whether AIs recommend '.$client.' or only list it. A low positive share points to reviews or claims worth fixing.',
        ],
        'top5' => [
            $client.'\'s answers grouped by '.($isTrk ? 'the tracked question\'s topic label (most topics hold one question until the new question list groups them)' : 'Semrush topic').'. Each bar is mentions plus citations in that topic, branded questions included.',
            $semSrc,
            'The subjects '.$client.' is already known for in AI answers.',
        ],
        'cmen' => [
            'Answers naming '.$client.', grouped by the country the question was asked from. The share is out of all '.$int($vol['men'] ?? null).' mentions.',
            $semSrc,
            'Where '.$client.' is visible. Country is where the question was asked from, not where readers live.',
        ],
        'ccit' => [
            'Answers linking to one of '.$client.'\'s pages, grouped by the same 5 countries. The share is out of all '.$int($vol['cit'] ?? null).' citations.',
            $semSrc,
            'Where AI sends people to the '.$client.' site.',
        ],
        'lmen' => [
            'Each AI model\'s share of '.$client.'\'s mentions.',
            $semSrc,
            'Which assistants know '.$client.', and which need work.',
        ],
        'lcit' => [
            'Each AI model\'s share of the links to '.$client.' pages.',
            $semSrc,
            'Which assistants send people to the site.',
        ],
        'mmen' => [
            $nbHow.' Each brand\'s mentions in those answers, divided by all brands\' mentions.',
            $semSrc.$mkSrc,
            'Who wins the open questions buyers ask before they pick a brand.',
        ],
        'mcit' => [
            $nbHow.' Each brand\'s links in those answers, divided by all brands\' links.',
            $semSrc.$mkSrc,
            'Whose site AI points buyers to on open questions.',
        ],
        'tcm' => [
            $nbHow.' The 5 countries with the most mentions overall; each bar is one brand\'s mention count there.',
            $semSrc.$mkSrc,
            'Where each competitor is strong, country by country.',
        ],
        'tcc' => [
            $nbHow.' Same 5 countries; each bar is one brand\'s citation count there.',
            $semSrc.$mkSrc,
            'Where each competitor\'s site gets linked, country by country.',
        ],
        'hm' => [
            $nbHow.' The 7 topics with the most mentions. Each cell is the brand\'s share of the mentions in that topic. Outlined = leader, — = no prompt export for that brand.',
            $semSrc.$mkSrc,
            'Which topics to go after: where a competitor leads and '.$client.' is weak.',
        ],
        'hc' => [
            $nbHow.' The 7 topics with the most citations. Each cell is the brand\'s share of the links in that topic.',
            $semSrc.$mkSrc,
            'Which topics need content AI will link to.',
        ],
        'csent' => [
            'A language model rates the tone of every brand named in a tracker answer. Each bar splits that brand\'s rated mentions into positive, neutral and negative; each share is out of that brand\'s rated mentions. Shows '.$client.' and its main competitors (the first '.\App\Services\AiVisibilityPartOne::MAIN_COMPETITORS.' in the Competitors tab order). Brands no AI named are left out.',
            $trSrc,
            'How AIs talk about competitors compared with '.$client.'.',
        ],
        'grp' => [
            'For each brand or place: of the tracker answers to questions that do not name it, the share that do. Avg. position is where it first appears among the tracked names in those answers (1 = named first). Share of group is its mentions over all mentions in its group. '.$client.' counts an answer naming any of its own brands.',
            $trSrc,
            'How often AI brings up each brand, peer resort and destination when people ask without naming it.',
        ],
        'sllm' => [
            $nbHow.' Inside each AI, each brand\'s mentions plus citations divided by the total for '.$client.' and its main competitors: the first '.\App\Services\AiVisibilityPartOne::MAIN_COMPETITORS.' in the Competitors tab order (reorder there to change them).',
            $semSrc.$mkSrc,
            'Which model favours which brand.',
        ],
        'pages' => [
            'Pages on the chosen brand\'s own site that tracker answers link to, counted once per answer (the same article under different addresses counts once). The share is the page\'s links divided by all links to that brand\'s site. Pick the brand in the menu.',
            'Monthly AI question tracker: the links each AI gave in its answers in '.$av['monthLabel'].'. For '.$client.', Microsoft Clarity\'s Copilot citations fill in only when the tracker has no links.',
            'The pages AI trusts, for '.$client.' and each competitor. Keep '.$client.'\'s current, and look at the competitor pages AI prefers when planning new ones.',
        ],
        'doms' => [
            'Every source linked in tracker answers to non-branded questions, minus the brands\' own sites. The share is out of all such links.',
            $trSrc,
            'The third-party sites AI relies on: targets for PR, listings and reviews.',
        ],
        'kpis' => [
            'AI sessions: GA4 sessions in the AI Assistant channel. Share of site: AI sessions divided by all sessions. Conversion: AI key events per session against the whole site. AI revenue: GA4 revenue from those sessions. New users: GA4 first-user channel is an AI assistant. AI referrals: Clarity\'s count of AI-referred sessions.',
            'GA4 Data API (live sync) and the Clarity export for the month.',
            'Whether AI visibility turns into visits and sales. AI sessions are a floor: Google AI Overviews clicks arrive as Google organic.',
        ],
        'asst' => [
            'GA4 AI sessions split by the assistant that sent them, with the key events (purchases) and purchase revenue those visits produced in the month. Revenue is counted on the session that bought.',
            'GA4 Data API (live sync).',
            'Which assistants actually send visitors and money. A floor: Google AI Overviews clicks arrive as Google organic, so Google\'s AI is not in this list.',
        ],
        'beh' => [
            'Clarity metrics for sessions that came from an AI referrer, next to the same metrics for the whole site.',
            'Microsoft Clarity export for the month, filtered to AI referrers.',
            'Whether AI visitors find what they came for. High dead clicks or quick backs point to a landing page problem.',
        ],
        'chan' => [
            'GA4 default channel groups, combined the way the report compares them (the small grey names are GA4\'s own channels in each row). Conversion rate: key events per visit. Revenue per visit: purchase revenue divided by visits. AOV: purchase revenue divided by purchases. Rows run from the most valuable visit down; the whole site is the benchmark at the bottom.',
            'GA4 Data API (live sync).',
            'How valuable AI visitors are next to paid, organic and direct.',
        ],
    ];
    $eyeSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
    $eye = function (string $k) use ($why, $eyeSvg) {
        if (! isset($why[$k])) {
            return '';
        }
        [$how, $src, $use] = $why[$k];

        return '<details class="av-eye" data-eye="'.$k.'" x-data @click.outside="$el.open = false"><summary title="How this is worked out" aria-label="How this is worked out">'.$eyeSvg.'</summary>'
            .'<div class="av-why"><p><b>How it\'s worked out</b>'.e($how).'</p><p><b>Where it comes from</b>'.e($src).'</p><p><b>What it\'s for</b>'.e($use).'</p></div></details>';
    };
@endphp
@include('livewire.pages.client-dashboard.ai-report.av-style')
<div class="av" data-testid="ai-visibility-report">
  <header class="av-top">
    <div>
      <h1 class="av-title">AI Visibility Report · {{ $client }}</h1>
      <p class="av-sub">Part 1: AI visibility, market and competitors · {{ $av['monthLabel'] }}@if($V['available']) · {{ number_format($V['nonBrandedPrompts']) }} non-branded questions, {{ $V['models'] }} AI sources, {{ $isTrk ? 'tracker runs '.implode(', ', $V['runDates']) : 'Semrush capture '.$V['captured'] }}@endif</p>
    </div>
    <span class="av-pill {{ $V['available'] && $T['available'] ? 'real' : 'warn' }}">Visibility: {{ ! $V['available'] ? 'no answers' : ($isTrk ? 'monthly tracker' : 'Semrush '.$V['captured']) }}{{ $G ? ' · Search Console' : '' }} · Traffic: {{ $T['available'] ? 'GA4 live sync' : 'no data' }}</span>
  </header>
  @if(($av['range'] ?? null) && ($TR['firstDate'] ?? null) && $av['range']['from'] < $TR['firstDate'] && $av['range']['to'] >= $TR['firstDate'])
    <p class="av-note" data-testid="av-tracking-start">Tracking for {{ $client }} started on {{ $TR['firstRun'] }}, so every period that includes it shows the same answers ({{ implode(', ', $V['runDates'] ?? []) }}). Periods will differ as monthly runs build up: a new run on the 1st of every month.</p>
  @endif

  <section class="av-sec" id="overview">
    <h2 class="av-sh">Overview</h2>
    <div class="av-g4">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Volume metrics</p><p class="av-ms">{{ $client }}, {{ $isTrk ? 'all AI sources' : 'all models' }}</p></div>{!! $eye('vol') !!}</div>
        <div class="av-vol">
          <div><span class="k">Impressions<small>{{ ($vol['impSource'] ?? null) === 'gsc' ? 'Google AI, Search Console'.($gscSpan ? ' · '.$gscSpan : '') : (($vol['impSource'] ?? null) === 'semrush' ? 'Estimated (Semrush)' : (($vol['impSource'] ?? null) === 'estimate' ? 'Estimated: Google searches × AI naming rate' : 'No Search Console data')) }}</small></span><span class="v">{{ $int($vol['imp'] ?? null) }}</span></div>
          <div><span class="k">Mentions<small>Answers naming {{ $client }}</small></span><span class="v">{{ $V['available'] ? $int($vol['men']) : '—' }}</span></div>
          <div><span class="k">Citations<small>Links to {{ $client }} pages</small></span><span class="v">{{ $V['available'] ? $int($vol['cit']) : '—' }}</span></div>
        </div>
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Share of voice</p><p class="av-ms">Mentions + citations, tracked brands</p></div>{!! $eye('sov') !!}</div>
        @if($V['available'] && $V['sov'])
          <div class="av-donut"><div class="av-chart" {!! $tip !!}>{!! $donut(array_map(fn ($r) => [$B[$r['key']]['name'], $r['sov'], $B[$r['key']]['color'], $B[$r['key']]['name'].': '.$pct($r['sov'])], $V['sov']), false) !!}{!! $tipBox !!}</div>
            <div class="av-legend">{!! $legend(array_map(fn ($r) => [$B[$r['key']]['name'], $pct($r['sov']), $B[$r['key']]['color'], $isMine($r['key'])], $V['sov'])) !!}</div></div>
        @else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Sentiment</p><p class="av-ms">Share of {{ $client }} mentions that are positive</p></div>{!! $eye('sent') !!}</div>
        @if($TR['sentiment'])
          <p class="av-big">{{ $pct($TR['sentiment']['s'], 0) }}</p>
          @php $sn = $TR['sentiment']; $sm = max(1, $sn['men']); @endphp
          <div class="av-bars">
            {!! $bars([['Positive', $sn['pos'] / $sm]], fn ($v) => $int($sn['pos']).' of '.$int($sn['men']).' · '.$pct($v, 0), ['abs' => true, 'fill' => 'ok', 'cls' => 'sent']) !!}
            {!! $bars([['Neutral', ($sn['neu'] ?? 0) / $sm]], fn ($v) => $int($sn['neu'] ?? 0).' of '.$int($sn['men']).' · '.$pct($v, 0), ['abs' => true, 'fill' => 'neu', 'cls' => 'sent']) !!}
            {!! $bars([['Negative', ($sn['neg'] ?? 0) / $sm]], fn ($v) => $int($sn['neg'] ?? 0).' of '.$int($sn['men']).' · '.$pct($v, 0), ['abs' => true, 'fill' => 'neg', 'cls' => 'sent']) !!}
          </div>
          <p class="av-note">Green is positive, grey neutral, orange negative, each out of all rated mentions.</p>
        @else
          <p class="av-big">—</p>
          <p class="av-note">No sentiment for {{ $av['monthLabel'] }}. It comes from the monthly tracker's answers{{ $TR['firstRun'] ? ', and the tracker started on '.$TR['firstRun'].'. Choose '.$TR['firstMonth'].' in the month menu to see it.' : ', and none are stored yet.' }}</p>
        @endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Top 5 topics</p><p class="av-ms">{{ $client }} citations + mentions</p></div>{!! $eye('top5') !!}</div>
        @if($V['available'] && $V['topics'])<div class="av-bars">{!! $bars($V['topics'], $int, ['fill' => 'ac']) !!}</div>@else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Mentions by country</p><p class="av-ms">Top 5, share of {{ $client }} mentions</p></div>{!! $eye('cmen') !!}</div>
        @if($V['available'] && $V['countries'])
          <div class="av-list">@foreach($V['countries'] as $c)<div class="av-li"><span class="fg">{!! $flag($c[0]) !!}</span><span>{{ $c[1] }}</span><span class="n">{{ $int($c[2]) }}</span><span class="p">{{ $pct($c[3]) }}</span></div>@endforeach</div>
        @else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Citations by country</p><p class="av-ms">Same top 5, share of {{ $client }} citations</p></div>{!! $eye('ccit') !!}</div>
        @if($V['available'] && $V['countries'])
          <div class="av-list">@foreach($V['countries'] as $c)<div class="av-li"><span class="fg">{!! $flag($c[0]) !!}</span><span>{{ $c[1] }}</span><span class="n">{{ $int($c[4]) }}</span><span class="p">{{ $pct($c[5]) }}</span></div>@endforeach</div>
        @else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Mentions by LLM</p><p class="av-ms">Where {{ $client }} gets named</p></div>{!! $eye('lmen') !!}</div>
        @if($V['available'] && $V['llm'])
          <div class="av-donut"><div class="av-chart" {!! $tip !!}>{!! $donut(array_map(fn ($r, $i) => [$r[0], $r[1], \App\Services\AiVisibilityPartOne::SERIES[$i % 6], $r[0].': '.$pct($r[1])], $V['llm'], array_keys($V['llm'])), false) !!}{!! $tipBox !!}</div>
            <div class="av-legend">{!! $legend(array_map(fn ($r, $i) => [$r[0], $pct($r[1]), \App\Services\AiVisibilityPartOne::SERIES[$i % 6]], $V['llm'], array_keys($V['llm']))) !!}</div></div>
        @else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Citations per LLM</p><p class="av-ms">Where {{ $client }} pages get linked</p></div>{!! $eye('lcit') !!}</div>
        @if($V['available'] && $V['llm'])
          <div class="av-donut"><div class="av-chart" {!! $tip !!}>{!! $donut(array_map(fn ($r, $i) => [$r[0], $r[2], \App\Services\AiVisibilityPartOne::SERIES[$i % 6], $r[0].': '.$pct($r[2])], $V['llm'], array_keys($V['llm'])), false) !!}{!! $tipBox !!}</div>
            <div class="av-legend">{!! $legend(array_map(fn ($r, $i) => [$r[0], $pct($r[2]), \App\Services\AiVisibilityPartOne::SERIES[$i % 6]], $V['llm'], array_keys($V['llm']))) !!}</div></div>
        @else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
    </div>
  </section>

  <section class="av-sec" id="market">
    <h2 class="av-sh">Market and competitors</h2>
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">By mentions</p><p class="av-ms">Each brand's share of brand mentions, non-branded prompts only</p></div>{!! $eye('mmen') !!}</div>
        @if($mk)<div class="av-bars">{!! $bars(array_map(fn ($r) => [$B[$r[0]]['name'], $r[1], $r[0]], $mk['bm']), $pct, ['me' => fn ($r) => $isMine($r[2])]) !!}</div>{!! $marketNote !!}@else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">By citations</p><p class="av-ms">Each brand's share of brand citations, non-branded prompts only</p></div>{!! $eye('mcit') !!}</div>
        @if($mk)<div class="av-bars">{!! $bars(array_map(fn ($r) => [$B[$r[0]]['name'], $r[1], $r[0]], $mk['bc']), $pct, ['me' => fn ($r) => $isMine($r[2])]) !!}</div>{!! $marketNote !!}@else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
    </div>
    @php $cNames = $mk ? array_map(fn ($c) => $c[1], $mk['countries']) : []; $cFlags = $mk ? array_map(fn ($c) => $flag($c[0]), $mk['countries']) : []; @endphp
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Top countries by mentions</p><p class="av-ms">Each brand's mentions in the 5 countries with the most mentions overall</p></div>{!! $eye('tcm') !!}</div>
      @if($mk && $mk['countries'])
        <div class="av-keys">{!! $keys($cNames, $cFlags) !!}</div>
        <div class="av-tw"><div class="av-chart av-wide" {!! $tip !!}>{!! $grouped($mk['brands'], $cNames, $mk['cbm'], false) !!}{!! $tipBox !!}</div></div>{!! $marketNote !!}
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Top countries by citations</p><p class="av-ms">Each brand's citations in the same 5 countries</p></div>{!! $eye('tcc') !!}</div>
      @if($mk && $mk['countries'])
        <div class="av-keys">{!! $keys($cNames, $cFlags) !!}</div>
        <div class="av-tw"><div class="av-chart av-wide" {!! $tip !!}>{!! $grouped($mk['brands'], $cNames, $mk['cbc'], false) !!}{!! $tipBox !!}</div></div>{!! $marketNote !!}
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
  </section>

  <section class="av-sec" id="topics">
    <h2 class="av-sh">Topics</h2>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Top topics by mention</p><p class="av-ms">Each brand's share of the mentions in that topic. Outlined cell = topic leader</p></div>{!! $eye('hm') !!}</div>
      @if($V['available'] && $V['heatM'])<div class="av-tw"><table class="av-heat"><thead>{!! $heatHead !!}</thead><tbody>{!! $heat($V['heatM']) !!}</tbody></table></div>@if($mk['missing'])<p class="av-note">— = no prompt export for that brand.</p>@endif
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Top topics by citation</p><p class="av-ms">Each brand's share of the citations in that topic. Outlined cell = topic leader</p></div>{!! $eye('hc') !!}</div>
      @if($V['available'] && $V['heatC'])<div class="av-tw"><table class="av-heat"><thead>{!! $heatHead !!}</thead><tbody>{!! $heat($V['heatC']) !!}</tbody></table></div>@if($mk['missing'])<p class="av-note">— = no prompt export for that brand.</p>@endif
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
  </section>

  <section class="av-sec" id="competitors">
    <h2 class="av-sh">Competitors</h2>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Competitor sentiment</p><p class="av-ms">Share of each brand's mentions that are positive. Grey = neutral, orange = negative</p></div>{!! $eye('csent') !!}</div>
      @php $cs = $TR['brandSentiment'] ?? []; @endphp
      @if(collect($cs)->where('client', false)->isNotEmpty())
        <div class="av-tone"><span><i style="background:var(--ok)"></i>Positive</span><span><i style="background:var(--bar)"></i>Neutral</span><span><i style="background:var(--neg)"></i>Negative</span></div>
        <div class="av-bars">
          @foreach($cs as $b)
            @php $bm = max(1, $b['men']); $seg = fn ($n) => round(($n ?? 0) / $bm * 100, 2); $sp = fn ($n) => $pct(($n ?? 0) / $bm, 0); @endphp
            <div class="av-br sent tri{{ ($b['mine'] ?? $b['client']) ? ' me' : '' }}">
              <span class="lb" @if(! empty($b['names'])) title="{{ implode(', ', $b['names']) }}" @endif>{{ $b['name'] }} · {{ $int($b['men']) }} rated</span>
              <span class="vl av-tri"><b class="p" title="{{ $int($b['pos']) }} positive">{{ $sp($b['pos']) }} positive</b> · <b class="u" title="{{ $int($b['neu'] ?? 0) }} neutral">{{ $sp($b['neu'] ?? 0) }} neutral</b> · <b class="n" title="{{ $int($b['neg'] ?? 0) }} negative">{{ $sp($b['neg'] ?? 0) }} negative</b></span>
              <div class="tk stk" title="{{ $b['name'] }}: {{ $int($b['pos']) }} positive, {{ $int($b['neu'] ?? 0) }} neutral, {{ $int($b['neg'] ?? 0) }} negative of {{ $int($b['men']) }}">
                <div class="fl ok" style="width:{{ $seg($b['pos']) }}%"></div><div class="fl neu" style="width:{{ $seg($b['neu'] ?? 0) }}%"></div><div class="fl neg" style="width:{{ $seg($b['neg'] ?? 0) }}%"></div>
              </div>
            </div>
          @endforeach
        </div>
        <p class="av-note">Positive, neutral and negative mentions, each out of all rated mentions, from the monthly prompt tracker's answers in {{ $av['monthLabel'] }}. Brands the AIs did not name are left out.</p>
      @else
        <p class="av-note">No competitor sentiment for {{ $av['monthLabel'] }}. It comes from the monthly tracker's answers{{ $TR['firstRun'] ? ', and the tracker started on '.$TR['firstRun'].'. Choose '.$TR['firstMonth'].' in the month menu to see it.' : ', and none are stored yet.' }}</p>
      @endif
    </div>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Share of voice by LLM</p><p class="av-ms">Each brand's share of voice inside each model</p></div>{!! $eye('sllm') !!}</div>
      @if($V['available'] && $V['sovLlm'])
        @php $llmNames = array_keys($V['sovLlm']); $sovKeys = $V['sovLlmBrands'] ?? $mk['brands']; $sovByBrand = collect($sovKeys)->mapWithKeys(fn ($k) => [$k => array_map(fn ($l) => $V['sovLlm'][$l][$k] ?? 0, $llmNames)])->all(); @endphp
        <div class="av-keys">{!! $keys($llmNames) !!}</div>
        <div class="av-tw"><div class="av-chart av-wide" {!! $tip !!}>{!! $grouped($sovKeys, $llmNames, $sovByBrand, true) !!}{!! $tipBox !!}</div></div>{!! $marketNote !!}
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
    <div class="av-g2">
      @php
          // Each brand's own pages linked in tracker answers. Clarity (Copilot) fills in for the client only when the tracker has none.
          $pgList = collect($av['brands'])->filter(fn ($b) => isset($TR['pages'][$b['key']]))->mapWithKeys(function ($b) use ($TR, $T) {
              $p = $TR['pages'][$b['key']]['pages'];
              $clar = $b['client'] && ! $p && $T['pages'];

              return [$b['key'] => ['name' => $b['name'], 'pages' => $clar ? $T['pages'] : $p, 'clarity' => $clar]];
          });
          if ($pgList->isEmpty() && $T['pages']) {
              $pgList = collect(['b0' => ['name' => $client, 'pages' => $T['pages'], 'clarity' => true]]);
          }
      @endphp
      <div class="av-mod" x-data="{ b: '{{ $pgList->keys()->first() ?? 'b0' }}', n: {{ \Illuminate\Support\Js::from($pgList->map(fn ($x) => $x['name'])) }} }">
        <div class="av-mh"><div><p class="av-mt">Top 5 pages cited for <span x-text="n[b]">{{ $client }}</span></p><p class="av-ms">Own-domain pages the AI links to · citations · share of brand</p></div>
          @if($pgList->count() > 1)<select x-model="b" aria-label="Brand" data-testid="pages-brand">@foreach($pgList as $k => $x)<option value="{{ $k }}">{{ $x['name'] }}</option>@endforeach</select>@endif{!! $eye('pages') !!}</div>
        @forelse($pgList as $k => $x)
          <div x-show="b === '{{ $k }}'" @if($k !== ($pgList->keys()->first() ?? 'b0')) style="display:none" @endif data-pages="{{ $k }}">
            @if($x['pages'])
              <div class="av-pages">@foreach($x['pages'] as $i => $p)<div class="av-pg"><span class="r">{{ $i + 1 }}</span><span class="u">{{ $p[0] }}</span><span class="c">{{ $int($p[1]) }} · {{ $pct($p[2], 0) }}</span></div>@endforeach</div>
              @if($x['clarity'])<p class="av-note">From Clarity (Copilot only): no tracker answer linked to {{ $client }}'s site in {{ $av['monthLabel'] }}.</p>@endif
            @else<p class="av-note">No tracker answer linked to {{ $x['name'] }}'s site in {{ $av['monthLabel'] }}.</p>@endif
          </div>
        @empty
          <p class="av-note">No links to any brand's site in tracker answers for {{ $av['monthLabel'] }}{{ $T['clarityLabel'] ? ', and no Clarity export (the latest is '.$T['clarityLabel'].')' : '' }}.</p>
        @endforelse
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Top domains cited on non-branded topics</p><p class="av-ms">Third-party sources, share of all non-brand citations</p></div>{!! $eye('doms') !!}</div>
        @if($TR['domains'])<div class="av-bars">{!! $bars($TR['domains'], $pct) !!}</div>
        @else<p class="av-note">No source list for {{ $av['monthLabel'] }}. The domains come from the monthly tracker's answers{{ $TR['firstRun'] ? ', and the tracker started on '.$TR['firstRun'].'. Choose '.$TR['firstMonth'].' in the month menu to see them.' : ', and none are stored yet.' }}</p>@endif
      </div>
    </div>
  </section>

  @if(! empty($av['groups']['groups']))
  <section class="av-sec" id="groups" data-testid="av-groups">
    <h2 class="av-sh">Brands, peers and destinations</h2>
    @foreach($av['groups']['groups'] as $grp)
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">{{ $grp['label'] }}</p><p class="av-ms">Share of answers naming each one, when the question does not, {{ $av['monthLabel'] }}</p></div>{!! $eye('grp') !!}</div>
        <div class="av-tw"><table class="av-ch">
          <thead><tr><th>{{ $grp['key'] === 'destination' ? 'Destination' : 'Brand' }}</th><th>Answers naming</th><th>% of answers</th>@if($grp['key'] !== 'own')<th>Share of group</th>@endif<th>Avg. position</th>@foreach($av['groups']['engines'] as [$e, $el])<th>{{ $el }}</th>@endforeach</tr></thead>
          <tbody>
          @foreach($grp['rows'] as $r)
            <tr class="{{ $r['client'] ? 'ai' : '' }}">
              <td>{{ $r['name'] }}@if($r['client'])<small>Any of its own brands</small>@endif</td>
              <td><span class="v">{{ $int($r['men']) }}</span><small>of {{ $int($r['answers']) }}</small></td>
              <td><span class="v">{{ $pct($r['rate']) }}</span></td>
              @if($grp['key'] !== 'own')<td><span class="v">{{ $pct($r['share'], 0) }}</span></td>@endif
              <td>{{ $r['rank'] === null ? '—' : number_format($r['rank'], 1) }}</td>
              @foreach($av['groups']['engines'] as [$e, $el])<td>{{ $pct($r['byAi'][$e] ?? null, 0) }}</td>@endforeach
            </tr>
          @endforeach
          </tbody>
        </table></div>
      </div>
    @endforeach
    <p class="av-note">Every answer from the monthly tracker in {{ $av['monthLabel'] }}, branded questions included, except questions that name the row itself. The cards above use {{ $client }} and its main competitors only.</p>
  </section>
  @endif

  <section class="av-sec" id="traffic">
    <div class="av-shrow"><h2 class="av-sh">AI traffic and behaviour</h2>@if($T['available'])<span class="av-pill real">Real data · GA4{{ $T['clarity'] ? ' and Clarity' : '' }} · {{ $av['shortMonth'] }}{{ $T['through'] ? ' · 1 to '.$T['through'].' only' : '' }}</span>@else<span class="av-pill warn">No GA4 data for {{ $av['shortMonth'] }}</span>@endif{!! $eye('kpis') !!}</div>
    <div class="av-kpis">
      <div class="av-kpi"><p class="av-kl">AI sessions</p><p class="av-kv">{{ $int($T['sessions']) }}</p><p class="av-kn">GA4 · floor</p></div>
      <div class="av-kpi"><p class="av-kl">Share of site</p><p class="av-kv">{{ $pct($T['share'], 2) }}</p><p class="av-kn">of all sessions</p></div>
      <div class="av-kpi"><p class="av-kl">Conversion vs site</p><p class="av-kv">{{ $T['lift'] !== null ? number_format($T['lift'], 1).'×' : '—' }}</p><p class="av-kn">{{ $pct($T['aiRate']) }} vs {{ $pct($T['siteRate']) }} site</p></div>
      <div class="av-kpi"><p class="av-kl">AI revenue</p><p class="av-kv">{{ $T['revenue'] !== null ? 'SAR '.$int($T['revenue']) : '—' }}</p><p class="av-kn">internal only</p></div>
      <div class="av-kpi"><p class="av-kl">AI purchases</p><p class="av-kv">{{ $int($T['purchases'] ?? null) }}</p><p class="av-kn">{{ ($T['sitePurchases'] ?? null) ? 'GA4 purchase events · '.$pct(($T['purchases'] ?? 0) / $T['sitePurchases'], 1).' of site' : 'GA4 purchase events' }}</p></div>
      <div class="av-kpi"><p class="av-kl">AI AOV</p><p class="av-kv">{{ ($T['aov'] ?? null) !== null ? 'SAR '.$int($T['aov']) : '—' }}</p><p class="av-kn">{{ ($T['siteAov'] ?? null) !== null ? 'vs SAR '.$int($T['siteAov']).' site' : 'Average order value' }}</p></div>
      <div class="av-kpi"><p class="av-kl">New users from AI</p><p class="av-kv">{{ $int($T['newUsers']) }}</p><p class="av-kn">GA4 first-user channel</p></div>
      <div class="av-kpi"><p class="av-kl">AI referrals</p><p class="av-kv">{{ $int($T['referrals']) }}</p><p class="av-kn">{{ $T['clarity'] ? 'Clarity · never added to GA4' : 'Clarity · not captured' }}</p></div>
    </div>
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Sessions by assistant</p><p class="av-ms">Where AI visits came from</p></div>{!! $eye('asst') !!}</div>
        @if($T['assistants'])
          <div class="av-bars">{!! $bars($T['assistants'], $int, ['fill' => 'ac', 'me' => fn ($r) => $r[0] === $T['assistants'][0][0]]) !!}</div>
          @if($T['assistantValue'])
            <div class="av-list">@foreach($T['assistantValue'] as [$name, $sess, $kev, $rev])<div class="av-li" style="grid-template-columns:1fr auto auto"><span>{{ $name }}</span><span class="n">{{ $int($kev) }} key event{{ $kev === 1 ? '' : 's' }}</span><span class="p">SAR {{ $int($rev) }}</span></div>@endforeach</div>
          @endif
          @if($T['silent'])<p class="av-note">{{ count($T['silent']) > 1 ? implode(', ', array_slice($T['silent'], 0, -1)).' and '.last($T['silent']) : $T['silent'][0] }} sent nothing GA4 could recognise this month.</p>@endif
        @else<p class="av-note">GA4 recorded no AI assistant sessions for {{ $av['monthLabel'] }}.</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">On-site behaviour</p><p class="av-ms">Clarity, AI visitors only</p></div>{!! $eye('beh') !!}</div>
        @if($T['behaviour'])
          @php $bh = $T['behaviour']; @endphp
          <div class="av-mini">
            <div><p class="av-kl">Sessions</p><p class="n">{{ $int($bh['sessions']) }}</p></div>
            <div><p class="av-kl">Scroll depth</p><p class="n">{{ $pct($bh['scroll']) }}</p></div>
            <div><p class="av-kl">Dead clicks</p><p class="n w">{{ $pct($bh['dead']) }}</p></div>
            <div><p class="av-kl">Quick backs</p><p class="n w">{{ $pct($bh['quick']) }}</p></div>
          </div>
          <p class="av-note">Whole site: {{ $int($bh['site']['sessions']) }} sessions, {{ $pct($bh['site']['scroll']) }} scroll depth, {{ $pct($bh['site']['dead']) }} dead clicks, {{ $pct($bh['site']['quick']) }} quick backs.</p>
        @else<p class="av-note">No Clarity export for {{ $av['monthLabel'] }}{{ $T['clarityLabel'] ? ' (the latest is '.$T['clarityLabel'].')' : '' }}.</p>@endif
      </div>
    </div>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">AI visitors against other channels</p><p class="av-ms">How often each channel's visitors convert and what each visit is worth, against the whole site</p></div>{!! $eye('chan') !!}</div>
      @if(! empty($T['channelRows']))
        @php
            $chRows = collect($T['channelRows']);
            $chAi = $chRows->firstWhere('ai', true);
            $chSite = $chRows->firstWhere('site', true);
            $chMaxRate = max(0.0001, $chRows->max('rate'));
            $chMaxRpv = max(0.0001, $chRows->max('rpv'));
            $cmp = fn ($a, $b) => $a === null || ! $b ? null : ($a >= $b * 1.05 ? 'above' : ($a <= $b * 0.95 ? 'below' : 'level with'));
            $chVerdict = '';
            if ($chAi && $chSite) {
                [$cr, $cv] = [$cmp($chAi['rate'], $chSite['rate']), $cmp($chAi['rpv'], $chSite['rpv'])];
                $chVerdict = $cr === $cv ? $cr.' the site on both' : $cr.' the site on conversion, '.$cv.' it on value per visit';
            }
        @endphp
        @if($chAi && $chSite)
          <p class="av-ch-verdict">AI visitors convert at <b>{{ $pct($chAi['rate']) }}</b> (site {{ $pct($chSite['rate']) }}) and bring <b>SAR {{ number_format($chAi['rpv'], 2) }}</b> per visit (site SAR {{ number_format($chSite['rpv'], 2) }}): {{ $chVerdict }}.</p>
        @endif
        <div class="av-tw"><table class="av-ch">
          <thead><tr><th>Channel</th><th>Visits</th><th>Conversion rate</th><th>Revenue per visit</th><th>AOV</th></tr></thead>
          <tbody>
          @foreach($chRows as $c)
            <tr @class(['ai' => $c['ai'], 'site' => $c['site']])>
              <td>{{ $c['label'] }}@if(! $c['site'] && $c['members'] && ($c['members'] !== [$c['label']]))<small>{{ implode(', ', $c['members']) }}</small>@endif</td>
              <td>{{ $int($c['sessions']) }}</td>
              <td><span class="v">{{ $pct($c['rate']) }}</span><span class="mb"><i style="width:{{ round(($c['rate'] ?? 0) / $chMaxRate * 100, 1) }}%"></i></span></td>
              <td><span class="v">SAR {{ number_format($c['rpv'] ?? 0, 2) }}</span><span class="mb"><i style="width:{{ round(($c['rpv'] ?? 0) / $chMaxRpv * 100, 1) }}%"></i></span></td>
              <td>{{ $c['aov'] !== null ? 'SAR '.$int($c['aov']) : '—' }}</td>
            </tr>
          @endforeach
          </tbody>
        </table></div>
        <p class="av-note">@if($T['conversionEvents'] ?? [])Conversions are the GA4 events {{ implode(', ', $T['conversionEvents']) }}, counted directly because the property has no key events. @endif @if($T['aiLeads'] && ($T['keyEvents'] ?? 0) < 30)Only {{ $int($T['keyEvents']) }} key events came from AI, so treat the lead as early. @endif AI traffic is a floor: Google AI Overviews clicks arrive as Google organic.</p>
      @else<p class="av-note">No GA4 channel data for {{ $av['monthLabel'] }}.</p>@endif
    </div>
  </section>

  <section class="av-sec" id="coverage">
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Data coverage and tech stack</p><p class="av-ms">What each section runs on today, what feeds it, and what replaces it. Solid tag = in use now, dashed = planned</p></div>{!! $eye('cov') !!}</div>
      <div class="av-status">
        <div class="hd"><span>Section</span><span>Data today</span><span>Tech stack</span></div>
        @foreach($av['coverage'] as [$sec, $what, $cls, $status, $detail, $stack])
          <div><span>{{ $sec }}@if($what)<small>{{ $what }}</small>@endif</span><span class="{{ $cls }}">{{ $status }}<small>{{ $detail }}</small></span><span class="av-stack">@foreach($stack as [$tag, $live])<b @class(['next' => ! $live])>{{ $tag }}</b>@endforeach</span></div>
        @endforeach
      </div>
      <p class="av-pipe"><b>Pipeline for every section:</b> source export or connector → upload or live sync in Data &amp; settings → stored in the <b>MySQL</b> database (monthly tracker answers, monthly GA4 and Search Console rows, workbook tables; Semrush reports only for months before the tracker) → <b>AiVisibilityPartOne</b> works out every metric once → this report.</p>
    </div>
  </section>

  <details>
    <summary>Definitions and method</summary>
    <ul>
      @if($isTrk)<li><b>The visibility sections come from the monthly AI question tracker</b>: the tracked questions are asked on the 1st of every month on ChatGPT, Gemini, Perplexity, Claude, Google AI Overviews and AI Mode, and the full answers are stored. {{ $av['monthLabel'] }} has {{ number_format($V['answers']) }} answers. The simulated open model is left out.</li>
      @else<li><b>The visibility sections come from Semrush AI Visibility</b>, which is being replaced: the monthly tracker has no answers for {{ $av['monthLabel'] }}{{ $V['available'] ? ', so the Semrush capture of '.$V['captured'].' is shown' : '' }}. Competitors without a prompt export appear only in share of voice.</li>@endif
      <li><b>Mention</b>: one answer (one question, one AI source, one country) that names the brand. <b>Citation</b>: a link to a page on the brand's own domain inside an answer.</li>
      <li><b>Share of voice</b>: the brand's mentions plus citations, divided by the mentions plus citations of {{ $client }} and its main competitors (the first {{ \App\Services\AiVisibilityPartOne::MAIN_COMPETITORS }} in the Competitors tab order){{ $isTrk ? '' : ' that have a Semrush summary' }}.</li>
      <li><b>Sentiment</b>: positive mentions divided by all mentions of that brand, from the monthly prompt tracker's answers.</li>
      <li><b>Impressions</b>: how often Google showed {{ $client }}'s site in AI Overviews and AI Mode, from Search Console (observed). Other AI assistants publish no impression counts. Only when a month has no Search Console numbers does the report fall back to Semrush's estimate.</li>
      <li><b>Country</b>: the location the question was asked from, not where a reader sits. The report lists the top 5 by mentions.</li>
      <li><b>AI traffic and behaviour is real data</b> from {{ $client }}'s GA4 (live sync) and the Clarity export filtered to AI visitors. AI sessions are a floor: Google AI Overviews clicks arrive as Google organic, and some assistants send no referrer. Top cited pages are, for each brand, the pages on its own site that tracker answers link to; Clarity's Copilot citations fill in for {{ $client }} only when the tracker has none.</li>
      <li>{{ $isTrk ? 'Topics are the tracked questions\' topic labels.' : 'Topics are Semrush\'s topic names.' }} Every market number counts only non-branded questions (no tracked brand name, in any spelling, in the prompt or its topic): each brand's mentions and citations are counted inside those answers.</li>
    </ul>
  </details>
</div>
