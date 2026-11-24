{{-- AI visibility: our weekly tracker against the latest Semrush AI Visibility capture. Data from AiVisibilityPartOne::semrushComparison(). Separate page; the agreed report is not changed. --}}
@php
    $c = $cmp;
    $client = $c['client'];
    $ready = $c['semrush']['available'] && $c['tracker']['available'];
    $pct = fn ($v, $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $int = fn ($v) => $v === null ? '—' : number_format(round($v));
    $flag = fn (string $cc) => strlen($cc) === 2 ? implode('', array_map(fn ($ch) => mb_chr(127397 + ord($ch)), str_split(strtoupper($cc)))) : '';
    $cap = $c['semrush']['captured'] ?? '—';
    $runs = implode(', ', $c['tracker']['runDates'] ?? []);
    $ck = $c['check'] ?? null;
    $why = $ready ? [
        'method' => [
            'Side by side: what each source asks, where from, how often, and what it keeps.',
            'Semrush AI Visibility exports captured '.$cap.' (stored in the app). Weekly tracker answers in '.$c['periodLabel'].' (runs '.$runs.'). Google AI impressions from Search Console.',
            'Read this first: the two sources count different things, so the same brand can look different in each.',
        ],
        'sov' => [
            'Each brand\'s mentions plus citations, divided by the total for the brands Semrush has a summary for. The tracker\'s counts are shared out over the same '.count($c['sov']).' brands so the two columns add up to 100% each.',
            'Semrush brand summaries ('.$cap.'). Tracker answers in '.$c['periodLabel'].', every question counted.',
            'Shows whether Semrush and the tracker rank the brands the same way.',
        ],
        'llm' => [
            'Semrush and tracker columns: each AI\'s share of the answers that name '.$client.'. Named in: the share of all tracker answers from that AI that name '.$client.' (Semrush has no such number, because it only exports answers where the brand appears).',
            'Semrush prompt export for '.$client.' ('.$cap.'). Tracker answers in '.$c['periodLabel'].'.',
            'Shows which AIs matter most for '.$client.', and the two AIs Semrush does not cover.',
        ],
        'cty' => [
            'Share of the answers naming '.$client.', by the country the question was asked from.',
            'Semrush asks from '.$c['semCountries'].' countries. The tracker asks its questions from the country set on each question.',
            'Country here is where the question was asked from, not where readers live. Different country mixes explain part of any gap.',
        ],
        'check' => [
            'For every question Semrush lists for '.$client.' that the tracker also asked on the same AI from the same country, the tracker\'s latest answer is checked: did it also name, or link to, '.$client.'?',
            'Semrush prompt export ('.$cap.') matched to tracker answers in '.$c['periodLabel'].' by question text (case, punctuation and Arabic letter forms ignored).',
            'A direct accuracy check. AI answers change from day to day, so some disagreement is normal; a large gap means one source over- or under-reports.',
        ],
        'topics' => [
            'Semrush: its own topics for '.$client.' with monthly search volume and the share of answers naming '.$client.' (visibility). Tracker: the tracked questions\' topic groups, with the share of answers naming '.$client.'.',
            'Semrush topic export ('.$cap.'). Tracker answers in '.$c['periodLabel'].'.',
            'Topic names differ between the two, so read them as two lists, not row against row.',
        ],
    ] : [];
    $eyeSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
    $eye = function (string $k) use ($why, $eyeSvg) {
        if (! isset($why[$k])) return '';
        [$how, $src, $use] = $why[$k];

        return '<details class="av-eye" data-eye="'.$k.'" x-data @click.outside="$el.open = false"><summary title="How this is worked out" aria-label="How this is worked out">'.$eyeSvg.'</summary>'
            .'<div class="av-why"><p><b>How it\'s worked out</b>'.e($how).'</p><p><b>Where it comes from</b>'.e($src).'</p><p><b>What it\'s for</b>'.e($use).'</p></div></details>';
    };
    // Two bars per row: Semrush (grey) above, tracker (red) below, on the same scale.
    $pair = function (string $label, ?float $sem, ?float $trk, float $max, bool $me = false, string $extra = '') use ($pct) {
        $w = fn ($v) => $v === null ? 0 : round(min(1, $v / max(0.0001, $max)) * 100, 1);

        return '<div class="avc-row'.($me ? ' me' : '').'"><div class="lb">'.e($label).$extra.'</div>'
            .'<div class="bar"><span class="tk"><i class="sm" style="width:'.$w($sem).'%"></i></span><span class="vl">'.($sem === null ? 'not covered' : $pct($sem)).'</span></div>'
            .'<div class="bar"><span class="tk"><i class="tr" style="width:'.$w($trk).'%"></i></span><span class="vl t">'.($trk === null ? 'not covered' : $pct($trk)).'</span></div></div>';
    };
    $legend = '<div class="av-keys"><span><i style="background:var(--s4)"></i>Semrush, '.e($cap).'</span><span><i style="background:var(--ac)"></i>Our tracker, '.e($c['periodLabel']).'</span></div>';
    $yn = fn (bool $v) => $v ? '<b class="y">Yes</b>' : '<b class="n">No</b>';
@endphp
@include('livewire.pages.client-dashboard.ai-report.av-style')
<style>
.avc-rows { display: flex; flex-direction: column; gap: 14px; }
.avc-row { display: grid; grid-template-columns: minmax(110px, 180px) 1fr; gap: 4px 14px; align-items: center; font-size: 13px; }
.avc-row .lb { grid-row: span 2; min-width: 0; unicode-bidi: plaintext; }
.avc-row .lb small { display: block; color: var(--muted); font-size: 11px; }
.avc-row.me .lb { font-weight: 600; }
.avc-row .bar { display: grid; grid-template-columns: 1fr 78px; gap: 10px; align-items: center; }
.avc-row .tk { height: 7px; border-radius: 999px; background: var(--line); overflow: hidden; }
.avc-row .tk i { display: block; height: 100%; border-radius: 999px; }
.avc-row .tk i.sm { background: var(--s4); }
.avc-row .tk i.tr { background: var(--ac); }
.avc-row .vl { font-variant-numeric: tabular-nums; color: var(--muted); text-align: right; font-size: 12px; }
.avc-row .vl.t { color: var(--fg); }
.avc-tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; font-variant-numeric: tabular-nums; }
.avc-tbl th { text-align: right; vertical-align: bottom; font-weight: 600; color: var(--muted); font-size: 10.5px; letter-spacing: .04em; text-transform: uppercase; padding: 6px 8px; border-bottom: 1px solid var(--line); line-height: 1.3; }
.avc-tbl td { text-align: right; padding: 7px 8px; border-bottom: 1px solid var(--line); color: var(--fg); }
.avc-tbl td:first-child { white-space: nowrap; }
.avc-tbl td.grp { color: var(--muted); }
.avc-tbl th:first-child, .avc-tbl td:first-child { text-align: left; }
.avc-tbl td.q { unicode-bidi: plaintext; text-align: start; max-width: 420px; white-space: normal; }
.avc-tbl tr.me td:first-child { font-weight: 600; color: var(--ac); }
.avc-tbl b.y { color: var(--ok); font-weight: 600; }
.avc-tbl b.n { color: var(--muted); font-weight: 400; }
.avc-who { display: none; font-style: normal; color: var(--muted); }
.av-status b { font-weight: 500; }
@media (max-width: 640px) { .avc-row { grid-template-columns: 1fr; } .avc-row .lb { grid-row: auto; } .avc-who { display: inline; } }
</style>
<div class="av" data-testid="ai-semrush-compare">
  <header class="av-top">
    <div>
      <h1 class="av-title">AI Visibility vs Semrush · {{ $client }}</h1>
      <p class="av-sub">Our weekly tracker, {{ $c['periodLabel'] }}{{ $runs ? ' (runs '.$runs.')' : '' }}, set against Semrush AI Visibility captured {{ $cap }}</p>
    </div>
    <span class="av-pill {{ $ready ? 'real' : 'warn' }}">{{ $ready ? 'Semrush '.$cap.' · tracker '.$c['periodLabel'] : 'Not enough data to compare' }}</span>
  </header>

  @if(! $ready)
    <div class="av-mod"><p class="av-note">
      @if(! $c['semrush']['available'])No Semrush capture is stored for {{ $client }}. Upload the Semrush AI Visibility exports in Data &amp; settings.@endif
      @if(! $c['tracker']['available'])The tracker has no answers in {{ $c['periodLabel'] }}. Pick a period that includes a Monday run.@endif
    </p></div>
  @else
  <section class="av-sec">
    <div class="av-shrow"><h2 class="av-sh">How each one measures</h2>{!! $eye('method') !!}</div>
    <div class="av-mod">
      <div class="av-status">
        <div class="hd"><span></span><span>Semrush</span><span>Our tracker</span></div>
        @foreach($c['method'] as [$k, $s, $t])<div><span><b>{{ $k }}</b></span><span><i class="avc-who">Semrush: </i>{{ $s }}</span><span><i class="avc-who">Our tracker: </i>{{ $t }}</span></div>@endforeach
      </div>
    </div>
  </section>

  <section class="av-sec">
    <div class="av-shrow"><h2 class="av-sh">Same question, same AI: do the results agree?</h2>{!! $eye('check') !!}</div>
    <div class="av-kpis">
      <div class="av-kpi"><p class="av-kl">Questions in both</p><p class="av-kv">{{ $int($ck['questions']) }}</p><p class="av-kn">of {{ $int($ck['semQuestions']) }} Semrush questions · {{ $int($ck['pairs']) }} question + AI pairs</p></div>
      <div class="av-kpi"><p class="av-kl">Semrush: named</p><p class="av-kv">{{ $int($ck['m']['n']) }}</p><p class="av-kn">pairs where Semrush saw {{ $client }} named</p></div>
      <div class="av-kpi"><p class="av-kl">Tracker agrees</p><p class="av-kv">{{ $ck['m']['n'] ? $pct($ck['m']['we'] / $ck['m']['n'], 0) : '—' }}</p><p class="av-kn">{{ $int($ck['m']['we']) }} of {{ $int($ck['m']['n']) }} also named {{ $client }}</p></div>
      <div class="av-kpi"><p class="av-kl">Semrush: linked</p><p class="av-kv">{{ $int($ck['c']['n']) }}</p><p class="av-kn">pairs where Semrush saw a link to {{ $client }}</p></div>
      <div class="av-kpi"><p class="av-kl">Tracker agrees</p><p class="av-kv">{{ $ck['c']['n'] ? $pct($ck['c']['we'] / $ck['c']['n'], 0) : '—' }}</p><p class="av-kn">{{ $int($ck['c']['we']) }} of {{ $int($ck['c']['n']) }} also linked</p></div>
    </div>
    @if($ck['pairs'])
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Agreement by AI</p><p class="av-ms">Pairs Semrush lists, and how many the tracker confirmed</p></div></div>
        <div class="av-tw"><table class="avc-tbl">
          <tr><th>AI</th><th>Pairs</th><th>Named: Semrush</th><th>Tracker too</th><th>Linked: Semrush</th><th>Tracker too</th></tr>
          @foreach($ck['byLlm'] as $r)<tr><td>{{ $r['label'] }}</td><td>{{ $r['pairs'] }}</td><td>{{ $r['m']['n'] }}</td><td>{{ $r['m']['we'] }}</td><td>{{ $r['c']['n'] }}</td><td>{{ $r['c']['we'] }}</td></tr>@endforeach
        </table></div>
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">What this means</p><p class="av-ms">Reading the agreement numbers</p></div></div>
        <p class="av-note">Semrush captured these answers on {{ $cap }}; the tracker's latest answer to the same question on the same AI is from {{ collect($ck['rows'])->pluck('run_on')->unique()->implode(', ') }}. AI answers change between runs, so 100% agreement is not expected.</p>
        <p class="av-note">When the tracker confirms {{ $client }} in fewer answers than Semrush lists, Semrush's counts are the higher of the two. Only {{ $int($ck['questions']) }} of Semrush's {{ $int($ck['semQuestions']) }} questions are tracked, so this check covers part of the capture.</p>
      </div>
    </div>
    <details>
      <summary>All {{ $ck['pairs'] }} question + AI pairs</summary>
      <div class="av-tw" style="margin-top:12px"><table class="avc-tbl av-wide">
        <tr><th>Question</th><th>AI</th><th>Country</th><th>Semrush: named</th><th>Tracker: named</th><th>Semrush: linked</th><th>Tracker: linked</th></tr>
        @foreach($ck['rows'] as $r)<tr><td class="q">{{ $r['prompt'] }}</td><td>{{ $r['llm'] }}</td><td>{{ strtoupper($r['country']) }}</td><td>{!! $yn($r['sem']['m']) !!}</td><td>{!! $yn($r['we']['m']) !!}</td><td>{!! $yn($r['sem']['c']) !!}</td><td>{!! $yn($r['we']['c']) !!}</td></tr>@endforeach
      </table></div>
    </details>
    @else
    <p class="av-note">None of Semrush's questions for {{ $client }} were asked by the tracker on the same AI and country in {{ $c['periodLabel'] }}.</p>
    @endif
  </section>

  <section class="av-sec">
    <div class="av-shrow"><h2 class="av-sh">Share of voice</h2>{!! $eye('sov') !!}</div>
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Share of voice by brand</p><p class="av-ms">Mentions + citations, the {{ count($c['sov']) }} brands Semrush covers</p></div></div>
        {!! $legend !!}
        @php $mx = collect($c['sov'])->flatMap(fn ($r) => [$r['sem'], $r['trk']])->max(); @endphp
        <div class="avc-rows">@foreach($c['sov'] as $r){!! $pair($r['name'], $r['sem'], $r['trk'], $mx, $r['client']) !!}@endforeach</div>
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">The counts behind it</p><p class="av-ms">Semrush brand summary against tracker answers</p></div></div>
        <div class="av-tw"><table class="avc-tbl">
          <tr><th>Brand</th><th>Semrush mentions</th><th>Tracker</th><th>Semrush citations</th><th>Tracker</th><th>Semrush score</th></tr>
          @foreach($c['sov'] as $r)<tr class="{{ $r['client'] ? 'me' : '' }}"><td>{{ $r['name'] }}</td><td class="grp">{{ $int($r['semMen']) }}</td><td>{{ $int($r['trkMen']) }}</td><td class="grp">{{ $int($r['semCit']) }}</td><td>{{ $int($r['trkCit']) }}</td><td class="grp">{{ $int($r['semScore']) }}</td></tr>@endforeach
        </table></div>
        <p class="av-note">Tracker counts are answers naming or linking each brand in {{ $c['periodLabel'] }}. Semrush counts come from its own, smaller set of answers, so compare shares, not raw counts.</p>
      </div>
    </div>
  </section>

  <section class="av-sec">
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">{{ $client }} by AI</p><p class="av-ms">Each AI's share of the answers naming {{ $client }}</p></div>{!! $eye('llm') !!}</div>
        {!! $legend !!}
        @php $mx = collect($c['llm'])->flatMap(fn ($r) => [$r['sem'], $r['trk']])->filter()->max() ?: 1; @endphp
        <div class="avc-rows">@foreach($c['llm'] as $r){!! $pair($r['label'], $r['sem'], $r['trk'], $mx, false, $r['rate'] !== null ? '<small>named in '.$pct($r['rate']).' of '.$int($r['answers']).' answers</small>' : '') !!}@endforeach</div>
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">{{ $client }} by country asked from</p><p class="av-ms">Share of the answers naming {{ $client }}</p></div>{!! $eye('cty') !!}</div>
        {!! $legend !!}
        @php $mx = collect($c['countries'])->flatMap(fn ($r) => [$r[2], $r[3]])->max() ?: 1; @endphp
        <div class="avc-rows">@foreach($c['countries'] as $r){!! $pair($flag($r[0]).' '.$r[1], $r[2], $r[3], $mx) !!}@endforeach</div>
      </div>
    </div>
  </section>

  <section class="av-sec">
    <div class="av-shrow"><h2 class="av-sh">Topics</h2>{!! $eye('topics') !!}</div>
    <div class="av-g2">
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Semrush topics</p><p class="av-ms">Biggest topics by monthly searches · share of answers naming {{ $client }}</p></div></div>
        <div class="av-tw"><table class="avc-tbl">
          <tr><th>Topic</th><th>Searches / month</th><th>Visibility</th></tr>
          @foreach($c['topics']['sem'] as [$t, $v, $s])<tr><td class="q">{{ $t }}</td><td>{{ $int($v) }}</td><td>{{ $pct($s, 0) }}</td></tr>@endforeach
        </table></div>
      </div>
      <div class="av-mod">
        <div class="av-mh"><div><p class="av-mt">Tracker topics</p><p class="av-ms">Topic groups where {{ $client }} is named most · answers · share naming {{ $client }}</p></div></div>
        <div class="av-tw"><table class="avc-tbl">
          <tr><th>Topic</th><th>Answers</th><th>Named in</th></tr>
          @foreach($c['topics']['trk'] as [$t, $n, $s])<tr><td class="q">{{ $t }}</td><td>{{ $int($n) }}</td><td>{{ $pct($s, 0) }}</td></tr>@endforeach
        </table></div>
      </div>
    </div>
  </section>
  @endif
</div>
