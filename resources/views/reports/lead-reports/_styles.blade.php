{{-- Shared look for the lead reports (matches Lead Dashboard). --}}
<style>
  .lrp {
    --lrp-good: #10b981; --lrp-warn: #f59e0b; --lrp-bad: #ef4444; --lrp-info: #38bdf8; --lrp-violet: #9085e9; --lrp-blue: #3987e5;
    --lrp-muted-fill: rgba(148, 163, 184, .32);
  }
  .lrp * { letter-spacing: normal; }
  .lrp-panel { position: relative; border: 1px solid var(--fk-list-border); border-radius: 16px; background: var(--fk-list-panel); color: var(--fk-list-text); }
  .lrp-btn { display: inline-flex; align-items: center; gap: 6px; height: 40px; padding: 0 14px; border: 1px solid var(--fk-list-border-strong); border-radius: 10px; background: var(--fk-list-control); color: var(--fk-list-text) !important; font-size: 13px; font-weight: 500; white-space: nowrap; cursor: pointer; text-decoration: none !important; }
  .lrp-btn:hover { border-color: var(--fk-list-accent); }
  .lrp-btn .material-icons { font-size: 18px; }

  /* Filters */
  .lrp-filters { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; padding: 12px 16px; margin-bottom: 14px; }
  .lrp-field label { display: block; margin: 0 0 4px; font-size: 10.5px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--fk-list-muted); }
  .lrp-field .form-control { height: 38px !important; min-width: 150px; padding: 0 12px; border: 1px solid var(--fk-list-border-strong) !important; border-radius: 10px !important; background: var(--fk-list-control) !important; color: var(--fk-list-text) !important; font-size: 13px; color-scheme: dark; }
  .lrp-field.is-wide .form-control { min-width: 220px; }
  .lrp-chip-btn { height: 38px; padding: 0 12px; border: 1px solid var(--fk-list-border-strong); border-radius: 10px; background: var(--fk-list-control); color: var(--fk-list-text); font-size: 12.5px; font-weight: 600; cursor: pointer; }
  .lrp-chip-btn:hover, .lrp-chip-btn.is-active { border-color: var(--fk-list-accent); color: var(--fk-list-accent); }
  .lrp-apply { height: 38px; padding: 0 18px; border: 0; border-radius: 10px; background: linear-gradient(135deg, var(--fk-list-accent), var(--fk-list-accent-2)); color: var(--fk-list-primary-text); font-weight: 600; cursor: pointer; }
  .lrp-reset { height: 38px; display: inline-flex; align-items: center; padding: 0 12px; border-radius: 10px; color: var(--fk-list-muted) !important; font-size: 12.5px; text-decoration: none !important; }
  .lrp-reset:hover { color: var(--fk-list-accent) !important; }
  .lrp-range { margin-left: auto; font-size: 12.5px; color: var(--fk-list-muted); }

  /* KPI tiles */
  .lrp-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 14px; }
  .lrp-kpi { overflow: hidden; padding: 12px 16px; text-decoration: none !important; display: block; }
  .lrp-kpi::before { content: ''; position: absolute; inset: 0 0 auto 0; height: 3px; background: var(--kpi, var(--lrp-blue)); }
  a.lrp-kpi:hover { border-color: var(--kpi); }
  a.lrp-kpi.is-active { border-color: var(--kpi); box-shadow: 0 0 0 1px var(--kpi) inset; }
  .lrp-kpi small { display: block; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--fk-list-muted); }
  .lrp-kpi b { display: block; margin-top: 4px; font-size: 24px; font-weight: 700; color: var(--fk-list-heading); font-variant-numeric: tabular-nums; }
  .lrp-kpi span { font-size: 11.5px; color: var(--fk-list-muted); }

  /* Table */
  .lrp-table-wrap { overflow-x: auto; }
  .lrp-table { width: 100%; border-collapse: collapse; }
  .lrp-table th { position: sticky; top: 0; padding: 10px; font-size: 10.5px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--fk-list-muted); border-bottom: 1px solid var(--fk-list-border); text-align: left; white-space: nowrap; background: var(--fk-list-panel); }
  .lrp-table th.is-group { text-align: center; border-bottom: 1px solid var(--fk-list-border); color: var(--fk-list-accent); }
  .lrp-table td { padding: 10px; font-size: 13px; color: var(--fk-list-text); border-bottom: 1px solid var(--fk-list-border); white-space: nowrap; font-variant-numeric: tabular-nums; vertical-align: middle; }
  .lrp-table tbody tr:hover td { background: rgba(56, 189, 248, .04); }
  .lrp-table .is-num { text-align: right; }
  .lrp-table .is-sep { border-left: 1px solid var(--fk-list-border); }
  .lrp-sub { display: block; font-size: 11px; color: var(--fk-list-muted); }
  .lrp-name { display: flex; align-items: center; gap: 8px; }
  .lrp-name strong, .lrp-name a { font-weight: 600; color: var(--fk-list-heading) !important; }
  .lrp-avatar { flex: 0 0 30px; width: 30px; height: 30px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 10.5px; font-weight: 700; color: var(--fk-list-accent); background: var(--fk-list-control); border: 1px solid var(--fk-list-border-strong); }
  .lrp-tag { display: inline-block; padding: 2px 9px; border-radius: 12px; font-size: 11px; font-weight: 700; white-space: nowrap; }
  .lrp-tag.is-good { color: var(--lrp-good); background: rgba(16, 185, 129, .13); }
  .lrp-tag.is-warn { color: var(--lrp-warn); background: rgba(245, 158, 11, .14); }
  .lrp-tag.is-bad { color: var(--lrp-bad); background: rgba(239, 68, 68, .13); }
  .lrp-tag.is-info { color: var(--lrp-info); background: rgba(56, 189, 248, .13); }
  .lrp-tag.is-muted { color: #94a3b8; background: rgba(148, 163, 184, .14); }
  .lrp-bad { color: var(--lrp-bad) !important; font-weight: 700; }
  .lrp-good { color: var(--lrp-good) !important; }
  .lrp-dim { color: var(--fk-list-muted) !important; }
  .lrp-mini { display: inline-block; width: 54px; height: 6px; margin-right: 6px; border-radius: 3px; background: var(--lrp-muted-fill); vertical-align: middle; overflow: hidden; }
  .lrp-mini span { display: block; height: 100%; background: var(--lrp-good); }
  .lrp-score { display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 50%; font-size: 14px; font-weight: 800; border: 3px solid currentColor; }
  .lrp-empty { padding: 40px 16px; text-align: center; color: var(--fk-list-muted); }
  .lrp-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; font-size: 12.5px; color: var(--fk-list-muted); border-top: 1px solid var(--fk-list-border); }
  .lrp-pager { display: flex; gap: 6px; }
  .lrp-pager a, .lrp-pager span { display: inline-flex; align-items: center; justify-content: center; min-width: 34px; height: 34px; padding: 0 10px; border: 1px solid var(--fk-list-border-strong); border-radius: 10px; color: var(--fk-list-text) !important; text-decoration: none !important; }
  .lrp-pager span.is-current { background: linear-gradient(135deg, var(--fk-list-accent), var(--fk-list-accent-2)); color: var(--fk-list-primary-text) !important; border-color: transparent; }
  .lrp-pager span.is-disabled { opacity: .4; }
  .lrp-note { margin: 0 0 14px; padding: 10px 14px; border-radius: 12px; font-size: 12.5px; color: var(--fk-list-muted); background: rgba(56, 189, 248, .07); border: 1px solid rgba(56, 189, 248, .2); }
  .lrp-note b { color: var(--fk-list-heading); }
  @media (max-width: 575px) { .lrp-range { margin-left: 0; } .lrp-field .form-control { min-width: 0; width: 100%; } .lrp-field { flex: 1 1 140px; } }
</style>
