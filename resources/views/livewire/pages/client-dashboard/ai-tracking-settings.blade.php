{{-- AI prompt tracking: brand spellings, assistants and the weekly prompt list --}}
@php $at = $aiTracking ?? null; @endphp
@if($at)
<div class="card p-5" data-testid="ai-tracking-settings">
    <div class="flex items-start justify-between gap-4 flex-wrap">
        <div class="max-w-2xl">
            <h3 class="text-base font-semibold tracking-tight text-white">AI prompt tracking</h3>
            <p class="text-xs text-gray-500 mt-1 leading-relaxed">Every Monday at 05:00 each active prompt is asked to the assistants below with live web search, the way a shopper would ask. Each answer is checked for the brand and the competitors from the Competitors tab: who is named, in what order, and whose site is cited. Up to {{ $at['limit'] }} active prompts per client.@if($at['lastRun']) Last run {{ $at['lastRun'] }}.@endif</p>
        </div>
        <button type="button" wire:click="seedAiPrompts" class="btn-secondary"><x-heroicon-o-arrow-down-tray class="w-4 h-4" />Add prompts from Semrush</button>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mt-4 max-w-3xl">
        <label class="block">
            <span class="micro-label">Brand website</span>
            <input type="text" wire:model="aiTrackDomain" placeholder="example.com" class="input-field mt-1.5">
        </label>
        <label class="block">
            <span class="micro-label">Other spellings of the brand (comma separated)</span>
            <input type="text" wire:model="aiTrackAliases" placeholder="e.g. Arabic name, short name" class="input-field mt-1.5" dir="auto">
        </label>
    </div>
    <div class="mt-4">
        <span class="micro-label">Assistants</span>
        <div style="display:flex;flex-wrap:wrap;gap:10px 22px;margin-top:6px">
            @foreach($at['engines'] as $k => $e)
                <label style="display:flex;align-items:center;gap:8px;font-size:14px;color:var(--ai-text)">
                    <input type="checkbox" wire:model="aiTrackEngines" value="{{ $k }}">
                    {{ $e['label'] }}@if($e['simulated'])<span style="font-size:12px;color:var(--ai-muted)">simulated, not counted in the headline numbers</span>@endif
                    <span style="font-size:12px;color:{{ $e['key'] ? 'var(--air-good)' : 'var(--ai-muted)' }}">{{ $e['key'] ? 'key set · '.$e['model'] : 'no API key yet' }}</span>
                </label>
            @endforeach
        </div>
    </div>
    <div style="display:flex;align-items:center;gap:12px;margin-top:14px">
        <button type="button" wire:click="saveAiTracking" class="btn-primary">Save tracking settings</button>
        @if($aiTrackSaved)<span class="text-xs text-emerald-400">{{ $aiTrackSaved }}</span>@endif
    </div>

    <form wire:submit="addAiPrompt" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-top:20px;padding-top:16px;border-top:1px solid var(--ai-border)">
        <label class="block" style="flex:1 1 320px">
            <span class="micro-label">Add a prompt</span>
            <input type="text" wire:model="aiNewPrompt" placeholder="What is the best Sidr honey to buy in Saudi Arabia?" class="input-field mt-1.5" dir="auto">
        </label>
        <label class="block" style="width:110px">
            <span class="micro-label">Country</span>
            <input type="text" wire:model="aiNewPromptCountry" maxlength="2" placeholder="SA" class="input-field mt-1.5">
        </label>
        <button type="submit" class="btn-secondary">Add</button>
    </form>
    @error('aiNewPrompt')<p class="text-xs text-red-400 mt-1">{{ $message }}</p>@enderror
    @error('aiNewPromptCountry')<p class="text-xs text-red-400 mt-1">Use a 2-letter country code.</p>@enderror

    @php $activeCount = $at['prompts']->where('active', true)->count(); @endphp
    <p class="text-xs text-gray-500" style="margin:14px 0 6px">{{ $activeCount }} active of {{ $at['prompts']->count() }} prompts{{ $activeCount > $at['limit'] ? ' · only the first '.$at['limit'].' by search volume are asked' : '' }}</p>
    @if($at['prompts']->isNotEmpty())
        <div style="max-height:420px;overflow:auto;border:1px solid var(--ai-border);border-radius:8px">
            <table class="data-table">
                <thead><tr><th>Prompt</th><th>Country</th><th>Volume</th><th></th></tr></thead>
                <tbody>
                @foreach($at['prompts'] as $p)
                    <tr wire:key="aitp-{{ $p->id }}" style="{{ $p->active ? '' : 'opacity:.5' }}">
                        <td class="wrap"><span dir="auto">{{ $p->prompt }}</span><br><span class="air-tag" dir="auto">{{ $p->topic ? $p->topic.' · ' : '' }}{{ $p->source === 'semrush' ? 'from Semrush' : (str_starts_with((string) $p->source, 'discovery') ? 'picked from real search and AI data' : (str_starts_with((string) $p->source, 'countries') ? 'top question, also asked from this country (volume is Saudi search)' : 'added manually')) }}{{ $p->active ? '' : ' · paused' }}</span></td>
                        <td>{{ $p->country ? strtoupper($p->country) : '—' }}</td>
                        <td>{{ $p->volume ? number_format($p->volume) : '—' }}</td>
                        <td style="white-space:nowrap;text-align:right">
                            <button type="button" wire:click="toggleAiPrompt({{ $p->id }})" class="btn-secondary" style="padding:4px 10px">{{ $p->active ? 'Pause' : 'Resume' }}</button>
                            <button type="button" wire:click="deleteAiPrompt({{ $p->id }})" wire:confirm="Delete this prompt and its history?" class="btn-secondary" style="padding:4px 10px">Delete</button>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="air-empty">No prompts yet. Add your own above or copy them from the latest Semrush prompts export.</div>
    @endif
