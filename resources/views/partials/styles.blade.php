:host { all: initial; }
.qbg {
    --bg: #0a0f1e; --panel: #0e1528; --card: #131c33; --card2: #0a1122;
    --line: rgba(148, 163, 184, .14); --text: #e8ecf5; --muted: #94a3b8; --dim: #64748b;
    --ok: #22c55e; --warn: #f59e0b; --fail: #ef4444;
    --mono: ui-monospace, SFMono-Regular, "Cascadia Code", Menlo, Consolas, "Liberation Mono", monospace;
    --sans: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    font-family: var(--sans); font-size: 14px; line-height: 1.45; color: var(--text);
    -webkit-font-smoothing: antialiased; text-align: left;
}
.qbg *, .qbg *::before, .qbg *::after { box-sizing: border-box; }
.qbg button { font: inherit; }

/* ---------- Floating badge ---------- */
.pill {
    --s: var(--ok);
    position: fixed; bottom: 18px; right: 18px; z-index: 2147483646;
    display: inline-flex; align-items: center; gap: 10px; height: 42px; padding: 0 14px 0 13px;
    border: 0; border-radius: 999px; cursor: pointer;
    background: #0e1528; color: var(--text); font-weight: 600; font-size: 13px; line-height: 1;
    box-shadow: 0 12px 32px rgba(2, 6, 23, .5), inset 0 0 0 1px var(--line);
    transition: transform .15s ease, box-shadow .15s ease;
}
.pill:hover { transform: translateY(-2px); }
.pill:focus-visible { outline: 2px solid #818cf8; outline-offset: 3px; }
.qbg[data-position="bottom-left"] .pill { right: auto; left: 18px; }
.pill--warn { --s: var(--warn); box-shadow: 0 12px 32px rgba(245, 158, 11, .25), inset 0 0 0 2px var(--warn); }
.pill--fail { --s: var(--fail); box-shadow: 0 12px 32px rgba(239, 68, 68, .4), inset 0 0 0 2px var(--fail); }
.pill-dot { width: 10px; height: 10px; border-radius: 50%; background: var(--s); flex: none; }
.pill--fail .pill-dot { animation: qbg-pulse 1.6s infinite; }
.pill-count { font-size: 16px; font-weight: 800; font-variant-numeric: tabular-nums; }
.pill-unit { color: var(--muted); font-weight: 500; }
.pill-meter { width: 46px; height: 6px; border-radius: 99px; background: rgba(148, 163, 184, .22); overflow: hidden; }
.pill-meter i { display: block; height: 100%; width: 0; border-radius: inherit; background: var(--s); }
.pill-issues { background: var(--fail); color: #fff; border-radius: 999px; padding: 5px 9px; font-size: 11px; font-weight: 800; letter-spacing: .02em; }
.pill-ok { color: var(--ok); font-weight: 800; }
@keyframes qbg-pulse {
    0% { box-shadow: 0 0 0 0 rgba(239, 68, 68, .75); }
    70% { box-shadow: 0 0 0 10px rgba(239, 68, 68, 0); }
    100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
}

/* ---------- Panel ---------- */
.panel {
    position: fixed; bottom: 72px; right: 18px; z-index: 2147483647;
    width: min(660px, calc(100vw - 36px)); max-height: min(80vh, 860px); overflow: auto; overscroll-behavior: contain;
    background: var(--bg); border-radius: 18px;
    box-shadow: 0 30px 90px rgba(2, 6, 23, .65), inset 0 0 0 1px var(--line);
    animation: qbg-in .18s ease-out;
}
.panel[hidden] { display: none; }
.qbg[data-position="bottom-left"] .panel { right: auto; left: 18px; }
@keyframes qbg-in { from { opacity: 0; transform: translateY(10px) scale(.985); } to { opacity: 1; transform: none; } }

/* ---------- Hero ---------- */
.hero { --s: var(--ok); padding: 18px 20px 18px; border-bottom: 1px solid var(--line); border-radius: 18px 18px 0 0;
    background: radial-gradient(130% 160% at 0% 0%, color-mix(in srgb, var(--s) 30%, transparent), transparent 58%), var(--panel); }
.hero--warn { --s: var(--warn); }
.hero--fail { --s: var(--fail); }
.hero-top { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; min-width: 0; }
.brand { display: inline-flex; align-items: center; gap: 8px; flex: none; color: var(--muted);
    font-size: 11px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
.brand-mark { display: grid; place-items: center; width: 22px; height: 22px; border-radius: 7px;
    background: linear-gradient(135deg, #6366f1, #22d3ee); color: #fff; font-size: 10px; font-weight: 900; letter-spacing: 0; }
.route { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    font-family: var(--mono); font-size: 12px; color: var(--text); background: rgba(148, 163, 184, .13); padding: 4px 8px; border-radius: 6px; }
.close { margin-left: auto; flex: none; display: grid; place-items: center; width: 30px; height: 30px; border: 0; border-radius: 9px;
    background: rgba(148, 163, 184, .12); color: var(--muted); font-size: 18px; line-height: 1; cursor: pointer; }
.close:hover { background: rgba(148, 163, 184, .24); color: #fff; }
.hero-main { display: flex; align-items: center; gap: 14px; }
.hero-icon { flex: none; display: grid; place-items: center; width: 48px; height: 48px; border-radius: 14px;
    background: color-mix(in srgb, var(--s) 18%, transparent); color: var(--s); font-size: 24px; font-weight: 900;
    box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--s) 50%, transparent); }
.hero-title { margin: 0; color: #fff; font-size: 23px; font-weight: 800; letter-spacing: -.015em; line-height: 1.15; }
.hero-sub { margin: 4px 0 0; color: var(--muted); font-size: 13px; }
.meter { margin-top: 16px; }
.meter-track { height: 9px; border-radius: 99px; background: rgba(148, 163, 184, .18); overflow: hidden; }
.meter-fill { height: 100%; width: 0; border-radius: inherit; transition: width .6s cubic-bezier(.2, .8, .2, 1);
    background: linear-gradient(90deg, var(--s), color-mix(in srgb, var(--s) 60%, #fff)); }
.meter-legend { display: flex; justify-content: space-between; gap: 12px; margin-top: 7px; font-size: 12px; color: var(--muted); font-variant-numeric: tabular-nums; }
.meter-legend strong { color: var(--s); font-weight: 700; }

/* ---------- Stat tiles ---------- */
.stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; padding: 16px 20px 6px; }
.stat { --s: var(--dim); padding: 12px 13px 11px; border-radius: 13px; background: var(--card); box-shadow: inset 0 0 0 1px var(--line); min-width: 0; }
.stat--ok { --s: var(--ok); }
.stat--warn { --s: var(--warn); box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--warn) 55%, transparent); }
.stat--fail { --s: var(--fail); background: color-mix(in srgb, var(--fail) 11%, var(--card));
    box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--fail) 60%, transparent); }
.stat--off { opacity: .5; }
.stat-label { font-size: 11px; font-weight: 800; letter-spacing: .07em; text-transform: uppercase; color: var(--muted); }
.stat-value { margin-top: 5px; color: #fff; font-size: 26px; font-weight: 800; line-height: 1; font-variant-numeric: tabular-nums;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.stat--fail .stat-value { color: #fecaca; }
.stat-limit { display: block; margin-top: 5px; color: var(--dim); font-size: 12px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.stat-state { margin-top: 7px; color: var(--s); font-size: 12px; font-weight: 800; min-height: 1em; }

/* ---------- Issues ---------- */
.section { padding: 14px 20px 4px; }
.section-title { margin: 0 0 10px; color: var(--muted); font-size: 11px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
.issue { --a: #fb7185; margin-bottom: 12px; border-radius: 14px; background: var(--card); overflow: hidden;
    box-shadow: inset 0 0 0 1px var(--line), inset 4px 0 0 var(--a); }
.issue--too_many_queries { --a: #fb923c; }
.issue--duplicate_queries { --a: #c084fc; }
.issue--n_plus_one { --a: #fb7185; }
.issue--slow_queries { --a: #facc15; }
.issue--table_scans { --a: #22d3ee; }
.issue-head { display: flex; align-items: flex-start; gap: 10px; padding: 14px 16px 10px 18px; }
.tag { flex: none; margin-top: 1px; padding: 4px 8px; border-radius: 6px; color: var(--a); background: color-mix(in srgb, var(--a) 17%, transparent);
    font-size: 11px; font-weight: 900; letter-spacing: .07em; white-space: nowrap; }
.issue-title { margin: 0; color: #fff; font-size: 15px; font-weight: 700; line-height: 1.35; }
.group { margin: 0 16px 10px 18px; padding: 11px 12px; border-radius: 11px; background: var(--card2); box-shadow: inset 0 0 0 1px var(--line); }
.group-head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 8px; }
.times { color: var(--a); font-size: 19px; font-weight: 900; font-variant-numeric: tabular-nums; line-height: 1; }
.origin { border: 0; cursor: pointer; padding: 4px 8px; border-radius: 6px; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    font-family: var(--mono); font-size: 12px; color: #c7d2fe; background: rgba(99, 102, 241, .17); }
.origin:hover { background: rgba(99, 102, 241, .3); }
.origin.copied::after { content: "  ✓ copied"; color: var(--ok); }
.chip { padding: 3px 8px; border-radius: 6px; color: var(--muted); background: rgba(148, 163, 184, .12); font-size: 12px; font-weight: 600; }
.sql { margin: 0; font-family: var(--mono); font-size: 12.5px; line-height: 1.6; color: #cbd5e1; white-space: pre-wrap; word-break: break-word; }
.kw { color: #93c5fd; font-weight: 700; }
.id { color: #fcd34d; }
.str { color: #86efac; }
.num { color: #fda4af; }
.ph { color: #f472b6; font-weight: 800; }
.values { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 9px; font-size: 12px; }
.values-label { margin-right: 2px; color: var(--muted); font-weight: 700; }
.value { padding: 2px 7px; border-radius: 5px; font-family: var(--mono); font-size: 12px; color: #e9d5ff; background: rgba(168, 85, 247, .16); }
.more { color: var(--muted); }
.values--hidden { color: var(--muted); }
.fix { display: flex; gap: 10px; margin: 4px 16px 14px 18px; padding: 10px 12px; border-radius: 11px; color: #d1fae5; font-size: 13px;
    background: rgba(34, 197, 94, .08); box-shadow: inset 0 0 0 1px rgba(34, 197, 94, .28); }
.fix strong { flex: none; padding-top: 2px; color: var(--ok); font-size: 11px; font-weight: 900; letter-spacing: .07em; text-transform: uppercase; }
.fix code { padding: 1px 6px; border-radius: 5px; background: rgba(34, 197, 94, .16); color: #bbf7d0; font-family: var(--mono); font-size: 12px; white-space: nowrap; }
.issue-note { margin: -2px 16px 10px 18px; color: #fed7aa; font-size: 13px; }
.groups-more { margin: -2px 18px 12px; color: var(--muted); font-size: 12px; }
.good { margin: 0 0 6px; padding: 14px 16px; border-radius: 13px; color: #d1fae5; font-size: 14px;
    background: rgba(34, 197, 94, .08); box-shadow: inset 0 0 0 1px rgba(34, 197, 94, .28); }

/* ---------- Query list ---------- */
.queries { margin: 10px 20px 4px; border-radius: 13px; background: var(--card); box-shadow: inset 0 0 0 1px var(--line); }
.queries > summary { display: flex; align-items: center; gap: 8px; padding: 13px 14px; cursor: pointer; list-style: none; font-size: 13px; font-weight: 700; }
.queries > summary::-webkit-details-marker { display: none; }
.queries > summary::before { content: "▸"; color: var(--muted); transition: transform .15s; }
.queries[open] > summary::before { transform: rotate(90deg); }
.badge-count { padding: 2px 8px; border-radius: 99px; background: rgba(148, 163, 184, .16); font-size: 12px; }
.summary-hint { margin-left: auto; color: var(--dim); font-size: 12px; font-weight: 500; }
.qlist { list-style: none; margin: 0; padding: 0 8px 8px; }
.q { display: grid; grid-template-columns: 30px minmax(0, 1fr) 86px; gap: 10px; align-items: start; padding: 9px 6px; border-top: 1px solid var(--line); }
.q:hover { background: rgba(148, 163, 184, .06); }
.q-n { padding-top: 1px; color: var(--dim); font-size: 12px; text-align: right; font-variant-numeric: tabular-nums; }
.q--flagged .q-n { color: var(--text); font-weight: 700; }
.q-sql { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-family: var(--mono); font-size: 12px; color: #cbd5e1; }
.q-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 5px; }
.flag { --f: var(--muted); padding: 2px 6px; border-radius: 4px; color: var(--f); background: color-mix(in srgb, var(--f) 17%, transparent);
    font-size: 10px; font-weight: 900; letter-spacing: .07em; }
.flag--dup { --f: #c084fc; }
.flag--n1 { --f: #fb7185; }
.flag--slow { --f: #facc15; }
.flag--scan { --f: #22d3ee; }
.q-origin { color: var(--dim); font-family: var(--mono); font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
.q-time { color: var(--muted); font-size: 12px; text-align: right; font-variant-numeric: tabular-nums; }
.q-bar { display: block; height: 4px; width: 0; margin: 6px 0 0 auto; border-radius: 99px; background: #6366f1; }
.q--slow .q-bar { background: var(--warn); }
.list-more { padding: 8px 12px 4px; color: var(--dim); font-size: 12px; }

/* ---------- Footer ---------- */
.foot { display: flex; flex-wrap: wrap; gap: 6px 16px; padding: 14px 20px 18px; color: var(--dim); font-size: 12px; }
.foot kbd { padding: 1px 6px; border-radius: 4px; background: rgba(148, 163, 184, .14); color: var(--muted); font-family: var(--mono); font-size: 11px; }

/* ---------- Full-page error ---------- */
.page { min-height: 100vh; margin: 0; padding: 40px 16px; background: radial-gradient(1100px 600px at 10% -10%, rgba(239, 68, 68, .2), transparent), #060a15; }
.page .panel { position: static; width: min(900px, 100%); max-height: none; margin: 0 auto; overflow: visible; animation: none; }
.page-note { width: min(900px, 100%); margin: 0 auto 14px; color: var(--muted); font-size: 13px; }
.page-note strong { color: #fecaca; }

@media (max-width: 560px) {
    .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 14px 14px 4px; }
    .section, .foot { padding-left: 14px; padding-right: 14px; }
    .queries { margin-left: 14px; margin-right: 14px; }
    .hero { padding: 16px 14px; }
    .q { grid-template-columns: 24px minmax(0, 1fr) 70px; }
    .pill-meter, .pill-unit { display: none; }
    /* Wrap long paths instead of cutting them, so the line number stays visible. */
    .origin, .q-origin { white-space: normal; word-break: break-all; text-align: left; }
}
@media (prefers-reduced-motion: reduce) {
    .panel, .pill--fail .pill-dot, .meter-fill, .pill { animation: none; transition: none; }
}
