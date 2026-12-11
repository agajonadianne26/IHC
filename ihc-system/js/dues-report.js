/*
 * Dues & Performance — shared by the admin Reports page and the clerk
 * Reports page. Data: php/api_admin.php?action=dues, which runs the same
 * ihc_schedule() as every ledger, so a posted payment removes its row on the
 * next refresh.
 *
 *   IHCDues.mount(containerEl, { apiBase, officerId?: string, showClerks?: bool })
 *     officerId  → clerk view: locked to that officer, no clerk column/filter
 *     showClerks → admin view: clerk filter + per-clerk performance table
 *   returns { refresh() }
 *
 * "Include overdue from earlier" folds the older unpaid installments into the
 * cards (server-side: Due / Still unpaid / Collection rate) and the list.
 * Every filter (period, clerk, property phase, payment performance, search)
 * is applied by the server, so the cards, the account counts and the list
 * always describe the same set of accounts.
 */
(function () {
  'use strict';

  const CSS = `
  .dues-bar input[type="month"] { display:none !important; }
  .dues-kpi:not([data-card]) { transition:transform .2s ease, box-shadow .2s ease; }
.dues-kpi:not([data-card]):hover { transform:translateY(-4px) !important; box-shadow:0 12px 28px rgba(0,0,0,.45) !important; }
  .dues-wrap { display:flex; flex-direction:column; gap:16px; }
  .dues-top { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; }
  .dues-bar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
  .dues-seg { display:inline-flex; border:1px solid #e2e8f0; border-radius:10px; overflow:hidden; background:#fff; }
  .dues-seg[hidden] { display:none !important; }
  .dues-seg button { border:0; background:#fff; padding:0 16px; height:36px; font:inherit; font-size:12.5px; font-weight:600; cursor:pointer; color:#475569; }
  .dues-seg button + button { border-left:1px solid #e2e8f0; }
  .dues-seg button.on { background:#0f172a; color:#fff; }
  .dues-bar input, .dues-bar select { height:36px; border:1px solid #e2e8f0; border-radius:8px; padding:0 10px; font:inherit; font-size:12.5px; background:#fff; color:#0f172a; }
  .dues-bar label.chk { display:inline-flex; gap:7px; align-items:center; height:36px; padding:0 12px; border:1px solid #e2e8f0; border-radius:8px; font-size:12.5px; font-weight:600; color:#334155; cursor:pointer; background:#fff; user-select:none; }
  .dues-bar label.chk.on { border-color:#f43f5e; background:#fff1f2; color:#9f1239; }
  .dues-bar .grow { flex:1; min-width:200px; }
  .dues-btn { height:36px; padding:0 14px; border:1px solid #e2e8f0; border-radius:8px; background:#fff; font:inherit; font-size:12.5px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px; color:#0f172a; }
  .dues-btn:hover { background:#f8fafc; }
  .dues-btn.primary { background:#10b981; border-color:#10b981; color:#fff; }
  .dues-btn.primary:hover { background:#059669; }
    .dues-btn { box-shadow:0 1px 2px rgba(15,23,42,.06); transition:all .18s ease; }
  .dues-btn:hover { border-color:#cbd5e1; transform:translateY(-1px); box-shadow:0 4px 10px rgba(15,23,42,.08); }
  .dues-btn:active { transform:translateY(0); box-shadow:none; }
  .dues-btn.primary { box-shadow:0 2px 6px rgba(16,185,129,.3); }
  .dues-btn.primary:hover { box-shadow:0 4px 12px rgba(16,185,129,.4); }
  .dues-seg button { transition:background .18s ease, color .18s ease; }
  .dues-seg button:not(.on):hover { background:#f1f5f9; color:#0f172a; }
  .dues-month { display:inline-flex; align-items:center; gap:4px; }
  .dues-month .dues-btn { padding:0 10px; font-size:15px; }
  .dues-month select { height:36px; }
  .dues-btn.busy { opacity:.6; pointer-events:none; }
  .dues-updated { font-size:11.5px; color:#64748b; align-self:center; }
  .dues-range { display:inline-flex; align-items:center; height:36px; padding:0 12px; border-radius:8px; background:#f1f5f9; font-size:12.5px; color:#334155; font-weight:600; }
  .dues-kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px; }
  @media (max-width:1280px) { .dues-kpis { grid-template-columns:repeat(3,minmax(0,1fr)); } }
  @media (max-width:760px) { .dues-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); } }
  .dues-kpi { position:relative; border:1px solid #e2e8f0; border-radius:12px; padding:14px 14px 12px; background:#fff; overflow:hidden; display:flex; flex-direction:column; }
  .dues-kpi::before { content:''; position:absolute; left:0; top:0; right:0; height:3px; background:var(--k,#94a3b8); }
  .dues-kpi small { display:block; font-size:10.5px; color:#64748b; text-transform:uppercase; letter-spacing:.5px; font-weight:700; }
  .dues-kpi strong { display:block; font-size:19px; margin-top:6px; color:#0f172a; letter-spacing:-.3px; }
  .dues-kpi span { display:block; font-size:11.5px; color:#64748b; margin-top:3px; }
  .dues-kpi em { display:inline-block; font-style:normal; font-size:10px; font-weight:700; padding:1px 6px; border-radius:999px; background:#fff1f2; color:#9f1239; margin-left:4px; vertical-align:1px; }
  .dues-kpi .dues-kpi-count { align-self:flex-start; display:inline-flex; align-items:baseline; gap:5px; margin-top:9px; padding:3px 10px; border-radius:999px; background:#f8fafc; border:1px solid #e2e8f0; color:#64748b; font-size:11px; font-weight:600; }
  .dues-kpi .dues-kpi-count b { font-size:13px; font-weight:700; color:#334155; }
  .dues-kpi .meter { height:6px; border-radius:3px; background:#f1f5f9; overflow:hidden; margin-top:8px; }
  .dues-kpi .meter i { display:block; height:100%; background:var(--k); }
  .dues-note { font-size:11.5px; color:#9f1239; background:#fff1f2; border:1px solid #fecdd3; border-radius:8px; padding:7px 10px; }
  .dues-scope { font-size:11.5px; color:#475569; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:7px 10px; }
  .dues-scope b { color:#0f172a; }
  .dues-h { font-size:13px; font-weight:700; margin:0; color:#0f172a; }
  .dues-sec-head { display:flex; justify-content:space-between; align-items:baseline; gap:8px; flex-wrap:wrap; margin-bottom:8px; }
  .dues-sec-head span { font-size:11.5px; color:#64748b; }
  .dues-table { width:100%; border-collapse:collapse; font-size:12px; min-width:960px; }
  .dues-table th { text-align:left; font-size:10px; text-transform:uppercase; letter-spacing:.5px; color:#64748b; background:#f8fafc; padding:10px 12px; border-bottom:1px solid #e2e8f0; white-space:nowrap; position:sticky; top:0; }
  .dues-table td { padding:11px 12px; border-bottom:1px solid #f1f5f9; vertical-align:top; }
  .dues-table tbody tr:hover td { background:#f8fafc; }
  .dues-table td.num, .dues-table th.num { text-align:right; white-space:nowrap; }
  .dues-table tfoot td { font-weight:700; background:#f8fafc; border-top:1px solid #e2e8f0; }
  .dues-scroll { overflow-x:auto; border:1px solid #e2e8f0; border-radius:12px; background:#fff; }
  .dues-sub { display:block; font-size:10.5px; color:#94a3b8; margin-top:2px; }
  .dues-pill { display:inline-block; font-size:10.5px; font-weight:700; padding:2px 8px; border-radius:999px; white-space:nowrap; }
  .dues-pill.overdue, .dues-pill.Poor { background:#fff1f2; color:#9f1239; }
  .dues-pill.due-today, .dues-pill.Fair { background:#fffbeb; color:#92400e; }
  .dues-pill.upcoming { background:#eff6ff; color:#1e40af; }
  .dues-pill.Good { background:#ecfdf5; color:#065f46; }
  .dues-pill.New { background:#f1f5f9; color:#475569; }
  .dues-tag { display:inline-block; font-size:9.5px; font-weight:700; padding:1px 6px; border-radius:4px; background:#fff1f2; color:#9f1239; margin-top:3px; }
  .dues-empty { text-align:center; padding:26px; color:#94a3b8; }
  .dues-bar-rate { height:6px; border-radius:3px; background:#f1f5f9; overflow:hidden; margin-top:4px; min-width:80px; }
  .dues-bar-rate i { display:block; height:100%; background:#10b981; }
  .dues-pager { display:flex; justify-content:space-between; align-items:center; padding:10px 4px 0; font-size:12px; color:#64748b; flex-wrap:wrap; gap:8px; }
  .dues-pager button { min-width:32px; height:30px; padding:0 10px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; font:inherit; font-size:12px; font-weight:600; cursor:pointer; margin-left:4px; }
  .dues-pager button:disabled { opacity:.4; cursor:not-allowed; }
  @media (max-width: 720px) { .dues-bar .grow { min-width:100%; } }
  /* ---- "Still unpaid" card -> accounts modal ---- */
  .dues-kpi[data-card] { cursor:pointer; transition:transform .18s ease, box-shadow .18s ease, border-color .18s ease; }
  .dues-kpi[data-card]:hover { transform:translateY(-2px); border-color:#fcd34d; box-shadow:0 8px 20px rgba(15,23,42,.10); }
  .dues-kpi[data-card]:focus-visible { outline:2px solid #f59e0b; outline-offset:2px; }
  .dues-kpi .dues-kpi-more { align-self:flex-start; display:inline-flex; align-items:center; gap:3px; margin-top:auto; padding-top:8px; font-size:10.5px; font-weight:700; color:#0f172a; opacity:.68; transition:opacity .18s ease; }
  .dues-kpi[data-card]:hover .dues-kpi-more { opacity:1; }
  .dues-modal { position:fixed; inset:0; z-index:9999; display:none; }
  .dues-modal.open { display:block; }
  .dues-modal-backdrop { position:absolute; inset:0; background:rgba(15,23,42,.55); }
  .dues-modal-box { position:relative; margin:4vh auto; width:calc(100% - 40px); max-width:1040px; max-height:92vh; display:flex; flex-direction:column; background:#fff; border-radius:16px; box-shadow:0 24px 60px rgba(15,23,42,.35); overflow:hidden; }
  .dues-modal-head { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; padding:18px 20px 14px; border-bottom:1px solid #e2e8f0; }
  .dues-modal-head h3 { margin:0; font-size:15px; color:#0f172a; }
  .dues-modal-head p { margin:4px 0 0; font-size:12px; color:#64748b; }
  .dues-modal-x { flex-shrink:0; border:0; background:#f1f5f9; width:32px; height:32px; border-radius:8px; font-size:18px; line-height:1; cursor:pointer; color:#475569; }
  .dues-modal-x:hover { background:#e2e8f0; color:#0f172a; }
  .dues-modal-tools { display:flex; align-items:center; gap:10px; padding:12px 20px; flex-wrap:wrap; }
  .dues-modal-tools input { flex:1; min-width:190px; height:36px; border:1px solid #e2e8f0; border-radius:8px; padding:0 10px; font:inherit; font-size:12.5px; background:#fff; color:#0f172a; }
  .dues-modal-tools select { height:36px; max-width:220px; border:1px solid #e2e8f0; border-radius:8px; padding:0 10px; font:inherit; font-size:12.5px; background:#fff; color:#0f172a; }
  .dues-modal-tools .dues-btn { height:36px; }
  .dues-modal-tools span { font-size:12px; color:#64748b; white-space:nowrap; }
  .dues-modal-body { flex:1; overflow:auto; padding:0 20px; }
  .dues-modal .dues-table { min-width:720px; }
  .dues-modal .dues-table th[data-sort] { cursor:pointer; user-select:none; }
  .dues-modal .dues-table th[data-sort]:hover { color:#0f172a; }
  .dues-modal-foot { padding:12px 20px 16px; border-top:1px solid #e2e8f0; }
  .dues-modal-foot .dues-pager { padding:0; }
  .dues-modal-empty { text-align:center; padding:34px; color:#94a3b8; }
  @media (max-width:720px) { .dues-modal-box { width:calc(100% - 16px); margin:2vh auto; max-height:96vh; } }
  .dues-kpi-links { margin-top:10px; display:flex; gap:6px; flex-wrap:wrap; }
  .dues-kpi .dues-kpi-link { display:inline-block; margin:0; font-size:10px; font-weight:600; padding:3px 8px; border-radius:6px; text-decoration:none; transition:background .18s ease, border-color .18s ease; }
  .dues-kpi .dues-kpi-link:nth-child(1) { background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; }
  .dues-kpi .dues-kpi-link:nth-child(1):hover { background:#dbeafe; border-color:#93c5fd; }
  .dues-kpi .dues-kpi-link:nth-child(2) { background:#ecfdf5; color:#065f46; border:1px solid #a7f3d0; }
  .dues-kpi .dues-kpi-link:nth-child(2):hover { background:#d1fae5; border-color:#6ee7b7; }
  /* ---- Dark mode -------------------------------------------------------
     The admin dashboard sets html[data-theme="dark"] and repaints the dues
     host with inline styles, but the details modal lives on <body> outside
     that host. These rules use the dashboard's own theme tokens so the cards
     and the modal follow the toggle too (light values stay the default). */
  html[data-theme="dark"] .dues-seg,
  html[data-theme="dark"] .dues-bar input,
  html[data-theme="dark"] .dues-bar select,
  html[data-theme="dark"] .dues-bar label.chk,
  html[data-theme="dark"] .dues-btn,
  html[data-theme="dark"] .dues-range,
  html[data-theme="dark"] .dues-scroll,
  html[data-theme="dark"] .dues-pager button,
  html[data-theme="dark"] .dues-modal-tools input,
  html[data-theme="dark"] .dues-modal-tools select {
    background: var(--bg-input, #111a31) !important;
    color: var(--text-primary, #f5f0e1) !important;
    border-color: var(--border, #2d3858) !important;
  }
  html[data-theme="dark"] .dues-seg button { background:transparent !important; color:var(--text-secondary, #aab3c8) !important; }
  html[data-theme="dark"] .dues-seg button.on { background:var(--accent-blue, #d4af37) !important; color:#111 !important; }
  html[data-theme="dark"] .dues-seg button:not(.on):hover { background:var(--bg-main, #0f1a30) !important; color:var(--text-primary, #f5f0e1) !important; }
  html[data-theme="dark"] .dues-btn:not(.primary):hover,
  html[data-theme="dark"] .dues-pager button:hover { background:var(--bg-main, #0f1a30) !important; border-color:var(--border, #2d3858) !important; }
  html[data-theme="dark"] .dues-btn.primary { background:#10b981 !important; border-color:#10b981 !important; color:#fff !important; }
  html[data-theme="dark"] .dues-btn.primary:hover { background:#059669 !important; }
  html[data-theme="dark"] .dues-bar label.chk.on { background:rgba(244,63,94,.16) !important; border-color:rgba(244,63,94,.45) !important; color:#fda4af !important; }
  html[data-theme="dark"] .dues-btn:not(.primary),
  html[data-theme="dark"] .dues-pager button {
    background:var(--bg-input, #111a31) !important;
    color:var(--text-primary, #f5f0e1) !important;
    border-color:var(--border, #2d3858) !important;
  }
  html[data-theme="dark"] .dues-bar label.chk.on { background:rgba(244,63,94,.16); border-color:rgba(244,63,94,.45); color:#fda4af; }
  html[data-theme="dark"] .dues-updated,
  html[data-theme="dark"] .dues-sec-head span,
  html[data-theme="dark"] .dues-kpi small,
  html[data-theme="dark"] .dues-kpi span,
  html[data-theme="dark"] .dues-modal-head p,
  html[data-theme="dark"] .dues-modal-tools span,
  html[data-theme="dark"] .dues-pager,
  html[data-theme="dark"] .dues-sub,
  html[data-theme="dark"] .dues-empty,
  html[data-theme="dark"] .dues-modal-empty { color:var(--text-secondary, #aab3c8); }
  html[data-theme="dark"] .dues-range { background:var(--bg-input, #111a31); color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-kpi { background:var(--bg-card, #18213b); border-color:var(--border, #2d3858); }
  html[data-theme="dark"] .dues-kpi strong,
  html[data-theme="dark"] .dues-kpi .dues-kpi-more,
  html[data-theme="dark"] .dues-h,
  html[data-theme="dark"] .dues-scope b,
  html[data-theme="dark"] .dues-table th[data-sort]:hover { color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-kpi em { background:rgba(244,63,94,.16); color:#fda4af; }
  html[data-theme="dark"] .dues-kpi .dues-kpi-count { background:var(--bg-input, #111a31); border-color:var(--border, #2d3858); color:var(--text-secondary, #aab3c8); }
  html[data-theme="dark"] .dues-kpi .dues-kpi-count b { color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-kpi .meter { background:var(--border-light, #232d4a); }
  html[data-theme="dark"] .dues-kpi[data-card]:hover { border-color:var(--accent-blue, #d4af37); box-shadow:0 10px 24px rgba(0,0,0,.35); }
  html[data-theme="dark"] .dues-note { background:rgba(244,63,94,.12); border-color:rgba(244,63,94,.35); color:#fda4af; }
  html[data-theme="dark"] .dues-scope { background:var(--bg-input, #111a31); border-color:var(--border, #2d3858); color:var(--text-secondary, #aab3c8); }
  html[data-theme="dark"] .dues-table th { background:var(--bg-input, #111a31); color:var(--text-secondary, #aab3c8); border-bottom-color:var(--border, #2d3858); }
  html[data-theme="dark"] .dues-table td { border-bottom-color:var(--border-light, #232d4a); }
  html[data-theme="dark"] .dues-table tbody tr:hover td { background:rgba(148,163,184,.07); }
  html[data-theme="dark"] .dues-table tfoot td { background:rgba(148,163,184,.07); border-top-color:var(--border, #2d3858); color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-pill.overdue,
  html[data-theme="dark"] .dues-pill.Poor,
  html[data-theme="dark"] .dues-tag { background:rgba(244,63,94,.16); color:#fda4af; }
  html[data-theme="dark"] .dues-pill.due-today,
  html[data-theme="dark"] .dues-pill.Fair { background:rgba(245,158,11,.16); color:#fcd34d; }
  html[data-theme="dark"] .dues-pill.upcoming { background:rgba(59,130,246,.18); color:#93c5fd; }
  html[data-theme="dark"] .dues-pill.Good { background:rgba(16,185,129,.16); color:#6ee7b7; }
  html[data-theme="dark"] .dues-pill.New { background:var(--bg-input, #111a31); color:var(--text-secondary, #aab3c8); }
  html[data-theme="dark"] .dues-bar-rate { background:var(--border-light, #232d4a); }
  /* The modal is appended to <body>, outside the inline-repainted dues host. */
  html[data-theme="dark"] .dues-modal-box { background:var(--bg-card, #18213b); border:1px solid var(--border, #2d3858); color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-modal-head,
  html[data-theme="dark"] .dues-modal-foot { border-color:var(--border, #2d3858); }
  html[data-theme="dark"] .dues-modal-head h3 { color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-modal-x { background:var(--bg-input, #111a31); color:var(--text-secondary, #aab3c8); }
  html[data-theme="dark"] .dues-modal-x:hover { background:var(--bg-main, #0f1a30); color:var(--text-primary, #f5f0e1); }
  html[data-theme="dark"] .dues-modal .dues-table { background:transparent; }
    html[data-theme="dark"] .dues-kpi .dues-kpi-link:nth-child(1) { background:rgba(59,130,246,.16); color:#93c5fd; border-color:rgba(59,130,246,.45); }
  html[data-theme="dark"] .dues-kpi .dues-kpi-link:nth-child(1):hover { background:rgba(59,130,246,.28); }
  html[data-theme="dark"] .dues-kpi .dues-kpi-link:nth-child(2) { background:rgba(16,185,129,.16); color:#6ee7b7; border-color:rgba(16,185,129,.45); }
  html[data-theme="dark"] .dues-kpi .dues-kpi-link:nth-child(2):hover { background:rgba(16,185,129,.28); }
  
  
  `;
  

  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const php = (n) => '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const fmtDate = (d) => {
    if (!d) return '—';
    const [y, m, day] = d.split('-').map(Number);
    return new Date(y, m - 1, day).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  };
  const STATUS = { overdue: 'Overdue', 'due-today': 'Due today', upcoming: 'Upcoming' };
  const PER_PAGE = 25;
  // Every KPI card opens the accounts behind its money. `field` is the
  // account property that is summed; `total` is due + arrears.
  const CARD_DEFS = {
    accounts: { title: 'Total accounts by clerk', field: 'count', amountLabel: 'Accounts' },
    actualDue: { title: 'Actual due accounts', field: 'due', amountLabel: 'Due in period' },
    arrears: { title: 'Arrears accounts', field: 'arrears', amountLabel: 'Arrears' },
    totalDue: { title: 'Total due accounts', field: 'total', amountLabel: 'Total due' },
    collected: { title: 'Amount collected accounts', field: 'collected', amountLabel: 'Collected' },
    unpaid: { title: 'Still unpaid accounts', field: 'balance', amountLabel: 'Unpaid balance' },
    expected: { title: 'Projected Annual Collections accounts', field: 'expected', amountLabel: 'Projected Annual Collections' },
    floating: { title: 'Floating accounts', field: 'needsMonthly', amountLabel: 'Floating balance' }
  };
  const accountAmount = (a, field) => {
    if (!a) return 0;
    if (field === 'count') return 1;
    if (field === 'total') {
      return Number(a.total != null ? a.total : (Number(a.due) || 0) + (Number(a.arrears) || 0)) || 0;
    }
    return Number(a[field]) || 0;
  };
  // Property phases are stored as codes ("1", "2A") or as a building name.
  const phaseLabel = (v) => {
    const s = String(v == null ? '' : v);
    return /^[0-9]+[A-Z]?$/i.test(s) ? 'Phase ' + s : s;
  };

  // ---- CSV helpers (Excel-friendly: BOM, CRLF, numbers without ₱/commas,
  // phone numbers kept as text so the leading 0 survives) ----
  const csvCell = (v) => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
  const csvLine = (arr) => arr.map(csvCell).join(',');
  const money = (n) => (Number(n) || 0).toFixed(2);
  const asText = (v) => (v ? '="' + String(v).replace(/"/g, '') + '"' : '');
  function saveBlob(filename, blob) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 0);
  }

  // Reports are built as CSV lines, then saved as a real .xlsx (CSV cannot
  // carry column widths, so spreadsheets open it all squeezed). Falls back to
  // plain CSV if the SheetJS library cannot be loaded.
  const XLSX_SRC = 'https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js';
  let xlsxLoading = null;
  function loadXlsx() {
    if (window.XLSX) return Promise.resolve(window.XLSX);
    if (!xlsxLoading) {
      xlsxLoading = new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = XLSX_SRC;
        s.onload = () => (window.XLSX ? resolve(window.XLSX) : reject(new Error('XLSX missing')));
        s.onerror = () => { xlsxLoading = null; reject(new Error('XLSX load failed')); };
        document.head.appendChild(s);
      });
    }
    return xlsxLoading;
  }

  function parseCsvLine(line) {
    const out = [];
    let i = 0;
    const n = line.length;
    while (i <= n) {
      let v = '';
      if (line[i] === '"') {
        i++;
        while (i < n) {
          if (line[i] === '"') {
            if (line[i + 1] === '"') { v += '"'; i += 2; continue; }
            i++; break;
          }
          v += line[i++];
        }
        while (i < n && line[i] !== ',') i++;
      } else {
        const j = line.indexOf(',', i);
        const end = j === -1 ? n : j;
        v = line.slice(i, end);
        i = end;
      }
      out.push(v);
      i++; // skip comma
    }
    return out;
  }

  // CSV text value -> typed spreadsheet cell
  function toCell(v) {
    const t = /^="(.*)"$/.exec(v);
    if (t) return { t: 's', v: t[1] };                                   // forced text (phone)
    if (/^-?(0|[1-9]\d*)$/.test(v)) return { t: 'n', v: Number(v) };       // counts
    if (/^-?(0|[1-9]\d*)\.\d+$/.test(v)) return { t: 'n', v: Number(v), z: '#,##0.00' }; // money
    const p = /^(-?\d+(?:\.\d+)?)%$/.exec(v);
    if (p) return { t: 'n', v: Number(p[1]) / 100, z: '0.0%' };
    return { t: 's', v: v };
  }

  function cellWidth(c) {
    if (c.t === 'n') {
      if (c.z === '#,##0.00') return Math.abs(c.v).toFixed(2).length + Math.floor(String(Math.trunc(Math.abs(c.v))).length / 3) + 1;
      if (c.z === '0.0%') return 7;
      return String(c.v).length;
    }
    return String(c.v).length;
  }

  function buildSheet(XLSX, lines, name) {
    const rows = lines.map(l => parseCsvLine(l).map(toCell));
    const ws = {};
    const widths = [];
    let maxC = 0;
    rows.forEach((row, r) => {
      // Single-cell rows (titles like "CLIENTS DUE (90 …)") may spill into
      // the next columns, so they don't widen column A.
      const filled = row.filter(c => c.v !== '').length;
      row.forEach((c, ci) => {
        if (c.v === '') return;
        ws[XLSX.utils.encode_cell({ r, c: ci })] = c;
        maxC = Math.max(maxC, ci);
        if (filled > 1) widths[ci] = Math.max(widths[ci] || 0, cellWidth(c));
      });
    });
    ws['!ref'] = XLSX.utils.encode_range({ s: { r: 0, c: 0 }, e: { r: Math.max(rows.length - 1, 0), c: maxC } });
    ws['!cols'] = Array.from({ length: maxC + 1 }, (_, i) => ({ wch: Math.min(45, Math.max(8, (widths[i] || 8) + 2)) }));
    return ws;
  }

  function safeSheetName(name) {
    return String(name || 'Report').replace(/[:\\/?*\[\]]/g, ' ').trim().slice(0, 31) || 'Report';
  }

  function buildXlsx(XLSX, lines, name) {
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, buildSheet(XLSX, lines, name), safeSheetName(name));
    return XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
  }

  function buildWorkbook(XLSX, sheets) {
    const wb = XLSX.utils.book_new();
    (sheets || []).forEach(s => {
      XLSX.utils.book_append_sheet(wb, buildSheet(XLSX, s.lines || [], s.name), safeSheetName(s.name));
    });
    return XLSX.write(wb, { bookType: 'xlsx', type: 'array' });
  }

  function downloadCsv(filename, lines) {
    const base = filename.replace(/\.csv$/i, '');
    const csvFallback = () => saveBlob(base + '.csv',
      new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
    return loadXlsx().then(XLSX => {
      const sheet = /^(\w+)/.exec(base);
      const data = buildXlsx(XLSX, lines, sheet ? sheet[1].charAt(0).toUpperCase() + sheet[1].slice(1) : 'Report');
      saveBlob(base + '.xlsx', new Blob([data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    }).catch(csvFallback);
  }

  function downloadWorkbook(filename, sheets) {
    const base = filename.replace(/\.(xlsx|csv)$/i, '');
    const csvFallback = () => {
      (sheets || []).forEach((s, i) => {
        const suffix = sheets.length > 1 ? '-' + String(s.name || ('Sheet' + (i + 1))).replace(/[^A-Za-z0-9]+/g, '-') : '';
        saveBlob(base + suffix + '.csv', new Blob(['\uFEFF' + (s.lines || []).join('\r\n')], { type: 'text/csv;charset=utf-8' }));
      });
    };
    return loadXlsx().then(XLSX => {
      const data = buildWorkbook(XLSX, sheets);
      saveBlob(base + '.xlsx', new Blob([data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    }).catch(csvFallback);
  }

  function injectCss() {
    if (document.getElementById('ihc-dues-css')) return;
    const st = document.createElement('style');
    st.id = 'ihc-dues-css';
    st.textContent = CSS;
    document.head.appendChild(st);
  }

  // ---- Card details modal ---------------------------------------------
  // One modal for the whole page. Every KPI card (Actual due, Arrears,
  // Total due, Collected, Still unpaid, Projected Annual Collections, Floating accounts) opens it with
  // the accounts behind that card's money for the CURRENT filters. The
  // clerk dropdown filters those accounts, and Export Excel downloads the
  // list as a real .xlsx (CSV fallback).
  const MODAL_PAGE = 25;
  // Cards whose modal gets the This week / This month / This year filter
  // (Projected Annual Collections and Amount collected are excluded).
  const MODAL_PERIOD_CARDS = { actualDue: 1, arrears: 1, totalDue: 1, unpaid: 1, floating: 1 };
  let modalEl = null;
  let modalState = { q: '', clerk: '', page: 1, sort: { key: 'amount', dir: -1 }, period: '' };
  let modalData = {
    accounts: [], key: 'unpaid', field: 'balance', title: 'Still unpaid accounts',
    amountLabel: 'Unpaid balance', sub: '', scope: '', periodLabel: '', from: '', to: '', total: 0
  };

  function ensureModal() {
    if (modalEl) return modalEl;
    const m = document.createElement('div');
    m.id = 'ihc-dues-modal';
    m.className = 'dues-modal';
    m.setAttribute('role', 'dialog');
    m.setAttribute('aria-modal', 'true');
    m.innerHTML =
      '<div class="dues-modal-backdrop" data-close></div>' +
      '<div class="dues-modal-box">' +
        '<div class="dues-modal-head">' +
          '<div><h3 data-el="mTitle">Accounts</h3><p data-el="mSub"></p></div>' +
          '<button type="button" class="dues-modal-x" data-close aria-label="Close">&times;</button>' +
        '</div>' +
        '<div class="dues-modal-tools">' +
          '<div class="dues-seg" data-el="mPeriod" hidden>' +
            '<button type="button" data-mp="week">This week</button>' +
            '<button type="button" data-mp="month">This month</button>' +
            '<button type="button" data-mp="year">This year</button>' +
          '</div>' +
          '<input type="search" data-el="mSearch" placeholder="Search client, account no., Excel code, property or clerk">' +
          '<select data-el="mClerk" aria-label="Filter by clerk"><option value="">All clerks</option></select>' +
          '<span data-el="mCount"></span>' +
          '<button type="button" class="dues-btn primary" data-el="mExport">⭳ Export Excel</button>' +
        '</div>' +
        '<div class="dues-modal-body">' +
          '<table class="dues-table"><thead><tr>' +
            '<th data-sort="client">Client</th><th>Account / Property</th><th data-sort="clerk">Clerk</th>' +
            '<th class="num" data-sort="amount" data-el="mAmountHead">Amount</th>' +
          '</tr></thead><tbody data-el="mRows"></tbody></table>' +
          '<div class="dues-modal-empty" data-el="mEmpty" hidden>No account matches.</div>' +
        '</div>' +
        '<div class="dues-modal-foot"><div class="dues-pager" data-el="mPager"></div></div>' +
      '</div>';
    document.body.appendChild(m);
    m.addEventListener('click', (e) => {
      if (e.target.closest('[data-close]')) { closeModal(); return; }
      const go = e.target.closest('[data-go]');
      if (go && !go.disabled) { modalState.page = Number(go.dataset.go); renderModal(); return; }
      const th = e.target.closest('th[data-sort]');
      if (th) {
        const key = th.dataset.sort;
        modalState.sort = modalState.sort.key === key
          ? { key: key, dir: -modalState.sort.dir }
          : { key: key, dir: key === 'amount' ? -1 : 1 };
        modalState.page = 1;
        renderModal();
      }
    });
    const search = m.querySelector('[data-el="mSearch"]');
    search.addEventListener('input', () => {
      modalState.q = search.value.trim();
      modalState.page = 1;
      renderModal();
    });
    const clerk = m.querySelector('[data-el="mClerk"]');
    clerk.addEventListener('change', () => {
      modalState.clerk = clerk.value;
      modalState.page = 1;
      renderModal();
    });
    const periodSeg = m.querySelector('[data-el="mPeriod"]');
    if (periodSeg) {
      periodSeg.addEventListener('click', (e) => {
        const b = e.target.closest('button[data-mp]');
        if (!b) return;
        const p = b.dataset.mp;
        modalState.period = modalState.period === p ? '' : p;
        periodSeg.querySelectorAll('button[data-mp]').forEach(x => {
          x.classList.toggle('on', x.dataset.mp === modalState.period);
        });
        modalState.page = 1;
        renderModal();
      });
    }
    m.querySelector('[data-el="mExport"]').addEventListener('click', exportModal);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && m.classList.contains('open')) closeModal();
    });
    modalEl = m;
    return m;
  }

  function closeModal() {
    if (!modalEl) return;
    modalEl.classList.remove('open');
    document.body.style.overflow = '';
  }

  // Date range for the modal's This week / This month / This year filter.
  // Anchored to the REPORT's own period, never to today's date: on a
  // November report "This month" means November, so the buttons can neither
  // drag December dates into other months nor hide the report's accounts
  // behind the current week. Week = Monday–Sunday; month = calendar month;
  // year = Jan 1–Dec 31. The result is clamped to the report period.
  function modalPeriodRange(period) {
    const ymd = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const parse = (s) => {
      const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(s || ''));
      return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : null;
    };
    const from = parse(modalData.from);
    const to = parse(modalData.to);
    // Anchor: today when the report covers today, otherwise the period start.
    let anchor = new Date();
    if (from && to) {
      const t = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate());
      if (t < from || t > to) anchor = from;
    } else if (from) {
      anchor = from;
    }
    let range = null;
    if (period === 'week') {
      const mon = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate() - ((anchor.getDay() + 6) % 7));
      const sun = new Date(mon.getFullYear(), mon.getMonth(), mon.getDate() + 6);
      range = { from: ymd(mon), to: ymd(sun) };
    } else if (period === 'month') {
      range = {
        from: ymd(new Date(anchor.getFullYear(), anchor.getMonth(), 1)),
        to: ymd(new Date(anchor.getFullYear(), anchor.getMonth() + 1, 0))
      };
    } else if (period === 'year') {
      range = { from: anchor.getFullYear() + '-01-01', to: anchor.getFullYear() + '-12-31' };
    } else {
      return null;
    }
    // Never look outside the report's own period.
    if (from && range.from < ymd(from)) range.from = ymd(from);
    if (to && range.to > ymd(to)) range.to = ymd(to);
    if (range.from > range.to) return null;
    return range;
  }

  function openCardModal(key, d) {
    const def = CARD_DEFS[key] || CARD_DEFS.unpaid;
    const field = def.field;
    const source = key === 'accounts'
      ? (Array.isArray(d.allAccounts) ? d.allAccounts : [])
      : ((Array.isArray(d.accountDetails) && d.accountDetails.length)
        ? d.accountDetails
        : (d.accounts || []));
    const accounts = key === 'accounts'
      ? source
      : source.filter(a => accountAmount(a, field) > 0.009);
    const total = accounts.reduce((s, a) => s + accountAmount(a, field), 0);
    const pLabel = d.period ? fmtDate(d.period.from) + ' – ' + fmtDate(d.period.to) : '';
    const f = d.filters || {};
    const scope = [];
    if (f.phase) scope.push('phase: ' + (f.phase === '__none__' ? 'no phase' : phaseLabel(f.phase)));
    if (f.perf) scope.push('performance: ' + f.perf);
    if (f.q) scope.push('search: "' + f.q + '"');
    if (f.includeOverdue) scope.push('including overdue from earlier');
    const m = ensureModal();
    modalData = {
      key: key, field: field, accounts: accounts,
      title: def.title, amountLabel: def.amountLabel,
      sub: accounts.length + (accounts.length === 1 ? ' account' : ' accounts')
        + (field === 'count' ? '' : ' • ' + php(total)) + (pLabel ? ' • ' + pLabel : ''),
      scope: scope.join(' • '),
      periodLabel: pLabel,
      from: d.period ? d.period.from : '',
      to: d.period ? d.period.to : '',
      total: total
    };
    modalState.q = '';
    modalState.clerk = '';
    modalState.page = 1;
    modalState.sort = { key: field === 'count' ? 'clerk' : 'amount', dir: field === 'count' ? 1 : -1 };
    modalState.period = '';
    m.querySelector('[data-el="mTitle"]').textContent = def.title;
    m.querySelector('[data-el="mAmountHead"]').textContent = def.amountLabel;
    const search = m.querySelector('[data-el="mSearch"]');
    if (search) search.value = '';
    // Week/month/year filter: only on Actual due, Arrears, Total due,
    // Still unpaid and Floating accounts — not on Projected Annual Collections or Collected.
    const periodSeg = m.querySelector('[data-el="mPeriod"]');
    if (periodSeg) {
      periodSeg.hidden = !MODAL_PERIOD_CARDS[key];
      periodSeg.querySelectorAll('button[data-mp]').forEach(b => b.classList.remove('on'));
    }
    // All clerks in the current scope, plus any clerk that appears in the
    // account list (workbook months may belong to a clerk with no dues row).
    const clerkMap = {};
    (d.clerks || []).forEach(c => { clerkMap[c.officerId || '—'] = c.name || 'Unassigned'; });
    accounts.forEach(a => {
      const ck = a.officerId || '—';
      if (!(ck in clerkMap)) clerkMap[ck] = a.clerk || 'Unassigned';
    });
    const sel = m.querySelector('[data-el="mClerk"]');
    sel.innerHTML = ['<option value="">All clerks</option>'].concat(
      Object.keys(clerkMap)
        .sort((x, y) => String(clerkMap[x]).localeCompare(String(clerkMap[y])))
        .map(ck => '<option value="' + esc(ck) + '">' + esc(clerkMap[ck]) + '</option>')
    ).join('');
    sel.value = '';
    renderModal();
    m.classList.add('open');
    document.body.style.overflow = 'hidden';
    if (search) search.focus();
  }

  function modalFiltered() {
    const q = modalState.q.toLowerCase();
    const clerk = modalState.clerk;
    const field = modalData.field;
    let list = (modalData.accounts || []).filter(a => {
      if (clerk && (a.officerId || '—') !== clerk) return false;
      if (modalState.period) {
        // Filter by oldest unpaid due date; accounts with no date are hidden.
        const range = modalPeriodRange(modalState.period);
        const od = a.oldestDue ? String(a.oldestDue) : '';
        if (!range || !od || od < range.from || od > range.to) return false;
      }
      if (!q) return true;
      return [a.client, a.accountCode, a.legacyCode, a.property, a.clerk, a.phase]
        .some(v => String(v || '').toLowerCase().includes(q));
    });
    const key = modalState.sort.key;
    const dir = modalState.sort.dir;
    list = list.slice().sort((x, y) => {
      if (key === 'client') return dir * String(x.client || '').localeCompare(String(y.client || ''));
      if (key === 'clerk') return dir * String(x.clerk || '').localeCompare(String(y.clerk || ''));
      return dir * (accountAmount(x, field) - accountAmount(y, field));
    });
    const total = list.reduce((s, a) => s + accountAmount(a, field), 0);
    return { list: list, total: total };
  }

  function renderModal() {
    const m = modalEl;
    if (!m) return;
    const filtered = modalFiltered();
    const list = filtered.list;
    const total = filtered.total;
    const pages = Math.max(1, Math.ceil(list.length / MODAL_PAGE));
    if (modalState.page > pages) modalState.page = pages;
    if (modalState.page < 1) modalState.page = 1;
    const rows = list.slice((modalState.page - 1) * MODAL_PAGE, modalState.page * MODAL_PAGE);

    m.querySelector('[data-el="mSub"]').textContent = modalData.sub + (modalData.scope ? ' • ' + modalData.scope : '');
    m.querySelector('[data-el="mCount"]').textContent = list.length + ' account(s)'
      + (modalData.field === 'count' ? '' : ' • ' + php(total));
    const empty = m.querySelector('[data-el="mEmpty"]');
    empty.hidden = list.length > 0;
    m.querySelector('[data-el="mRows"]').innerHTML = rows.map(a => {
      const amount = accountAmount(a, modalData.field);
      const parts = [];
      if (Number(a.collected) > 0.009) parts.push('collected ' + php(a.collected));
      if (Number(a.balance) > 0.009) parts.push('unpaid ' + php(a.balance));
      if (Number(a.expected) > 0.009) parts.push('projected ' + php(a.expected));
      if (Number(a.needsMonthly) > 0.009) parts.push('floating ' + php(a.needsMonthly));
      return '<tr>' +
        '<td><strong>' + esc(a.client || '—') + '</strong>' +
          '<span class="dues-sub">' + esc(a.performance || '—') + (a.phase ? ' • ' + esc(phaseLabel(a.phase)) : '') + '</span>' +
          (a.lastPayment ? '<span class="dues-sub">last payment ' + fmtDate(a.lastPayment) + '</span>' : '') + '</td>' +
        '<td><strong>' + esc(a.accountCode || '—') + '</strong>' +
          (a.legacyCode ? '<span class="dues-sub">' + esc(a.legacyCode) + '</span>' : '') +
          '<span class="dues-sub">' + esc(a.property || '—') + '</span></td>' +
        '<td>' + esc(a.clerk || 'Unassigned') + '</td>' +
        '<td class="num"><strong>' + (modalData.field === 'count' ? '1' : php(amount)) + '</strong>' +
          '<span class="dues-sub">due ' + php(a.due || 0) + ' • arrears ' + php(a.arrears || 0) + '</span>' +
          (parts.length ? '<span class="dues-sub">' + esc(parts.join(' • ')) + '</span>' : '') +
          (a.oldestDue ? '<span class="dues-sub">oldest due ' + fmtDate(a.oldestDue) + '</span>' : '') + '</td>' +
      '</tr>';
    }).join('');
    m.querySelector('[data-el="mPager"]').innerHTML = list.length > MODAL_PAGE
      ? '<span>Showing ' + ((modalState.page - 1) * MODAL_PAGE + 1) + '–' + Math.min(list.length, modalState.page * MODAL_PAGE) + ' of ' + list.length + '</span><div>' +
        '<button type="button" data-go="' + (modalState.page - 1) + '"' + (modalState.page <= 1 ? ' disabled' : '') + '>‹ Prev</button>' +
        '<span style="margin:0 6px;">Page ' + modalState.page + ' of ' + pages + '</span>' +
        '<button type="button" data-go="' + (modalState.page + 1) + '"' + (modalState.page >= pages ? ' disabled' : '') + '>Next ›</button></div></div>'
      : (list.length ? '<span>Showing all ' + list.length + ' account(s)</span><div></div>' : '');
  }

  function exportModal() {
    if (!modalData.accounts) return;
    const filtered = modalFiltered();
    const list = filtered.list;
    const sel = modalEl && modalEl.querySelector('[data-el="mClerk"]');
    const clerkName = sel && sel.value
      ? ((sel.options[sel.selectedIndex] || {}).text || sel.value)
      : 'All clerks';
    const L = [];
    L.push(csvLine(['DUES & PERFORMANCE — ' + String(modalData.title || '').toUpperCase()]));
    L.push(csvLine(['Card', modalData.title]));
    L.push(csvLine(['Period', modalData.periodLabel]));
    if (modalData.scope) L.push(csvLine(['Scope', modalData.scope]));
    L.push(csvLine(['Clerk', clerkName]));
    if (modalState.period) {
      L.push(csvLine(['Oldest due in', modalState.period === 'week' ? 'this week' : modalState.period === 'month' ? 'this month' : 'this year']));
    }
    if (modalState.q) L.push(csvLine(['Search', modalState.q]));
    L.push(csvLine(['Generated', new Date().toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' })]));
    L.push('');
    const header = ['No.', 'Client', 'Account no.', 'Excel code', 'Property', 'Phase', 'Clerk', 'Performance',
      modalData.field === 'count' ? 'Accounts' : 'Due in period (PHP)', 'Arrears (PHP)', 'Total due (PHP)', 'Collected (PHP)', 'Unpaid balance (PHP)',
      'Projected Annual Collections (PHP)', 'Floating accounts (PHP)', 'Installments', 'Oldest due', 'Last payment'];
    L.push(csvLine(header));
    list.forEach((a, i) => L.push(csvLine([
      i + 1, a.client || '', a.accountCode || '', a.legacyCode || '', a.property || '',
      a.phase ? phaseLabel(a.phase) : '', a.clerk || 'Unassigned', a.performance || '',
      modalData.field === 'count' ? 1 : money(a.due || 0), money(a.arrears || 0),
      money(a.total != null ? a.total : (Number(a.due) || 0) + (Number(a.arrears) || 0)),
      money(a.collected || 0), money(a.balance || 0), money(a.expected || 0), money(a.needsMonthly || 0),
      a.installments || 0, a.oldestDue ? fmtDate(a.oldestDue) : '', a.lastPayment ? fmtDate(a.lastPayment) : ''
    ])));
    const col = { due: 8, arrears: 9, total: 10, collected: 11, balance: 12, expected: 13, needsMonthly: 14 }[modalData.field];
    const totalRow = new Array(header.length).fill('');
    totalRow[1] = 'TOTAL';
    if (col != null) totalRow[col] = money(filtered.total);
    else if (modalData.field === 'count') totalRow[8] = filtered.total;
    L.push(csvLine(totalRow));
    const tag = String(modalData.key || 'accounts');
    downloadCsv('dues_' + tag + '_' + (modalData.from || '') + '_to_' + (modalData.to || '') + '.csv', L);
  }

  function mount(root, opts) {
    injectCss();
    const o = Object.assign({ apiBase: '', officerId: '', showClerks: false }, opts || {});
    const yearOptions = () => {
      const y = new Date().getFullYear();
      let html = '';
      for (let n = y - 2; n <= y + 1; n++) html += '<option value="' + n + '"' + (n === y ? ' selected' : '') + '>' + n + '</option>';
      return html;
    };
    // The period select is the single source of truth for the report period:
    // "This week" / "This month" / a calendar year, plus an "Exact date"
    // option that appears only while the date input is set. The month input
    // chooses WHICH month "This month" means.
    const reportYearOptions = () => ['<option value="week">This week</option>', '<option value="month" selected>This month</option>']
      .concat([2024, 2025, 2026, 2027].map(year => '<option value="' + year + '">' + year + '</option>'))
      .join('');
    const thisMonth = () => { const n = new Date(); return n.getFullYear() + '-' + String(n.getMonth() + 1).padStart(2, '0'); };
    const monthRange = (ym) => {
      const [y, m] = ym.split('-').map(Number);
      const last = new Date(y, m, 0).getDate();
      return { from: ym + '-01', to: ym + '-' + String(last).padStart(2, '0') };
    };
    const shiftMonth = (ym, k) => {
      const [y, m] = ym.split('-').map(Number);
      const d = new Date(y, m - 1 + k, 1);
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
    };
    let reqSeq = 0;
    
const state = {
    period: 'month',
    month: thisMonth(),
    preDateOption: 'month',
    selectedDate: '',
    from: '',
    to: '',
    includeOverdue: false,
    officer: o.officerId || '',
    phase: '',
    perf: '',
    q: '',
    data: null,
    page: 1,
    allClerks: null
};
    root.innerHTML =
      '<div class="dues-wrap">' +
        '<div class="dues-top">' +
          '<div class="dues-bar">' +
            '<span class="dues-range" data-el="range">…</span>' +
            '<select data-el="reportYear" aria-label="Report period">' + reportYearOptions() + '</select>' +
          '</div>' +
          '<div class="dues-bar">' +
            '<span class="dues-updated" data-el="updated"></span>' +
            '<button type="button" class="dues-btn" data-el="refresh">↻ Refresh</button>' +
            '<button type="button" class="dues-btn primary" data-el="csv">⭳ Export Excel</button>' +
            '<select data-el="projYear" aria-label="Projection year">' + yearOptions() + '</select>' +
            '<button type="button" class="dues-btn primary" data-el="projExcel" title="Download the yearly projection compilation">⭳ Projection Excel</button>' +
          '</div>' +
        '</div>' +
        '<div class="dues-bar">' +
          '<input type="month" data-el="month" aria-label="Filter by month" title="Select month">' +
          '<input type="date" data-el="date" aria-label="Filter by date" title="Select exact date">' +
  (o.showClerks ? '<select data-el="officer" aria-label="Clerk"><option value="">All clerks</option></select>' : '') +
          '<select data-el="phase" aria-label="Property phase"><option value="">All phases</option></select>' +
          '<select data-el="perf" aria-label="Payment performance"><option value="">All performance</option><option value="Good">Good payers</option><option value="Fair">Fair</option><option value="Poor">Poor</option><option value="New">New (no history)</option></select>' +
          '<label class="chk" data-el="overdueLbl"><input type="checkbox" data-el="overdue"> Include overdue from earlier</label>' +
          '<input type="search" class="grow" data-el="q" placeholder="Search client, account no., Excel code or property">' +
        '</div>' +
        '<div class="dues-kpis" data-el="kpis"></div>' +
        '<div class="dues-note" data-el="note" hidden></div>' +
        '<div class="dues-scope" data-el="scope" hidden></div>' +
        (o.showClerks
          ? '<div style="display:flex; justify-content:flex-end; margin:2px 0 12px;">' +
              '<button type="button" class="dues-btn primary" data-el="clerksBtn">Collection Performance per Clerk</button>' +
            '</div>' +
            '<div class="dues-modal" data-el="clerksModal" role="dialog" aria-modal="true" aria-label="Collection Performance per Clerk">' +
              '<div class="dues-modal-backdrop" data-close></div>' +
              '<div class="dues-modal-box">' +
                '<div class="dues-modal-head">' +
                  '<div><h3>Collection Performance per Clerk</h3><p data-el="clerksSub"></p></div>' +
                  '<button type="button" class="dues-modal-x" data-close aria-label="Close">&times;</button>' +
                '</div>' +
                '<div class="dues-modal-body" style="padding-top:14px; padding-bottom:16px;">' +
                  '<div class="dues-scroll"><table class="dues-table" style="min-width:1080px;"><thead><tr><th>Clerk</th><th class="num">Accounts</th><th class="num">Actual due</th><th class="num">Arrears</th><th class="num">Total due</th><th class="num">Collected</th><th>Collection rate</th><th class="num">Still unpaid</th><th class="num">Projected Annual Collections</th><th class="num">Floating accounts</th></tr></thead><tbody data-el="clerks"></tbody></table></div>' +
                '</div>' +
              '</div>' +
            '</div>'
          : '') +
        '<div class="dues-modal" data-el="dueModal" role="dialog" aria-modal="true" aria-labelledby="dueModalTitle">' +
          '<div class="dues-modal-backdrop" data-close></div>' +
          '<div class="dues-modal-box">' +
            '<div class="dues-modal-head">' +
              '<div><h3 id="dueModalTitle" data-el="listTitle">Clients due</h3><p data-el="listSub"></p></div>' +
              '<button type="button" class="dues-modal-x" data-close aria-label="Close">&times;</button>' +
            '</div>' +
            '<div class="dues-modal-tools">' +
              '<div class="dues-seg" data-el="dueModalPeriod" role="group" aria-label="Filter due date">' +
                '<button type="button" data-due-period="week" aria-pressed="false">This week</button>' +
                '<button type="button" data-due-period="month" aria-pressed="false">This month</button>' +
                '<button type="button" data-due-period="year" aria-pressed="false">This year</button>' +
              '</div>' +
              '<input type="search" data-el="dueModalSearch" placeholder="Search client, account no., Excel code, property or clerk" aria-label="Search clients due">' +
              (o.showClerks ? '<select data-el="dueModalClerk" aria-label="Filter by clerk"><option value="">All clerks</option></select>' : '') +
              '<span data-el="dueModalCount"></span>' +
              '<button type="button" class="dues-btn primary" data-el="dueModalExport">⭳ Export Excel</button>' +
            '</div>' +
            '<div class="dues-modal-body"><div class="dues-scroll"><table class="dues-table"><thead><tr>' +
              '<th>Due date</th><th>Client</th><th>Property</th><th>Installment</th><th class="num">Amount due</th><th>Status</th><th>Payment performance</th>' +
              (o.showClerks ? '<th>Clerk</th>' : '') +
            '</tr></thead><tbody data-el="rows"></tbody><tfoot data-el="foot"></tfoot></table></div></div>' +
            '<div class="dues-modal-foot" data-el="pager"></div>' +
          '</div>' +
        '</div>' +
      '</div>';

    const $ = (n) => root.querySelector('[data-el="' + n + '"]');
    const cols = o.showClerks ? 8 : 7;
    const dueModalState = { q: '', clerk: '', period: '' };
    // The toolbar opens on the current month, so the picker and the period
    // select agree from the first paint.
    $('month').value = state.month;
    $('date').value = '';

    // ---- Period select helpers ----------------------------------------
    const fmtMonthLabel = (ym) => {
      const [y, m] = String(ym).split('-').map(Number);
      return new Date(y, m - 1, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
    };
    const fmtDateLabel = (d) => {
      const [y, m, dd] = String(d).split('-').map(Number);
      return new Date(y, m - 1, dd).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    };
    // Adds/updates a dynamic option (used for the exact-date choice) so the
    // select always describes the period actually being shown.
    const ensureOption = (value, label) => {
      const sel = $('reportYear');
      let opt = sel.querySelector('option[value="' + value + '"]');
      if (!opt) {
        opt = document.createElement('option');
        opt.value = value;
        sel.appendChild(opt);
      }
      opt.textContent = label;
      opt.disabled = false;
      sel.value = value;
      return opt;
    };
    const dropOption = (value) => {
      const opt = $('reportYear').querySelector('option[value="' + value + '"]');
      if (opt) opt.remove();
    };

       function filteredRows() {
      const d = state.data;
      if (!d) return [];
      // The server already applies every filter (period, clerk, phase,
      // performance, search), so the rows it sends are the rows of the
      // current filter state.
      return d.rows;
    }

    function dueModalPeriodRange() {
      if (!dueModalState.period || !state.data || !state.data.period) return null;
      const ymd = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
      const parse = (s) => {
        const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(s || ''));
        return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : null;
      };
      const from = parse(state.data.period.from);
      const to = parse(state.data.period.to);
      let anchor = new Date();
      if (from && to) {
        const today = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate());
        if (today < from || today > to) anchor = from;
      } else if (from) {
        anchor = from;
      }
      let range;
      if (dueModalState.period === 'week') {
        const monday = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate() - ((anchor.getDay() + 6) % 7));
        range = { from: ymd(monday), to: ymd(new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + 6)) };
      } else if (dueModalState.period === 'month') {
        range = {
          from: ymd(new Date(anchor.getFullYear(), anchor.getMonth(), 1)),
          to: ymd(new Date(anchor.getFullYear(), anchor.getMonth() + 1, 0))
        };
      } else {
        range = { from: anchor.getFullYear() + '-01-01', to: anchor.getFullYear() + '-12-31' };
      }
      if (from && range.from < ymd(from)) range.from = ymd(from);
      if (to && range.to > ymd(to)) range.to = ymd(to);
      return range.from <= range.to ? range : null;
    }

    function dueModalRows(rows) {
      const q = dueModalState.q.toLowerCase();
      const range = dueModalPeriodRange();
      return rows.filter((r) => {
        if (dueModalState.clerk && (r.clerk || 'Unassigned') !== dueModalState.clerk) return false;
        if (range && (!r.dueDate || r.dueDate < range.from || r.dueDate > range.to)) return false;
        if (!q) return true;
        return [r.client, r.accountCode, r.legacyCode, r.property, r.clerk, r.phone, r.email, r.installment]
          .some(v => String(v || '').toLowerCase().includes(q));
      });
    }

    function periodLabel() {
      const d = state.data;
      return d ? fmtDate(d.period.from) + ' – ' + fmtDate(d.period.to) : '';
    }

    function render() {
      const d = state.data;
      if (!d) return;
      $('range').textContent = periodLabel();
      const t = d.totals;
      const inc = !!t.includesOverdue;
      // Cards follow the collection workbook's header row:
      // Actual due + Arrears = Total due; Collected = cash received in the period.
      const rate = t.collectedRate == null ? null : t.collectedRate;
      // Accounts with an unpaid balance (server-side, follows every filter) and
      // the accounts listed in the table below (grows with "include overdue").
      const unpaidAccounts = Number(t.stillUnpaidCount || 0);
      const viewAccounts = Number(t.unpaidAccountCount || 0);
      const olderOnly = Math.max(0, unpaidAccounts - viewAccounts);
      const unpaidLabel = unpaidAccounts === 1 ? 'account with an unpaid balance' : 'accounts with an unpaid balance';
      const unpaidSub = viewAccounts + ' in the Clients due list'
        + (olderOnly > 0 ? ' • ' + olderOnly + ' owing only from earlier periods' : '');
      const all = filteredRows();
      const dueAccountCount = new Set(all.map(r => r.accountCode)).size;
      const dueTotal = all.reduce((s, r) => s + r.amountDue, 0);
      const visibleDueRows = dueModalRows(all);
      const visibleDueAccounts = new Set(visibleDueRows.map(r => r.accountCode)).size;
      const visibleDueTotal = visibleDueRows.reduce((s, r) => s + r.amountDue, 0);
      const dueModalClerk = $('dueModalClerk');
      if (dueModalClerk) {
        const clerks = Array.from(new Set(all.map(r => r.clerk || 'Unassigned')))
          .sort((a, b) => String(a).localeCompare(String(b)));
        dueModalClerk.innerHTML = ['<option value="">All clerks</option>'].concat(
          clerks.map(name => '<option value="' + esc(name) + '">' + esc(name) + '</option>')
        ).join('');
        if (dueModalState.clerk && !clerks.includes(dueModalState.clerk)) dueModalState.clerk = '';
        dueModalClerk.value = dueModalState.clerk;
      }
      $('dueModalPeriod').querySelectorAll('[data-due-period]').forEach((button) => {
        const selected = button.dataset.duePeriod === dueModalState.period;
        button.classList.toggle('on', selected);
        button.setAttribute('aria-pressed', String(selected));
      });
      $('dueModalCount').textContent = visibleDueAccounts + ' account(s) • ' + php(visibleDueTotal);
      $('kpis').innerHTML = [
  { k: '#3b82f6', label: 'Actual due', amount: php(t.actualDue || 0), sub: 'scheduled in this period', action: 'actualDue' },
  { k: '#f43f5e', label: 'Arrears', amount: php(t.arrears || 0), sub: 'unpaid as of ' + fmtDate(d.period.from), action: 'arrears' },
  { k: '#8b5cf6', label: 'Total due', amount: php(t.totalDue || 0), sub: 'actual due + arrears', action: 'totalDue' },
  { k: '#10b981', label: 'Amount collected', amount: php(t.collected || 0), sub: (rate == null ? '—' : rate + '%') + ' of total due • ' + (t.collectedCount || 0) + ' account(s)', meter: rate, action: 'collected' },
  { k: '#f59e0b', label: 'Still unpaid', amount: php(t.stillUnpaid || 0),
    count: unpaidAccounts, countLabel: unpaidLabel,
    sub: unpaidSub, action: 'unpaid' },
  { k: '#0ea5e9', label: 'Projected Annual Collections', amount: php(t.expectedAmount || 0), sub: (t.expectedCount || 0) + ' account(s) • annual projection', action: 'expected' },
  { k: '#64748b', label: 'Floating accounts', amount: php(t.needsMonthlyBalance || 0), sub: (t.needsMonthlyCount || 0) + ' account(s) • no monthly yet, not in dues', action: 'floating' },
    { k: '#14b8a6', label: 'Total accounts', amount: String(t.accountCount || 0), sub: o.showClerks ? (d.clerks.length + ' clerk(s) • click to view accounts by clerk') : 'accounts in this view', action: o.showClerks ? 'accounts' : '' },
    { k: '#f59e0b', label: 'Clients due', amount: all.length.toLocaleString('en-PH'), count: dueAccountCount, countLabel: 'account(s)', sub: 'unpaid installment(s) • total ' + php(dueTotal) + ' • ' + periodLabel(), action: 'clientsDue' },
].map(c =>
  '<div class="dues-kpi" style="--k:' + c.k + ';"' + (c.action ? ' data-card="' + c.action + '" role="button" tabindex="0" aria-label="Show the accounts behind ' + esc(c.label) + '"' : '') + '>' +
    '<small>' + esc(c.label) + (c.tag ? '<em>' + esc(c.tag) + '</em>' : '') + '</small>' +
    '<strong>' + esc(c.amount) + '</strong>' +
    (c.count != null
      ? '<span class="dues-kpi-count"><b>' + esc(c.count) + '</b> ' + esc(c.countLabel) + '</span>'
      : '') +
    '<span>' + esc(c.sub) + '</span>' +
    (c.meter != null ? '<div class="meter"><i style="width:' + Math.min(100, c.meter) + '%"></i></div>' : '') +
    (c.action ? '<span class="dues-kpi-more">View accounts ›</span>' : '') +
  '</div>'
).join('');

      $('note').hidden = !inc;
      if (inc) $('note').textContent = 'The list also shows unpaid installments from before ' + fmtDate(d.period.from) + ' (' + t.carriedCount + ' installment(s), ' + php(t.carriedAmount) + ' still unpaid today).';

      // Which accounts the cards (and their counts) cover right now.
      const f = d.filters || {};
      const scope = [];
      if (f.phase) scope.push('phase: ' + (f.phase === '__none__' ? 'no phase' : phaseLabel(f.phase)));
      if (f.perf) scope.push('payment performance: ' + f.perf);
      if (f.q) scope.push('search: "' + f.q + '"');
      if (f.unpaidOnly) scope.push('unpaid only (overdue)');
      $('scope').hidden = !scope.length;
      if (scope.length) $('scope').innerHTML = '<b>Scope:</b> ' + esc(scope.join(' • ')) + ' — the cards and the account count cover these accounts only.';

      // Property phase filter. The list comes from every account, so the
      // dropdown keeps all its options while a phase is selected.
      const phaseSel = $('phase');
      if (phaseSel) {
        phaseSel.innerHTML = ['<option value="">All phases</option>']
          .concat((d.phases || []).map(p => '<option value="' + esc(p) + '">' + esc(phaseLabel(p)) + '</option>'))
          .concat(['<option value="__none__">(no phase)</option>']).join('');
        phaseSel.value = state.phase || '';
      }

      if (o.showClerks) {
        const sel = $('officer');
        const keep = state.officer;
        sel.innerHTML = ['<option value="">All clerks</option>'].concat((state.allClerks || d.clerks).filter(c => c.officerId).map(c =>
          '<option value="' + esc(c.officerId) + '">' + esc(c.name) + '</option>')).join('');
        sel.value = keep;
        $('clerksSub').textContent = periodLabel();
        $('clerks').innerHTML = d.clerks.length ? d.clerks.map(c => {
          const r = c.collectedRate;
          return '<tr><td><strong>' + esc(c.name) + '</strong></td>' +
                      '<td class="num"><strong>' + (c.accountCount || 0) + '</strong></td>' +
            '<td class="num">' + php(c.actualDue || 0) + '</td>' +
            '<td class="num">' + php(c.arrears || 0) + '</td>' +
            '<td class="num"><strong>' + php(c.totalDue || 0) + '</strong></td>' +
            '<td class="num">' + php(c.collected || 0) + '<span class="dues-sub">' + (c.collectedCount || 0) + ' acct.</span></td>' +
            '<td>' + (r == null ? '—' : '<strong>' + r + '%</strong><div class="dues-bar-rate"><i style="width:' + Math.min(100, r) + '%"></i></div>') + '</td>' +
            '<td class="num">' + php(c.stillUnpaid || 0) + '<span class="dues-sub">' + (c.stillUnpaidCount || 0) + ' acct.</span></td>' +
            '<td class="num">' + php(c.expectedAmount || 0) + '<span class="dues-sub">' + (c.expectedCount || 0) + ' acct.</span></td>' +
            '<td class="num">' + php(c.needsMonthlyBalance || 0) + '<span class="dues-sub">' + (c.needsMonthlyCount || 0) + ' acct.</span></td></tr>';
        }).join('') + '<tr style="font-weight:700;"><td>TOTAL</td><td class="num">' + (t.accountCount || 0) + '</td><td class="num">' + php(t.actualDue || 0) + '</td><td class="num">' + php(t.arrears || 0) + '</td><td class="num">' + php(t.totalDue || 0) + '</td><td class="num">' + php(t.collected || 0) + '</td><td>' + (t.collectedRate == null ? '—' : t.collectedRate + '%') + '</td><td class="num">' + php(t.stillUnpaid || 0) + '</td><td class="num">' + php(t.expectedAmount || 0) + '</td><td class="num">' + php(t.needsMonthlyBalance || 0) + '</td></tr>' : '<tr><td colspan="10" class="dues-empty">No dues in this period.</td></tr>';
      }

      const pages = Math.max(1, Math.ceil(visibleDueRows.length / PER_PAGE));
      if (state.page > pages) state.page = pages;
      const rows = visibleDueRows.slice((state.page - 1) * PER_PAGE, state.page * PER_PAGE);
      $('listTitle').textContent = 'Clients due — '
        + all.length + ' unpaid installment(s) • ' + dueAccountCount + ' account(s)';
      $('listSub').textContent = (inc ? 'including overdue from earlier • ' : '') + (state.perf || state.q ? 'filtered • ' : '') + 'total ' + php(dueTotal);
      $('pager').innerHTML = visibleDueRows.length > PER_PAGE
        ? '<div class="dues-pager"><span>Showing ' + ((state.page - 1) * PER_PAGE + 1) + '–' + Math.min(visibleDueRows.length, state.page * PER_PAGE) + ' of ' + visibleDueRows.length + '</span><div>' +
          '<button type="button" data-go="' + (state.page - 1) + '"' + (state.page <= 1 ? ' disabled' : '') + '>‹ Prev</button>' +
          '<span style="margin:0 6px;">Page ' + state.page + ' of ' + pages + '</span>' +
          '<button type="button" data-go="' + (state.page + 1) + '"' + (state.page >= pages ? ' disabled' : '') + '>Next ›</button></div></div>'
        : '';
      $('foot').innerHTML = visibleDueRows.length
        ? '<tr><td colspan="4">Total (' + visibleDueRows.length + ' installment' + (visibleDueRows.length === 1 ? '' : 's') + (pages > 1 ? ', all pages' : '') + ')</td><td class="num">' + php(visibleDueTotal) + '</td><td colspan="' + (cols - 5) + '"></td></tr>'
        : '';
      $('rows').innerHTML = rows.length ? rows.map(r => {
        const p = r.performance;
        const perfDetail = p.onTimeRate == null ? 'No payment history yet' : p.onTimeRate + '% on time • ' + p.onTime + ' on time, ' + p.late + ' late, ' + p.missed + ' missed';
        const contact = [r.phone, r.email].filter(Boolean).join(' • ') || 'No contact details';
        return '<tr>' +
          '<td style="white-space:nowrap;"><strong>' + esc(fmtDate(r.dueDate)) + '</strong>' + (r.carried ? '<br><span class="dues-tag">from earlier</span>' : '') + '</td>' +
          '<td><strong>' + esc(r.client) + '</strong><span class="dues-sub">' + esc(r.accountCode) + (r.legacyCode ? ' • ' + esc(r.legacyCode) : '') + '</span><span class="dues-sub">' + esc(contact) + '</span></td>' +
          '<td style="max-width:260px;">' + esc(r.property || '—') + '</td>' +
          '<td style="white-space:nowrap;">' + esc(r.installment) + '</td>' +
          '<td class="num"><strong>' + php(r.amountDue) + '</strong>' + (r.partial ? '<span class="dues-sub">partial — of ' + php(r.fullAmount) + '</span>' : '') + '</td>' +
          '<td><span class="dues-pill ' + r.status + '">' + esc(STATUS[r.status] || r.status) + '</span>' + (r.daysOverdue ? '<span class="dues-sub">' + r.daysOverdue + ' day(s) late</span>' : '') + '</td>' +
          '<td><span class="dues-pill ' + esc(p.label) + '">' + esc(p.label) + '</span><span class="dues-sub">' + esc(perfDetail) + '</span></td>' +
          (o.showClerks ? '<td>' + esc(r.clerk) + '</td>' : '') +
          '</tr>';
      }).join('') : '<tr><td colspan="' + cols + '" class="dues-empty">No unpaid installments match these filters.</td></tr>';
    }

    async function refresh() {
      if (state.period === 'custom' && (!state.from || !state.to)) {
        $('rows').innerHTML = '<tr><td colspan="' + cols + '" class="dues-empty">Choose a From and To date.</td></tr>';
        $('range').textContent = 'Choose dates';
        return;
      }
      state.page = 1;
      const seq = ++reqSeq;   // ignore answers from older, slower requests
      const btn = $('refresh');
      btn.classList.add('busy');
      btn.textContent = '↻ Refreshing…';
      $('range').textContent = 'Loading…';
      // "Month" uses the chosen month (past months included) as a date range.
      const qs = new URLSearchParams({
    action: 'dues',
    period: state.period === 'month' ? 'custom' : state.period,
    includeOverdue: state.includeOverdue ? '1' : '0',
    _: String(Date.now())
});

if (state.selectedDate) {
    qs.set('from', state.selectedDate);
    qs.set('to', state.selectedDate);
} else if (state.period === 'custom') {
    qs.set('from', state.from);
    qs.set('to', state.to);
} else if (state.period === 'month') {
    const r = monthRange(state.month);
    qs.set('from', r.from);
    qs.set('to', r.to);
}

if (state.officer) qs.set('officerId', state.officer);
if (state.phase) qs.set('phase', state.phase);
if (state.perf) qs.set('perf', state.perf);
if (state.q) qs.set('q', state.q);
      try {
        const res = await fetch(o.apiBase + '/php/api_admin.php?' + qs.toString(), { cache: 'no-store' });
        const data = await res.json();
        if (seq !== reqSeq) return;
        if (!res.ok || !data.success) throw new Error(data.message || 'Could not load dues.');
        // Keep the full clerk list for the dropdown while filtered to one clerk.
        if (o.showClerks && !state.officer) state.allClerks = data.clerks;
        state.data = data;
        render();
        $('updated').textContent = 'Updated ' + new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit' });
      } catch (err) {
        if (seq !== reqSeq) return;
        $('range').textContent = '—';
        $('updated').textContent = '';
        $('rows').innerHTML = '<tr><td colspan="' + cols + '" class="dues-empty">' + esc(err.message) + '</td></tr>';
      } finally {
        if (seq === reqSeq) { btn.classList.remove('busy'); btn.textContent = '↻ Refresh'; }
      }
    }

    // A report-style CSV: title + filters, summary, per-clerk (admin), then
    // every client row (all pages, current filters) with a total line.
    function exportCsv(rowsOverride, modalFilters) {
      const d = state.data;
      if (!d) return;
      const t = d.totals;
      const inc = !!t.includesOverdue;
      const modalExport = Array.isArray(rowsOverride);
      const rows = modalExport ? rowsOverride : filteredRows();
      const clerkName = o.showClerks
        ? (state.officer ? ((state.allClerks || d.clerks).find(c => c.officerId === state.officer) || {}).name || state.officer : 'All clerks')
        : ((d.clerks[0] && d.clerks[0].name) || '');
      const now = new Date();
      const L = [];
      L.push(csvLine(['DUES & PERFORMANCE REPORT']));
      L.push(csvLine(['Period', periodLabel()]));
      L.push(csvLine(['Clerk', clerkName]));
      L.push(csvLine(['Overdue from earlier', inc ? 'Included' : 'Not included']));
      L.push(csvLine(['Filters', 'Performance: ' + (state.perf || 'All') + (state.phase ? '; Phase: ' + (state.phase === '__none__' ? 'no phase' : phaseLabel(state.phase)) : '') + (state.q ? '; Search: ' + state.q : '') + (modalFilters ? '; Clients due: ' + modalFilters : '')]));
      L.push(csvLine(['Generated', now.toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' })]));
      L.push('');
      if (!modalExport) {
        L.push(csvLine(['SUMMARY', 'Count', 'Amount (PHP)']));
        L.push(csvLine(['Actual due', '', money(t.actualDue || 0)]));
        L.push(csvLine(['Arrears (as of ' + d.period.from + ')', '', money(t.arrears || 0)]));
        L.push(csvLine(['Total due', '', money(t.totalDue || 0)]));
        L.push(csvLine(['Amount collected', t.collectedCount || 0, money(t.collected || 0)]));
        L.push(csvLine(['Still unpaid (accounts with an unpaid balance)', t.stillUnpaidCount || 0, money(t.stillUnpaid || 0)]));
        L.push(csvLine(['Still unpaid (accounts owing in this view)', t.unpaidAccountCount || 0, '']));
        L.push(csvLine(['Collection rate', '', t.collectedRate == null ? '' : t.collectedRate + '%']));
        L.push(csvLine(['Projected Annual Collections', t.expectedCount || 0, money(t.expectedAmount || 0)]));
        L.push(csvLine(['Floating accounts (no monthly yet)', t.needsMonthlyCount || 0, money(t.needsMonthlyBalance || 0)]));
        if (o.showClerks && d.clerks.length) {
          L.push('');
          L.push(csvLine(['PER CLERK', 'Actual due (PHP)', 'Arrears (PHP)', 'Total due (PHP)', 'Collected (PHP)', 'Collection rate', 'Still unpaid (PHP)', 'Still unpaid (acct.)', 'Projected Annual Collections (acct.)', 'Projected Annual Collections (PHP)', 'Floating accounts (acct.)', 'Floating accounts (PHP)']));
          d.clerks.forEach(c => L.push(csvLine([c.name, money(c.actualDue || 0), money(c.arrears || 0), money(c.totalDue || 0), money(c.collected || 0),
            c.collectedRate == null ? '' : c.collectedRate + '%', money(c.stillUnpaid || 0), c.stillUnpaidCount || 0, c.expectedCount || 0, money(c.expectedAmount || 0),
            c.needsMonthlyCount || 0, money(c.needsMonthlyBalance || 0)])));
        }
      }
      L.push('');
      L.push(csvLine(['CLIENTS DUE (' + rows.length + ' unpaid installment' + (rows.length === 1 ? '' : 's') + ')']));
      L.push(csvLine(['No.', 'Due date', 'Client', 'Account no.', 'Excel code', 'Contact no.', 'Email', 'Property', 'Installment', 'Amount due (PHP)', 'Full installment (PHP)',
        'Status', 'Days late', 'From earlier period', 'Performance', 'On-time %', 'On time', 'Late', 'Missed'].concat(o.showClerks ? ['Clerk'] : [])));
      let total = 0;
      rows.forEach((r, i) => {
        total += r.amountDue;
        const p = r.performance;
        L.push([csvCell(i + 1), csvCell(fmtDate(r.dueDate)), csvCell(r.client), csvCell(r.accountCode), csvCell(r.legacyCode || ''),
          r.phone ? asText(r.phone) : csvCell(''), csvCell(r.email), csvCell(r.property), csvCell(r.installment),
          csvCell(money(r.amountDue)), csvCell(money(r.fullAmount)), csvCell(STATUS[r.status] || r.status), csvCell(r.daysOverdue || 0),
          csvCell(r.carried ? 'Yes' : 'No'), csvCell(p.label), csvCell(p.onTimeRate == null ? '' : p.onTimeRate + '%'),
          csvCell(p.onTime), csvCell(p.late), csvCell(p.missed)].concat(o.showClerks ? [csvCell(r.clerk)] : []).join(','));
      });
      L.push(csvLine(['', 'TOTAL', '', '', '', '', '', '', '', money(total)]));
      const who = clerkName ? '_' + clerkName.replace(/[^A-Za-z0-9]+/g, '-') : '';
      downloadCsv('dues' + who + '_' + d.period.from + '_to_' + d.period.to + (inc ? '_incl-overdue' : '') + '.csv', L);
    }

   // Month filter — picks WHICH month "This month" means.
$('month').addEventListener('change', (e) => {
    if (!e.target.value) return;
    state.month = e.target.value;
    state.selectedDate = '';
    state.from = '';
    state.to = '';
    state.period = 'month';
    state.preDateOption = 'month';
    $('date').value = '';
    dropOption('date');
    $('reportYear').value = 'month';
    state.page = 1;
    refresh();
});

// Exact date filter — a single day as the report period. Clearing it
// returns to whatever was selected before (this week / month / a year).
$('date').addEventListener('change', (e) => {
    state.selectedDate = e.target.value;
    if (state.selectedDate) {
        state.period = 'custom';
        state.from = state.selectedDate;
        state.to = state.selectedDate;
        ensureOption('date', 'Exact date: ' + fmtDateLabel(state.selectedDate));
    } else {
        dropOption('date');
        const back = (state.preDateOption && state.preDateOption !== 'date') ? state.preDateOption : 'month';
        $('reportYear').value = back;
        state.from = '';
        state.to = '';
        if (back === 'week') {
            state.period = 'week';
            $('month').value = '';
        } else if (back === 'month') {
            state.period = 'month';
            $('month').value = state.month;
        } else {
            state.period = 'custom';
            state.from = back + '-01-01';
            state.to = back + '-12-31';
            $('month').value = '';
        }
    }
    state.page = 1;
    refresh();
});

$('reportYear').addEventListener('change', (e) => {
  const value = e.target.value;
  if (value === 'date') {
    // Re-selecting the exact-date option keeps the date already chosen.
    if (!state.selectedDate) { $('reportYear').value = 'month'; return; }
    state.period = 'custom';
    state.from = state.selectedDate;
    state.to = state.selectedDate;
    state.page = 1;
    refresh();
    return;
  }
  state.selectedDate = '';
  state.from = '';
  state.to = '';
  $('date').value = '';
  dropOption('date');
  if (value !== 'date') state.preDateOption = value;
  if (value === 'week') {
    state.period = 'week';
    $('month').value = '';
  } else if (value === 'month') {
    state.period = 'month';
    $('month').value = state.month;
  } else if (/^(2024|2025|2026|2027)$/.test(value)) {
    state.period = 'custom';
    state.from = value + '-01-01';
    state.to = value + '-12-31';
    $('month').value = '';
  } else {
    return;
  }
  state.page = 1;
  refresh();
});

// Include overdue filter
$('overdue').addEventListener('change', (e) => {
    state.includeOverdue = e.target.checked;
    $('overdueLbl').classList.toggle('on', e.target.checked);
    refresh();
});
    $('perf').addEventListener('change', (e) => { state.perf = e.target.value; state.page = 1; refresh(); });
    $('phase').addEventListener('change', (e) => { state.phase = e.target.value; state.page = 1; refresh(); });
    // The search runs on the server, so it is debounced to avoid a request per keystroke.
    let qTimer = null;
    $('q').addEventListener('input', (e) => {
      state.q = e.target.value.trim();
      state.page = 1;
      clearTimeout(qTimer);
      qTimer = setTimeout(() => refresh(), 300);
    });
        $('refresh').addEventListener('click', refresh);
        const dueModal = $('dueModal');
        const closeDueModal = () => {
          dueModal.classList.remove('open');
          if (!document.querySelector('.dues-modal.open')) document.body.style.overflow = '';
        };
        const updateDueModal = () => {
          state.page = 1;
          render();
        };
        $('dueModalPeriod').addEventListener('click', (e) => {
          const button = e.target.closest('[data-due-period]');
          if (!button) return;
          dueModalState.period = dueModalState.period === button.dataset.duePeriod ? '' : button.dataset.duePeriod;
          updateDueModal();
        });
        $('dueModalSearch').addEventListener('input', (e) => {
          dueModalState.q = e.target.value.trim();
          updateDueModal();
        });
        if ($('dueModalClerk')) {
          $('dueModalClerk').addEventListener('change', (e) => {
            dueModalState.clerk = e.target.value;
            updateDueModal();
          });
        }
        $('dueModalExport').addEventListener('click', () => {
          const filters = [];
          if (dueModalState.period) filters.push('Due ' + (dueModalState.period === 'week' ? 'this week' : dueModalState.period === 'month' ? 'this month' : 'this year'));
          if (dueModalState.clerk) filters.push('Clerk: ' + dueModalState.clerk);
          if (dueModalState.q) filters.push('Search: ' + dueModalState.q);
          exportCsv(dueModalRows(filteredRows()), filters.join('; ') || 'All clients due');
        });
        const openDueModal = () => {
          if (modalEl && modalEl.classList.contains('open')) closeModal();
          dueModalState.q = '';
          dueModalState.clerk = '';
          dueModalState.period = '';
          $('dueModalSearch').value = '';
          state.page = 1;
          render();
          dueModal.classList.add('open');
          document.body.style.overflow = 'hidden';
          dueModal.querySelector('.dues-modal-x').focus();
        };
        dueModal.addEventListener('click', (e) => {
          if (e.target.closest('[data-close]')) closeDueModal();
        });
        document.addEventListener('keydown', (e) => {
          if (e.key === 'Escape' && dueModal.classList.contains('open')) closeDueModal();
        });
        const reportView = root.closest('.view');
        if (reportView && window.MutationObserver) {
          new MutationObserver(() => { if (!reportView.classList.contains('active')) closeDueModal(); })
            .observe(reportView, { attributes: true, attributeFilter: ['class'] });
        }
    let openClerksModal = null;
    if (o.showClerks) {
      const cModal = $('clerksModal'), cBtn = $('clerksBtn');
      if (cModal && cBtn) {
        const closeClerks = () => {
          cModal.classList.remove('open');
          if (!modalEl || !modalEl.classList.contains('open')) document.body.style.overflow = '';
        };
        openClerksModal = () => {
          cModal.classList.add('open');
          if (!modalEl || !modalEl.classList.contains('open')) document.body.style.overflow = 'hidden';
        };
        cBtn.addEventListener('click', openClerksModal);
        cModal.addEventListener('click', (e) => { if (e.target.closest('[data-close]')) closeClerks(); });
        document.addEventListener('keydown', (e) => {
          if (e.key === 'Escape' && cModal.classList.contains('open')) closeClerks();
        });
        const view = root.closest('.view');
        if (view && window.MutationObserver) {
          new MutationObserver(() => { if (!view.classList.contains('active')) closeClerks(); })
            .observe(view, { attributes: true, attributeFilter: ['class'] });
        }
      }
    }
    // Every KPI card opens the accounts behind its money.
    const openCard = (card) => {
            if (card.dataset.card === 'clerks') { if (openClerksModal) openClerksModal(); return; }
      if (card.dataset.card === 'clientsDue') { openDueModal(); return; }
      const d = state.data;
      if (!d) return;
      openCardModal(card.dataset.card, d);
    };
    $('kpis').addEventListener('click', (e) => {
      const card = e.target.closest('[data-card]');
      if (card) openCard(card);
    });
    $('kpis').addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      const card = e.target.closest('[data-card]');
      if (!card) return;
      e.preventDefault();
      openCard(card);
    });
    $('csv').addEventListener('click', exportCsv);
    $('projExcel').addEventListener('click', () => {
      const year = $('projYear').value || String(new Date().getFullYear());
      const qs = new URLSearchParams({ year: year });
      if (o.officerId) qs.set('officerId', o.officerId);
      const base = String(o.apiBase || '').replace(/\/$/, '');
      const a = document.createElement('a');
      a.href = base + '/php/projection-compilation.php?' + qs.toString();
      a.download = 'projection-' + year + '.xlsx';
      document.body.appendChild(a);
      a.click();
      a.remove();
    });
    $('pager').addEventListener('click', (e) => {
      const b = e.target.closest('button[data-go]');
      if (!b || b.disabled) return;
      state.page = Number(b.dataset.go);
      render();
      $('rows').closest('.dues-modal-body').scrollTop = 0;
    });
    if (o.showClerks) $('officer').addEventListener('change', (e) => { state.officer = e.target.value; refresh(); });

    refresh();
    return { refresh };
  }

  window.IHCDues = { mount, csv: { cell: csvCell, line: csvLine, money, asText, download: downloadCsv, workbook: downloadWorkbook } };
})();