</div>

{{-- Location check: did each AI really answer from the country the question was asked from? --}}
@php $pc = fn ($v) => $v === null ? '—' : round($v * 100).'%'; @endphp
<div class="card p-5 mt-4" data-testid="ai-location-check">
    <h3 class="text-base font-semibold tracking-tight text-white">Location check</h3>
    <p class="text-xs text-gray-500 mt-1 leading-relaxed max-w-3xl">For the questions asked from Saudi Arabia. "Country carried" is the share of answers whose request actually carried that country (stored per answer from 23 Nov 2026). The other columns are evidence in the answers themselves over the last 30 days: links to Saudi (.sa) sites, prices in riyals, and Saudi cities or shops named. A source with the country set but few local signs is answering mostly from general knowledge.</p>
    @if($at['location'])
        <div style="overflow:auto;margin-top:12px;border:1px solid var(--ai-border);border-radius:8px">
            <table class="data-table">
                <thead><tr><th>Source</th><th>How the country is set</th><th>Answers</th><th>Country carried</th><th>Cites .sa sites</th><th>Prices in riyals</th><th>Saudi places, shops</th></tr></thead>
                <tbody>
                @foreach($at['location'] as $l)
                    <tr><td>{{ $l['label'] }}</td><td class="wrap" style="max-width:320px">{{ $l['method'] }}</td><td>{{ number_format($l['answers']) }}</td><td>{{ $pc($l['set']) }}</td><td>{{ $pc($l['sites']) }}</td><td>{{ $pc($l['money']) }}</td><td>{{ $pc($l['places']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="air-empty">No answers from Saudi Arabia in the last 30 days.</div>
    @endif
</div>

{{-- Brand knowledge check: what each AI says when asked about a brand directly --}}
<div class="card p-5 mt-4" data-testid="ai-brand-check">
    <h3 class="text-base font-semibold tracking-tight text-white">Brand knowledge check</h3>
    <p class="text-xs text-gray-500 mt-1 leading-relaxed max-w-3xl">On the 1st of each month every AI is asked "what do you know about this brand?" (worded for the client's business: honey, real estate or cars) for the client and its 5 main competitors (the first 5 in the Competitors tab), in Arabic and English. ChatGPT, Gemini and Claude answer twice: from memory (web search off, only what they learned in training) and with web search. Perplexity and Google AI Mode always search. The facts in each answer are read into fields by the open model; compare them with the brand's real facts. Fields where the AIs disagree are flagged.</p>
    @forelse($at['brandChecks'] as $bc)
        <details @if($bc['client']) open @endif style="margin-top:14px;border:1px solid var(--ai-border);border-radius:8px;padding:10px 12px">
            <summary style="cursor:pointer;font-size:14px;color:var(--ai-text)"><strong>{{ $bc['brand'] }}</strong>@if($bc['client']) <span class="air-tag">client</span>@endif
                <span style="font-size:12px;color:var(--ai-muted)"> · {{ $bc['knows']['yes'] }} of {{ $bc['knows']['all'] }} answers clearly know the brand · {{ $bc['run_on'] }}</span>
                @foreach($bc['disagree'] as $f => $vals)<span style="font-size:12px;color:var(--air-warn, #EAB308)"> · AIs disagree on {{ $f }}: {{ implode(' / ', array_slice($vals, 0, 4)) }}</span>@endforeach
            </summary>
            <div style="overflow:auto;margin-top:10px">
                <table class="data-table">
                    <thead><tr><th>AI</th><th>Mode</th><th>Lang</th><th>Knows</th><th>Company</th><th>Origin</th><th>Founded</th><th>Products</th><th>Reputation</th><th>Concerns</th><th>Tone</th><th>Answer</th></tr></thead>
                    <tbody>
                    @foreach($bc['rows'] as $r)
                        @php $f = $r->facts ?? []; $list = fn ($k) => implode(', ', array_slice((array) ($f[$k] ?? []), 0, 4)) ?: '—'; @endphp
                        <tr wire:key="abc-{{ $r->id }}">
                            <td>{{ \App\Services\AiTracking\AiEngineClient::label($r->engine) }}</td>
                            <td>{{ $r->mode === 'memory' ? 'Memory' : 'Web'.($r->location && $r->location !== 'none' ? ' · '.strtoupper($r->location) : '') }}</td>
                            <td>{{ strtoupper($r->language) }}</td>
                            @if($r->status !== 'ok')
                                <td colspan="9" class="wrap" style="color:var(--ai-muted)">Failed: {{ \Illuminate\Support\Str::limit($r->error, 140) }}</td>
                            @else
                                <td>{{ $f['knows'] ?? '—' }}</td>
                                <td class="wrap">{{ $f['company'] ?? '—' }}</td>
                                <td>{{ $f['origin'] ?? '—' }}</td>
                                <td>{{ $f['founded'] ?? '—' }}</td>
                                <td class="wrap" style="max-width:220px">{{ $list('products') }}</td>
                                <td class="wrap" style="max-width:260px">{{ $f['reputation'] ?? '—' }}</td>
                                <td class="wrap" style="max-width:220px">{{ $list('complaints') }}</td>
                                <td>{{ $f['tone'] ?? '—' }}</td>
                                <td><details><summary style="cursor:pointer;font-size:12px">Read ({{ count($r->sources ?? []) }} links)</summary><div class="wrap" dir="auto" style="white-space:pre-wrap;max-width:520px;max-height:280px;overflow:auto;font-size:12px;margin-top:6px">{{ $r->answer }}</div></details></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @empty
        <div class="air-empty" style="margin-top:12px">No brand checks yet. They run on the 1st of each month, or now with <code>php artisan ai:brand-check</code>.</div>
    @endforelse
</div>
@endif
