{{-- Report styles, scoped to .av. Shared by the AI Visibility Report and the Semrush comparison page. --}}
<style>
.av {
  /* RB Benchmarks design system: brand red accent, warm grays, Geist, .card panels */
  --ac: #EF4444; --ac-soft: rgba(239,68,68,0.14); --heat: 239,68,68;
  --panel: linear-gradient(160deg, #1c2130 0%, #161b22 100%); --panel-flat: #161b22;
  --fg: #FFFFFF; --muted: #A8A8A4; --line: rgba(255,255,255,0.08); --line-top: rgba(255,255,255,0.13);
  --ok: #22C55E; --neg: #F97316; --warn: #EAB308; --grid: rgba(255,255,255,0.07); --bar: #555552;
  --s1: #EF4444; --s2: #FCA5A5; --s3: #D4D4D2; --s4: #8E8E8A; --s5: #555552; --s6: #B5ADA5;
  --o1: #D4D4D2; --o2: #A8A8A4; --o3: #787774; --o4: #555552;
  --m1: #EF4444; --m2: #FCA5A5; --m3: #B91C1C; --m4: #F472B6;
  --p1: #93C5FD; --p2: #60A5FA; --p3: #3B82F6; --p4: #1D4ED8; --p5: #A5B4FC; --p6: #818CF8; --p7: #5EEAD4; --p8: #14B8A6;
  --sans: 'Geist', 'Geist Sans', system-ui, -apple-system, sans-serif;
  --serif: var(--sans);
}
html[dir="rtl"] .av { --sans: 'IBM Plex Sans Arabic', 'Segoe UI', Tahoma, sans-serif; }
html[data-theme="light"] .av {
  --panel: #FFFFFF; --panel-flat: #FFFFFF; --fg: #111111; --muted: #787774; --line: #EAEAEA; --line-top: #EAEAEA;
  --ok: #16A34A; --neg: #EA580C; --warn: #D97706; --grid: #F1F1EF; --bar: #D4D4D2;
  --s1: #EF4444; --s2: #FCA5A5; --s3: #3F3F3C; --s4: #787774; --s5: #C4C4C0; --s6: #9C948C;
  --o1: #3F3F3C; --o2: #787774; --o3: #A8A8A4; --o4: #D4D4D2;
  --m1: #EF4444; --m2: #FCA5A5; --m3: #991B1B; --m4: #DB2777;
  --p1: #1E3A8A; --p2: #2563EB; --p3: #60A5FA; --p4: #93C5FD; --p5: #4338CA; --p6: #818CF8; --p7: #0F766E; --p8: #2DD4BF;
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
.av-mh select { margin-left: auto; font: inherit; font-size: 12px; padding: 4px 8px; border-radius: 8px; border: 1px solid var(--line); background: var(--panel-flat); color: var(--fg); max-width: 50%; }
@media (max-width: 480px) { .av-mh:has(select) { flex-wrap: wrap; } .av-mh:has(select) > div { flex: 1 1 0; } .av-mh select { order: 3; flex: 1 0 100%; max-width: 100%; margin-left: 0; } }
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
.av-br .fl.neu { background: var(--bar); }
.av-br .fl.neg { background: var(--neg); }
.av-br .tk.stk { display: flex; }
.av-br .vl.av-tri { white-space: nowrap; }
.av-tri b { font-weight: 600; }
.av-tri b.p { color: var(--ok); } .av-tri b.u { color: var(--muted); } .av-tri b.n { color: var(--neg); }
.av-br.me .vl.av-tri { color: var(--muted); }
@media (max-width: 640px) { .av-br.tri { grid-template-columns: 1fr; } .av-br.tri .vl { font-size: 12px; } }
.av-br .tk.stk .fl { border-radius: 0; }
.av-tone { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 12px; color: var(--muted); }
.av-tone span { display: inline-flex; align-items: center; gap: 6px; }
.av-tone i { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
.av-list { display: flex; flex-direction: column; gap: 8px; font-size: 13px; }
.av-li { display: grid; grid-template-columns: 26px 1fr auto auto; gap: 10px; align-items: center; border-bottom: 1px solid var(--line); padding-bottom: 8px; }
.av-li:last-child { border-bottom: 0; }
.av-li .fg { font-size: 18px; line-height: 1; display: inline-flex; align-items: center; }
.av-flag { width: 18px; height: 13.5px; border-radius: 2px; object-fit: cover; box-shadow: 0 0 0 1px rgba(127,127,127,.25); flex: none; }
.av-keys .av-flag { width: 15px; height: 11.25px; margin-right: 5px; vertical-align: -1px; }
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
.av-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); border: 1px solid var(--line); border-top-color: var(--line-top); border-radius: 12px; background: var(--panel); overflow: hidden; }
.av-kpi { padding: 14px 20px; border-right: 1px solid var(--line); border-bottom: 1px solid var(--line); display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.av-kpi:nth-child(4n) { border-right: 0; }
.av-kpi:nth-last-child(-n+4):nth-child(4n+1), .av-kpi:nth-last-child(-n+4):nth-child(4n+1) ~ .av-kpi { border-bottom: 0; }
@media (max-width: 700px) {
  .av-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .av-kpi:nth-child(4n) { border-right: 1px solid var(--line); }
  .av-kpi:nth-child(2n) { border-right: 0; }
  .av-kpi:nth-last-child(-n+4):nth-child(4n+1), .av-kpi:nth-last-child(-n+4):nth-child(4n+1) ~ .av-kpi { border-bottom: 1px solid var(--line); }
  .av-kpi:nth-last-child(-n+2):nth-child(2n+1), .av-kpi:nth-last-child(-n+2):nth-child(2n+1) ~ .av-kpi { border-bottom: 0; }
}
.av-kl { font-size: 10px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); margin: 0; }
.av-kv { font-size: 1.6rem; font-weight: 600; letter-spacing: -0.02em; font-variant-numeric: tabular-nums; margin: 0; line-height: 1.15; }
.av-kn { font-size: 11px; color: var(--muted); margin: 0; }
.av-ch-verdict { margin: 0; font-size: 14px; line-height: 1.5; }
.av-ch-verdict b { font-weight: 600; }
.av-ch { width: 100%; min-width: 560px; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums; }
.av-ch th { text-align: right; font-size: 11px; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); font-weight: 600; padding: 0 10px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
.av-ch th:first-child, .av-ch td:first-child { text-align: left; padding-left: 0; }
.av-ch td { text-align: right; padding: 9px 10px; border-bottom: 1px solid var(--line); white-space: nowrap; vertical-align: middle; }
.av-ch td:first-child { white-space: normal; }
.av-ch td small { display: block; font-size: 11px; color: var(--muted); margin-top: 1px; }
.av-ch td .v { display: inline-block; min-width: 64px; }
.av-ch td .mb { display: inline-block; width: 70px; height: 6px; margin-left: 8px; border-radius: 999px; background: var(--line); overflow: hidden; vertical-align: middle; }
.av-ch td .mb i { display: block; height: 100%; border-radius: 999px; background: var(--bar); }
.av-ch tr.ai td { font-weight: 600; color: var(--fg); }
.av-ch tr.ai td:first-child { box-shadow: inset 3px 0 0 var(--ac); padding-left: 10px; }
.av-ch tr.ai td .mb i { background: var(--ac); }
.av-ch tr.ai td small { font-weight: 400; }
.av-ch tr.site td { border-bottom: 0; border-top: 2px solid var(--line); color: var(--muted); font-weight: 600; }
@media (max-width: 640px) { .av-ch { min-width: 520px; font-size: 12px; } .av-ch td .mb { display: none; } .av-ch td .v { min-width: 0; } .av-ch td:first-child { min-width: 120px; } }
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
