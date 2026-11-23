{{-- AI Visibility Report, Part 1. Structure follows the agreed alshifa-ai-visibility-report.html; data from App\Services\AiVisibilityPartOne. --}}
@php
    $V = $av['visibility'];
    $T = $av['traffic'];
    $TR = $av['tracker'];
    $B = collect($av['brands'])->keyBy('key');
    $client = $av['client'];
    $int = fn ($v) => $v === null ? '—' : number_format(round($v));
    $pct = fn ($v, $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $flag = fn (string $cc) => strlen($cc) === 2 ? implode('', array_map(fn ($c) => mb_chr(127397 + ord($c)), str_split(strtoupper($cc)))) : '';
    $nb = fn ($v) => $v === null ? '—' : $v;
    $isTrk = ($V['source'] ?? null) === 'tracker';
    $noSem = 'No AI answers for '.$av['monthLabel'].': the weekly tracker did not run that month and no Semrush capture covers it.';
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
    $keys = fn (array $labels) => implode('', array_map(fn ($t, $i) => '<span><i style="background:'.\App\Services\AiVisibilityPartOne::SERIES[$i % 6].'"></i>'.e($t).'</span>', $labels, array_keys($labels)));

    $niceMax = function ($v) {
        if ($v <= 0) return 1;
        $p = pow(10, floor(log10($v)));
        foreach ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $m) if ($m * $p >= $v) return $m * $p;
        return 10 * $p;
    };
    // Grouped bars: groups = brands, bars = series. $values[brandKey][seriesIndex].
    $grouped = function (array $groupKeys, array $series, array $values, bool $isPct) use ($B, $niceMax, $int, $pct) {
        $W = 1100; $H = 240; $m = ['t' => 12, 'r' => 8, 'b' => 30, 'l' => 44];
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
            $isMe = $B[$k]['client'] ?? false;
            $svg .= '<text x="'.round($m['l'] + $gi * $gw + $gw / 2, 2).'" y="'.($H - $m['b'] + 18).'" text-anchor="middle"'.($isMe ? ' style="fill:var(--fg);font-weight:600"' : '').'>'.e($B[$k]['name']).'</text>';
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
    $heatHead = '<tr><th>Topic</th>'.collect($av['brands'])->map(fn ($b) => '<th'.($b['client'] ? ' class="me"' : '').'>'.e($b['name']).'</th>')->implode('').'</tr>';

    // Eye icon on every box: how the number is worked out, where it comes from, what it is for.
    $vol = $V['volume'] ?? [];
    $semSrc = ! $V['available']
        ? 'No tracker answers and no Semrush capture for '.$av['monthLabel'].'.'
        : ($isTrk
            ? 'Weekly AI question tracker: '.number_format($V['answers']).' answers to '.number_format($V['prompts']).' tracked questions in '.$av['monthLabel'].' (runs on '.implode(', ', $V['runDates']).'), from '.implode(', ', array_column($V['llm'], 0)).'. The simulated open model is left out.'
            : 'Semrush AI Visibility exports (being replaced; the tracker has no answers for this month), captured '.$V['captured'].'. For '.$client.': '.number_format($V['answers']).' answers to '.number_format($V['prompts']).' prompts on '.implode(', ', array_column($V['llm'], 0)).'.');
    $mkSrc = ! $mk ? '' : ($isTrk ? ' All '.count($mk['brands']).' tracked brands are counted.'
        : ' Brands with a prompt export: '.collect($mk['brands'])->map(fn ($k) => $B[$k]['name'])->implode(', ').'.'.($mk['missing'] ? ' Not included yet: '.implode(', ', $mk['missing']).'.' : ''));
    $menHow = $isTrk
        ? 'Mentions: tracker answers that name '.$client.'. Citations: answers that link to one of '.$client.'\'s pages. Every weekly run counts, so a full month holds about four runs.'
        : 'Mentions: answers in the Semrush prompts export that name '.$client.'. Citations: answers that link to one of '.$client.'\'s pages.';
    $impHow = ($vol['impSource'] ?? null) === 'gsc'
        ? 'Impressions: how often Google showed '.$client.'\'s site inside AI Overviews and AI Mode, counted by Search Console. Observed, not estimated'.($gscSpan ? '; this month\'s export covers '.$gscSpan.' only' : '').'.'
        : (($vol['impSource'] ?? null) === 'semrush'
            ? 'Impressions: no Search Console numbers for this month, so this is Semrush\'s estimate: each topic\'s monthly searches ('.number_format($vol['demand'] ?? 0).' across '.number_format($vol['topics'] ?? 0).' topics) times the share of AI answers naming '.$client.', added up.'
            : 'Impressions: no Search Console numbers for this month.');
    $trSrc = 'Weekly prompt tracker: the tracked questions are asked every Monday on each AI source and the full answers are stored. '.number_format($TR['answers']).' answers in '.$av['monthLabel'].'.';
    $nbHow = 'Only questions that name no tracked brand count, so brand searches do not inflate anyone\'s share.';
    $why = [
        'vol' => [
            $impHow.' '.$menHow,
            (($vol['impSource'] ?? null) === 'gsc' ? 'Impressions: Google Search Console (AI Overviews and AI Mode), from the workbook in Data & settings. ' : '').$semSrc,
            'The size of '.$client.'\'s presence in AI answers. Compare it month to month.',
        ],
        'sov' => [
            $isTrk ? 'Each brand\'s mentions plus citations across every tracker answer this month, divided by the total for all tracked brands. Brands no AI named are left out of the chart.' : 'Each brand\'s mentions plus citations, divided by the total for every tracked brand that has a Semrush summary.',
            $isTrk ? $semSrc : 'Semrush brand summaries, one per brand (being replaced).'.($V['available'] && $V['sovMissing'] ? ' No summary yet for '.implode(', ', $V['sovMissing']).'.' : ''),
            'How much of the AI conversation '.$client.' owns against competitors.',
        ],
        'sent' => [
            'A language model reads every tracker answer that names '.$client.' and rates the tone positive, neutral or negative. Positive answers divided by all rated answers.',
            $trSrc,
            'Whether AIs recommend '.$client.' or only list it. A low positive share points to reviews or claims worth fixing.',
        ],
        'top5' => [
            $client.'\'s answers grouped by '.($isTrk ? 'the tracked question\'s topic label (most topics hold one question until the new question list groups them)' : 'Semrush topic').'. Each bar is mentions plus citations in that topic, branded questions included.',
            $semSrc,
            'The subjects '.$client.' is already known for in AI answers.',
        ],
        'cmen' => [
            'Visits to '.$client.'\'s site that came from an AI assistant (GA4\'s AI Assistant channel: ChatGPT, Perplexity, Gemini, Copilot and others), grouped by the visitor\'s country. The share is out of all '.$int($T['countrySessions'] ?? null).' AI visits this month. No AI company says where its users are; this is the one place real users\' countries show up.',
            'GA4 Data API (live sync in Data & settings): sessions by country and source, AI Assistant channel only.',
            'Which countries real AI users who click through to '.$client.' are in. A floor: Google AI Overviews clicks arrive as Google organic, and some assistants pass no referrer.',
        ],
        'ccit' => [
            'Key events (purchases in this GA4 property) from AI visits, by the buyer\'s country, with the revenue they brought. Only countries with at least one key event are listed, most first.',
            'GA4 Data API (live sync in Data & settings), AI Assistant channel only.',
            'Which countries AI visitors actually buy from.',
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
            'A language model rates the tone of every brand named in a tracker answer. Each bar is positive mentions divided by rated mentions; brands no AI named are left out.',
            $trSrc,
            'How AIs talk about competitors compared with '.$client.'.',
        ],
        'sllm' => [
            $nbHow.' Inside each AI, each brand\'s mentions plus citations divided by the total for '.$client.' and its main competitors: the first '.\App\Services\AiVisibilityPartOne::SOV_LLM_COMPETITORS.' in the Competitors tab order (reorder there to change them).',
            $semSrc.$mkSrc,
            'Which model favours which brand.',
        ],
        'pages' => [
            $client.' pages that Microsoft Copilot linked to, from Clarity\'s AI citations report. The share is the page\'s citations divided by all citations.',
            'Microsoft Clarity export for the month, uploaded as a workbook in Data & settings.',
            'The pages AI trusts. Keep them current and model new pages on them.',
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
            'GA4 default channel groups, combined the way the report compares them. Left: key events per session. Right: revenue per session in SAR.',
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
<style>
.av {
  /* RB Benchmarks design system: brand red accent, warm grays, Geist, .card panels */
  --ac: #EF4444; --ac-soft: rgba(239,68,68,0.14); --heat: 239,68,68;
  --panel: linear-gradient(160deg, #1c2130 0%, #161b22 100%); --panel-flat: #161b22;
  --fg: #FFFFFF; --muted: #A8A8A4; --line: rgba(255,255,255,0.08); --line-top: rgba(255,255,255,0.13);
  --ok: #22C55E; --warn: #EAB308; --grid: rgba(255,255,255,0.07); --bar: #555552;
  --s1: #EF4444; --s2: #FCA5A5; --s3: #D4D4D2; --s4: #8E8E8A; --s5: #555552; --s6: #B5ADA5;
  --o1: #D4D4D2; --o2: #A8A8A4; --o3: #787774; --o4: #555552;
  --sans: 'Geist', 'Geist Sans', system-ui, -apple-system, sans-serif;
  --serif: var(--sans);
}
html[dir="rtl"] .av { --sans: 'IBM Plex Sans Arabic', 'Segoe UI', Tahoma, sans-serif; }
html[data-theme="light"] .av {
  --panel: #FFFFFF; --panel-flat: #FFFFFF; --fg: #111111; --muted: #787774; --line: #EAEAEA; --line-top: #EAEAEA;
  --ok: #16A34A; --warn: #D97706; --grid: #F1F1EF; --bar: #D4D4D2;
  --s1: #EF4444; --s2: #FCA5A5; --s3: #3F3F3C; --s4: #787774; --s5: #C4C4C0; --s6: #9C948C;
  --o1: #3F3F3C; --o2: #787774; --o3: #A8A8A4; --o4: #D4D4D2;
}
.av, .av * { box-sizing: border-box; }
.av { color: var(--fg); font-family: var(--sans); font-size: 14px; max-width: 1200px; margin: 0 auto; padding: 32px 0 60px; display: flex; flex-direction: column; gap: 28px; }
.av-top { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
.av-title { font-family: var(--serif); font-weight: 600; letter-spacing: -0.02em; font-size: 1.75rem; margin: 0; color: var(--fg); }
.av-sub { color: var(--muted); font-size: 13px; margin: 6px 0 0; }
.av-pill { display: inline-flex; align-items: center; font-size: 11px; letter-spacing: .04em; text-transform: uppercase; padding: 3px 10px; border-radius: 999px; border: 1px solid var(--line); color: var(--muted); white-space: nowrap; }
.av-pill.warn { color: var(--warn); border-color: var(--warn); }
.av-pill.real { color: var(--ok); border-color: var(--ok); }
.av-sec { display: flex; flex-direction: column; gap: 16px; }
.av-sh { font-size: 1.2rem; font-weight: 600; margin: 8px 0 0; color: var(--fg); }
.av-shrow { display: flex; flex-wrap: wrap; align-items: baseline; gap: 10px; }
.av-g4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; }
.av-g2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr)); gap: 16px; }
.av-mod { background: var(--panel); border: 1px solid var(--line); border-top-color: var(--line-top); border-radius: 12px; padding: 20px; display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.av-mt { font-weight: 600; margin: 0; }
.av-mh, .av-shrow { position: relative; }
.av-mh { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.av details.av-eye { border: 0; padding: 0; background: none; border-radius: 0; flex: none; }
.av-shrow .av-eye { margin-left: auto; align-self: center; }
.av-eye summary { list-style: none; cursor: pointer; width: 28px; height: 28px; display: grid; place-items: center; border-radius: 8px; border: 1px solid var(--line); color: var(--muted); }
.av-eye summary::-webkit-details-marker { display: none; }
.av-eye summary:hover, .av-eye[open] summary { color: var(--ac); border-color: var(--ac); }
.av-eye summary:focus-visible { outline: 2px solid var(--ac); outline-offset: 2px; }
.av-why { position: absolute; left: -8px; right: -8px; top: calc(100% + 8px); z-index: 5; background: var(--panel-flat); border: 1px solid var(--line-top); border-radius: 10px; padding: 12px 14px; box-shadow: 0 10px 28px rgba(0,0,0,.28); font-size: 12.5px; line-height: 1.5; font-weight: 400; display: flex; flex-direction: column; gap: 8px; color: var(--fg); }
.av-shrow .av-why { left: auto; right: 0; width: min(460px, 100%); }
.av-why p { margin: 0; }
.av-why b { display: block; font-size: 10px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); margin-bottom: 2px; }
@media print { .av-eye { display: none; } }
.av-ms { font-size: 12px; color: var(--muted); margin: 2px 0 0; }
.av-vol { display: flex; flex-direction: column; gap: 14px; }
.av-vol div { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; border-bottom: 1px solid var(--line); padding-bottom: 10px; }
.av-vol div:last-child { border-bottom: 0; padding-bottom: 0; }
.av-vol .k { font-size: 13px; color: var(--muted); }
.av-vol .k small { display: block; font-size: 11px; }
.av-vol .v { font-family: var(--serif); font-weight: 600; letter-spacing: -0.02em; font-size: 1.6rem; font-variant-numeric: tabular-nums; }
.av-big { font-family: var(--serif); font-weight: 600; letter-spacing: -0.02em; font-size: 2.1rem; font-variant-numeric: tabular-nums; margin: 0; line-height: 1.1; }
.av-bars { display: flex; flex-direction: column; gap: 12px; }
.av-br { display: grid; grid-template-columns: 1fr auto; gap: 4px 10px; align-items: baseline; font-size: 13px; }
.av-br .lb { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; unicode-bidi: plaintext; }
.av-br .vl { font-variant-numeric: tabular-nums; color: var(--muted); }
.av-br .tk { grid-column: 1 / -1; height: 6px; border-radius: 999px; background: var(--line); overflow: hidden; }
.av-br .fl { height: 100%; border-radius: 999px; background: var(--bar); }
.av-br.me .lb { font-weight: 600; }
.av-br.me .vl { color: var(--ac); font-weight: 600; }
.av-br.me .fl, .av-br .fl.ac { background: var(--ac); }
.av-br .fl.ok { background: var(--ok); }
.av-br.sent .tk { height: 10px; }
.av-list { display: flex; flex-direction: column; gap: 8px; font-size: 13px; }
.av-li { display: grid; grid-template-columns: 26px 1fr auto auto; gap: 10px; align-items: center; border-bottom: 1px solid var(--line); padding-bottom: 8px; }
.av-li:last-child { border-bottom: 0; }
.av-li .fg { font-size: 18px; line-height: 1; }
.av-li .n { font-variant-numeric: tabular-nums; text-align: right; }
.av-li .p { font-variant-numeric: tabular-nums; color: var(--muted); text-align: right; min-width: 52px; }
.av-chart { position: relative; width: 100%; }
.av-chart svg { display: block; height: auto; }
.av-chart svg text { font-size: 11px; fill: var(--muted); font-family: var(--sans); }
.av-donut { display: flex; align-items: center; gap: 20px; flex-wrap: wrap; }
.av-donut .av-chart { width: 130px; flex: 0 0 130px; min-height: 130px; }
.av-legend { display: flex; flex-direction: column; gap: 7px; font-size: 12px; flex: 1; min-width: 130px; }
.av-legend div { display: grid; grid-template-columns: 10px 1fr auto; gap: 8px; align-items: center; }
.av-legend i { width: 10px; height: 10px; border-radius: 3px; display: block; }
.av-legend .v { font-variant-numeric: tabular-nums; font-weight: 600; }
.av-legend .me { font-weight: 600; }
.av-keys { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 12px; color: var(--muted); }
.av-keys span { display: inline-flex; align-items: center; gap: 6px; }
.av-keys i { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
.av-tip { position: absolute; pointer-events: none; background: var(--panel-flat); border: 1px solid var(--line); box-shadow: 0 4px 14px rgba(0,0,0,.12); border-radius: 8px; padding: 6px 10px; font-size: 12px; color: var(--fg); white-space: nowrap; z-index: 2; display: none; }
.av-tw { overflow-x: auto; }
.av-wide { min-width: 640px; }
.av-heat { width: 100%; border-collapse: separate; border-spacing: 3px; font-size: 12px; font-variant-numeric: tabular-nums; }
.av-heat th { text-align: center; font-weight: 600; color: var(--muted); padding: 6px; font-size: 11px; }
.av-heat th:first-child { text-align: left; }
.av-heat th.me { color: var(--ac); }
.av-heat td { text-align: center; padding: 8px 6px; border-radius: 6px; }
.av-heat td:first-child { text-align: left; white-space: nowrap; unicode-bidi: plaintext; }
.av-heat td.top { outline: 1.5px solid var(--ac); }
.av-note { font-size: 12px; color: var(--muted); margin: 0; line-height: 1.5; }
.av-pages { display: flex; flex-direction: column; gap: 8px; font-size: 13px; }
.av-pg { display: grid; grid-template-columns: 22px 1fr auto; gap: 8px; align-items: baseline; border-bottom: 1px solid var(--line); padding-bottom: 8px; }
.av-pg:last-child { border-bottom: 0; }
.av-pg .r { color: var(--muted); font-variant-numeric: tabular-nums; }
.av-pg .u { unicode-bidi: plaintext; word-break: break-all; }
.av-pg .c { font-variant-numeric: tabular-nums; color: var(--muted); white-space: nowrap; }
.av-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); border: 1px solid var(--line); border-top-color: var(--line-top); border-radius: 12px; background: var(--panel); overflow: hidden; }
.av-kpi { padding: 14px 20px; border-right: 1px solid var(--line); display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.av-kpi:last-child { border-right: 0; }
.av-kl { font-size: 10px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); margin: 0; }
.av-kv { font-size: 1.6rem; font-weight: 600; letter-spacing: -0.02em; font-variant-numeric: tabular-nums; margin: 0; line-height: 1.15; }
.av-kn { font-size: 11px; color: var(--muted); margin: 0; }
.av-mini { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.av-mini .n { font-size: 1.3rem; font-variant-numeric: tabular-nums; margin: 2px 0 0; }
.av-mini .n.w { color: var(--warn); }
.av-status { display: flex; flex-direction: column; gap: 8px; font-size: 13px; }
.av-status > div { display: grid; grid-template-columns: minmax(120px, 1fr) minmax(0, 1.4fr) minmax(0, 1.8fr); gap: 12px; border-bottom: 1px solid var(--line); padding-bottom: 8px; }
.av-status > div:last-child { border-bottom: 0; padding-bottom: 0; }
.av-status > div.hd { font-size: 11px; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
@media (max-width: 640px) { .av-status > div { grid-template-columns: 1fr; gap: 4px; } .av-status > div.hd { display: none; } .av-pill { white-space: normal; } }
.av-status .ok { color: var(--ok); } .av-status .part { color: var(--ac); } .av-status .no { color: var(--muted); }
.av-status small { display: block; color: var(--muted); font-size: 11px; margin-top: 2px; }
.av-stack { display: flex; flex-wrap: wrap; gap: 4px; align-content: flex-start; }
.av-stack b { font-weight: 400; font-size: 11px; padding: 1px 7px; border-radius: 999px; border: 1px solid var(--line); white-space: nowrap; }
.av-stack b.next { border-style: dashed; color: var(--muted); }
.av-pipe { font-size: 12px; color: var(--muted); margin: 0; line-height: 1.6; }
.av-pipe b { color: var(--fg); font-weight: 600; }
.av details { border: 1px solid var(--line); border-radius: 12px; padding: 14px 20px; background: var(--panel); }
.av summary { cursor: pointer; font-weight: 600; }
.av details ul { margin: 12px 0 0; padding-left: 1.2em; line-height: 1.6; font-size: 13px; list-style: disc; }
@media print { .av-mod, .av-kpis, .av details { break-inside: avoid; } }
</style>
<div class="av" data-testid="ai-visibility-report">
  <header class="av-top">
    <div>
      <h1 class="av-title">AI Visibility Report · {{ $client }}</h1>
      <p class="av-sub">Part 1: AI visibility, market and competitors · {{ $av['monthLabel'] }}@if($V['available']) · {{ number_format($V['nonBrandedPrompts']) }} non-branded questions, {{ $V['models'] }} AI sources, {{ $isTrk ? 'tracker runs '.implode(', ', $V['runDates']) : 'Semrush capture '.$V['captured'] }}@endif</p>
    </div>
    <span class="av-pill {{ $V['available'] && $T['available'] ? 'real' : 'warn' }}">Visibility: {{ ! $V['available'] ? 'no answers' : ($isTrk ? 'weekly tracker' : 'Semrush '.$V['captured']) }}{{ $G ? ' · Search Console' : '' }} · Traffic: {{ $T['available'] ? 'GA4 live sync' : 'no data' }}</span>
  </header>

  <section class="av-sec" id="overview">
    <h2 class="av-sh">Overview</h2>
    <div class="av-g4">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Volume metrics</p><p class="av-ms">{{ $client }}, {{ $isTrk ? 'all AI sources' : 'all models' }}</p></div>{!! $eye('vol') !!}</div>
        <div class="av-vol">
          <div><span class="k">Impressions<small>{{ ($vol['impSource'] ?? null) === 'gsc' ? 'Google AI, Search Console'.($gscSpan ? ' · '.$gscSpan : '') : (($vol['impSource'] ?? null) === 'semrush' ? 'Estimated (Semrush)' : 'No Search Console data') }}</small></span><span class="v">{{ $int($vol['imp'] ?? null) }}</span></div>
          <div><span class="k">Mentions<small>Answers naming {{ $client }}</small></span><span class="v">{{ $V['available'] ? $int($vol['men']) : '—' }}</span></div>
          <div><span class="k">Citations<small>Links to {{ $client }} pages</small></span><span class="v">{{ $V['available'] ? $int($vol['cit']) : '—' }}</span></div>
        </div>
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Share of voice</p><p class="av-ms">Mentions + citations, tracked brands</p></div>{!! $eye('sov') !!}</div>
        @if($V['available'] && $V['sov'])
          @php $meSov = collect($V['sov'])->firstWhere('key', 'b0'); @endphp
          <div class="av-donut"><div class="av-chart" {!! $tip !!}>{!! $donut(array_map(fn ($r) => [$B[$r['key']]['name'], $r['sov'], $B[$r['key']]['color'], $B[$r['key']]['name'].': '.$pct($r['sov'])], $V['sov']), true, $meSov ? $pct($meSov['sov']) : null) !!}{!! $tipBox !!}</div>
            <div class="av-legend">{!! $legend(array_map(fn ($r) => [$B[$r['key']]['name'], $pct($r['sov']), $B[$r['key']]['color'], $B[$r['key']]['client']], $V['sov'])) !!}</div></div>
        @else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Sentiment</p><p class="av-ms">Share of {{ $client }} mentions that are positive</p></div>{!! $eye('sent') !!}</div>
        @if($TR['sentiment'])
          <p class="av-big">{{ $pct($TR['sentiment']['s'], 0) }}</p>
          <div class="av-bars">{!! $bars([['Positive', $TR['sentiment']['s']]], fn () => $int($TR['sentiment']['pos']).' of '.$int($TR['sentiment']['men']), ['abs' => true, 'fill' => 'ok', 'cls' => 'sent']) !!}</div>
          <p class="av-note">Green is positive. The grey remainder is neutral or negative.</p>
        @else
          <p class="av-big">—</p>
          <p class="av-note">No sentiment for {{ $av['monthLabel'] }}. It comes from the weekly tracker's answers{{ $TR['firstRun'] ? ', and the tracker started on '.$TR['firstRun'].'. Choose '.$TR['firstMonth'].' in the month menu to see it.' : ', and none are stored yet.' }}</p>
        @endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Top 5 topics</p><p class="av-ms">{{ $client }} citations + mentions</p></div>{!! $eye('top5') !!}</div>
        @if($V['available'] && $V['topics'])<div class="av-bars">{!! $bars($V['topics'], $int, ['fill' => 'ac']) !!}</div>@else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">AI visitors by country</p><p class="av-ms">Top 5, share of visits from AI assistants (GA4)</p></div>{!! $eye('cmen') !!}</div>
        @if($T['countries'])
          <div class="av-list">@foreach($T['countries'] as $c)<div class="av-li"><span class="fg">{{ $flag($c[0]) }}</span><span>{{ $c[1] }}</span><span class="n">{{ $int($c[2]) }}</span><span class="p">{{ $pct($c[3]) }}</span></div>@endforeach</div>
          @if($T['assistantTop'])<p class="av-note">{{ collect($T['assistantTop'])->take(3)->map(fn ($a) => $a['assistant'].' ('.$int($a['sessions']).' visits): '.$a['country'].' '.$pct($a['share'], 0))->implode(' · ') }}</p>@endif
        @else<p class="av-note">No AI visits by country for {{ $av['monthLabel'] }} yet. Sync GA4 in Data &amp; settings.</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">AI key events by country</p><p class="av-ms">Where AI visitors bought: key events and revenue</p></div>{!! $eye('ccit') !!}</div>
        @if($T['kevCountries'])
          <div class="av-list">@foreach($T['kevCountries'] as $c)<div class="av-li"><span class="fg">{{ $flag($c[0]) }}</span><span>{{ $c[1] }}</span><span class="n">{{ $int($c[2]) }}</span><span class="p">SAR {{ $int($c[4]) }}</span></div>@endforeach</div>
          @if(($T['countryKeyEvents'] ?? 0) < 30)<p class="av-note">Only {{ $int($T['countryKeyEvents']) }} key event{{ $T['countryKeyEvents'] === 1 ? '' : 's' }} from AI visitors this month, so read the split as early.</p>@endif
        @elseif($T['countries'])<p class="av-note">AI visitors made no key events in {{ $av['monthLabel'] }}.</p>
        @else<p class="av-note">No AI visits by country for {{ $av['monthLabel'] }} yet. Sync GA4 in Data &amp; settings.</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Mentions by LLM</p><p class="av-ms">Where {{ $client }} gets named</p></div>{!! $eye('lmen') !!}</div>
        @if($V['available'] && $V['llm'])
          <div class="av-donut"><div class="av-chart" {!! $tip !!}>{!! $donut(array_map(fn ($r, $i) => [$r[0], $r[1], \App\Services\AiVisibilityPartOne::SERIES[$i % 6], $r[0].': '.$pct($r[1])], $V['llm'], array_keys($V['llm'])), true) !!}{!! $tipBox !!}</div>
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
        @if($mk)<div class="av-bars">{!! $bars(array_map(fn ($r) => [$B[$r[0]]['name'], $r[1], $r[0]], $mk['bm']), $pct, ['me' => fn ($r) => $r[2] === 'b0']) !!}</div>{!! $marketNote !!}@else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">By citations</p><p class="av-ms">Each brand's share of brand citations, non-branded prompts only</p></div>{!! $eye('mcit') !!}</div>
        @if($mk)<div class="av-bars">{!! $bars(array_map(fn ($r) => [$B[$r[0]]['name'], $r[1], $r[0]], $mk['bc']), $pct, ['me' => fn ($r) => $r[2] === 'b0']) !!}</div>{!! $marketNote !!}@else<p class="av-note">{{ $noSem }}</p>@endif
      </div>
    </div>
    @php $cNames = $mk ? array_map(fn ($c) => $flag($c[0]).' '.$c[1], $mk['countries']) : []; @endphp
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Top countries by mentions</p><p class="av-ms">Each brand's mentions in the 5 countries with the most mentions overall</p></div>{!! $eye('tcm') !!}</div>
      @if($mk && $mk['countries'])
        <div class="av-keys">{!! $keys($cNames) !!}</div>
        <div class="av-tw"><div class="av-chart av-wide" {!! $tip !!}>{!! $grouped($mk['brands'], $cNames, $mk['cbm'], false) !!}{!! $tipBox !!}</div></div>{!! $marketNote !!}
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Top countries by citations</p><p class="av-ms">Each brand's citations in the same 5 countries</p></div>{!! $eye('tcc') !!}</div>
      @if($mk && $mk['countries'])
        <div class="av-keys">{!! $keys($cNames) !!}</div>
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
      <div class="av-mh"><div><p class="av-mt">Competitor sentiment</p><p class="av-ms">Share of each brand's mentions that are positive. Grey = neutral or negative</p></div>{!! $eye('csent') !!}</div>
      @php $cs = $TR['brandSentiment'] ?? []; @endphp
      @if(collect($cs)->where('client', false)->isNotEmpty())
        <div class="av-bars">{!! $bars(array_map(fn ($b) => [$b['name'].' · '.$int($b['pos']).' of '.$int($b['men']), $b['s']], $cs), fn ($v) => $pct($v, 0), ['abs' => true, 'fill' => 'ok', 'cls' => 'sent', 'me' => fn ($r) => str_starts_with($r[0], $client.' · ')]) !!}</div>
        <p class="av-note">Positive mentions out of all rated mentions, from the weekly prompt tracker's answers in {{ $av['monthLabel'] }}. Brands the AIs did not name are left out.</p>
      @else
        <p class="av-note">No competitor sentiment for {{ $av['monthLabel'] }}. It comes from the weekly tracker's answers{{ $TR['firstRun'] ? ', and the tracker started on '.$TR['firstRun'].'. Choose '.$TR['firstMonth'].' in the month menu to see it.' : ', and none are stored yet.' }}</p>
      @endif
    </div>
    <div class="av-mod">
      <div class="av-mh"><div><p class="av-mt">Share of voice by LLM</p><p class="av-ms">{{ $client }} and its {{ max(0, count($V['sovLlmBrands'] ?? []) - 1) }} main competitors: each one's share of voice inside each AI</p></div>{!! $eye('sllm') !!}</div>
      @if($V['available'] && $V['sovLlm'])
        @php $llmNames = array_keys($V['sovLlm']); $sovKeys = $V['sovLlmBrands'] ?? $mk['brands']; $sovByBrand = collect($sovKeys)->mapWithKeys(fn ($k) => [$k => array_map(fn ($l) => $V['sovLlm'][$l][$k] ?? 0, $llmNames)])->all(); @endphp
        <div class="av-keys">{!! $keys($llmNames) !!}</div>
        <div class="av-tw"><div class="av-chart av-wide" {!! $tip !!}>{!! $grouped($sovKeys, $llmNames, $sovByBrand, true) !!}{!! $tipBox !!}</div></div>{!! $marketNote !!}
      @else<p class="av-note">{{ $noSem }}</p>@endif
    </div>
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Top 5 pages cited for {{ $client }}</p><p class="av-ms">Own-domain pages Copilot links to (Clarity) · citations · share of brand</p></div>{!! $eye('pages') !!}</div>
        @if($T['pages'])
          <div class="av-pages">@foreach($T['pages'] as $i => $p)<div class="av-pg"><span class="r">{{ $i + 1 }}</span><span class="u">{{ $p[0] }}</span><span class="c">{{ $int($p[1]) }} · {{ $pct($p[2], 0) }}</span></div>@endforeach</div>
        @else<p class="av-note">No Clarity export for {{ $av['monthLabel'] }}{{ $T['clarityLabel'] ? ' (the latest is '.$T['clarityLabel'].')' : '' }}.</p>@endif
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Top domains cited on non-branded topics</p><p class="av-ms">Third-party sources, share of all non-brand citations</p></div>{!! $eye('doms') !!}</div>
        @if($TR['domains'])<div class="av-bars">{!! $bars($TR['domains'], $pct) !!}</div>
        @else<p class="av-note">No source list for {{ $av['monthLabel'] }}. The domains come from the weekly tracker's answers{{ $TR['firstRun'] ? ', and the tracker started on '.$TR['firstRun'].'. Choose '.$TR['firstMonth'].' in the month menu to see them.' : ', and none are stored yet.' }}</p>@endif
      </div>
    </div>
  </section>

  <section class="av-sec" id="traffic">
    <div class="av-shrow"><h2 class="av-sh">AI traffic and behaviour</h2>@if($T['available'])<span class="av-pill real">Real data · GA4{{ $T['clarity'] ? ' and Clarity' : '' }} · {{ $av['shortMonth'] }}{{ $T['through'] ? ' · 1 to '.$T['through'].' only' : '' }}</span>@else<span class="av-pill warn">No GA4 data for {{ $av['shortMonth'] }}</span>@endif{!! $eye('kpis') !!}</div>
    <div class="av-kpis">
      <div class="av-kpi"><p class="av-kl">AI sessions</p><p class="av-kv">{{ $int($T['sessions']) }}</p><p class="av-kn">GA4 · floor</p></div>
      <div class="av-kpi"><p class="av-kl">Share of site</p><p class="av-kv">{{ $pct($T['share'], 2) }}</p><p class="av-kn">of all sessions</p></div>
      <div class="av-kpi"><p class="av-kl">Conversion vs site</p><p class="av-kv">{{ $T['lift'] !== null ? number_format($T['lift'], 1).'×' : '—' }}</p><p class="av-kn">{{ $pct($T['aiRate']) }} vs {{ $pct($T['siteRate']) }} site</p></div>
      <div class="av-kpi"><p class="av-kl">AI revenue</p><p class="av-kv">{{ $T['revenue'] !== null ? 'SAR '.$int($T['revenue']) : '—' }}</p><p class="av-kn">internal only</p></div>
      <div class="av-kpi"><p class="av-kl">New users from AI</p><p class="av-kv">{{ $int($T['newUsers']) }}</p><p class="av-kn">GA4 first-user channel</p></div>
      <div class="av-kpi"><p class="av-kl">AI referrals</p><p class="av-kv">{{ $int($T['referrals']) }}</p><p class="av-kn">{{ $T['clarity'] ? 'Clarity · never added to GA4' : 'Clarity · not captured' }}</p></div>
    </div>
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Sessions by assistant</p><p class="av-ms">Where AI visits came from, and what each brought in</p></div>{!! $eye('asst') !!}</div>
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
      <div class="av-mh"><div><p class="av-mt">AI visitors against other channels</p><p class="av-ms">Left: key events per session. Right: revenue per session (SAR)</p></div>{!! $eye('chan') !!}</div>
      @if($T['kev'])
        <div class="av-mini"><div class="av-bars">{!! $bars($T['kev'], $pct, ['me' => fn ($r) => $r[0] === 'AI assistants']) !!}</div><div class="av-bars">{!! $bars($T['rps'], fn ($v) => number_format($v, 2), ['me' => fn ($r) => $r[0] === 'AI assistants']) !!}</div></div>
        <p class="av-note">@if($T['aiLeads'] && ($T['keyEvents'] ?? 0) < 30)Only {{ $int($T['keyEvents']) }} key events came from AI, so treat the lead as early. @endif AI traffic is a floor: Google AI Overviews clicks arrive as Google organic.</p>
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
      <p class="av-pipe"><b>Pipeline for every section:</b> source export or connector → upload or live sync in Data &amp; settings → stored in the <b>MySQL</b> database (weekly tracker answers, monthly GA4 and Search Console rows, workbook tables; Semrush reports only for months before the tracker) → <b>AiVisibilityPartOne</b> works out every metric once → this report.</p>
    </div>
  </section>

  <details>
    <summary>Definitions and method</summary>
    <ul>
      @if($isTrk)<li><b>The visibility sections come from the weekly AI question tracker</b>: the tracked questions are asked every Monday on ChatGPT, Gemini, Perplexity, Claude, Google AI Overviews and AI Mode, and the full answers are stored. {{ $av['monthLabel'] }} has {{ number_format($V['answers']) }} answers. The simulated open model is left out.</li>
      @else<li><b>The visibility sections come from Semrush AI Visibility</b>, which is being replaced: the weekly tracker has no answers for {{ $av['monthLabel'] }}{{ $V['available'] ? ', so the Semrush capture of '.$V['captured'].' is shown' : '' }}. Competitors without a prompt export appear only in share of voice.</li>@endif
      <li><b>Mention</b>: one answer (one question, one AI source, one country) that names the brand. <b>Citation</b>: a link to a page on the brand's own domain inside an answer.</li>
      <li><b>Share of voice</b>: the brand's mentions plus citations, divided by the mentions plus citations of all tracked brands{{ $isTrk ? '' : ' with a Semrush summary' }}.</li>
      <li><b>Sentiment</b>: positive mentions divided by all mentions of that brand, from the weekly prompt tracker's answers.</li>
      <li><b>Impressions</b>: how often Google showed {{ $client }}'s site in AI Overviews and AI Mode, from Search Console (observed). Other AI assistants publish no impression counts. Only when a month has no Search Console numbers does the report fall back to Semrush's estimate.</li>
      <li><b>Country</b>: no AI company says where its users are. The two country boxes in the overview are real AI visitors to {{ $client }}'s site by their GA4 country. Elsewhere, country means where the tracker asked the question from.</li>
      <li><b>AI traffic and behaviour is real data</b> from {{ $client }}'s GA4 (live sync) and the Clarity export filtered to AI visitors. AI sessions are a floor: Google AI Overviews clicks arrive as Google organic, and some assistants send no referrer. Top cited pages come from Clarity, which reports Copilot citations.</li>
      <li>{{ $isTrk ? 'Topics are the tracked questions\' topic labels.' : 'Topics are Semrush\'s topic names.' }} Every market number counts only non-branded questions (no tracked brand name, in any spelling, in the prompt or its topic): each brand's mentions and citations are counted inside those answers.</li>
    </ul>
  </details>
</div>
