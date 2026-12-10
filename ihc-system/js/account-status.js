/*
 * Account status pages for the clerk dashboard.
 *   Floating Accounts  (ONGOING)
 *   Fully Paid Accounts  (REMARKS: FULLY PAID; stored internally as FINISHED)
 *   Cancelled Accounts (CANCELLED)
 *   For Review         (blank / unrecognized REMARKS, or never classified)
 *   Update Account Status — upload an .xlsx/.csv, preview what the REMARKS
 *   column says for each account, then confirm.
 *
 * Data: php/api_account_status.php. Status comes ONLY from the REMARKS column
 * (or a manual decision on For Review) — never from payment completion.
 * Nothing here can delete an account.
 *
 *   IHCAccountStatus.mountList(el, {apiBase, officerId, status, onChange})  → {refresh}
 *   IHCAccountStatus.mountUpload(el, {apiBase, officerId, onDone})
 * Needs SheetJS (window.XLSX) for the upload page.
 */
(function () {
  'use strict';

  const PAGE = 25;
  const LABEL = { ONGOING: 'Floating', FINISHED: 'Fully Paid', CANCELLED: 'Cancelled', REVIEW: 'For review' };
  const TONE = { ONGOING: 'blue', FINISHED: 'green', CANCELLED: 'red', REVIEW: 'amber' };

  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const php = (n) => '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const fmtDate = (s) => {
    if (!s) return '—';
    const d = new Date(String(s).replace(' ', 'T'));
    return isNaN(d) ? esc(s) : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
  };
  const chip = (cls) => '<span class="as-chip as-' + (TONE[cls] || 'amber') + '">' + esc(LABEL[cls] || 'For review') + '</span>';

  async function api(apiBase, body) {
    const res = await fetch(apiBase + '/php/api_account_status.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(body)
    });
    let data;
    try { data = await res.json(); } catch (e) { throw new Error('The server returned an unexpected response.'); }
    if (!res.ok || !data.success) throw new Error(data.message || 'Request failed.');
    return data;
  }

  /* ---------------- styles (theme-aware via the dashboard's CSS variables) ---------------- */
  function injectStyles() {
    if (document.getElementById('ihc-as-styles')) return;
    const st = document.createElement('style');
    st.id = 'ihc-as-styles';
    st.textContent = `
      .as-wrap { display:flex; flex-direction:column; gap:14px; }
      .as-intro { display:flex; justify-content:space-between; align-items:flex-start; gap:14px; flex-wrap:wrap; }
      .as-intro h3 { font-size:15px; font-weight:700; color:var(--text-primary); margin:0 0 3px; }
      .as-intro p { font-size:12px; color:var(--text-secondary); margin:0; max-width:720px; line-height:1.5; }
      .as-tools { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
      .as-search { height:34px; min-width:280px; padding:0 12px; border:1px solid var(--border); border-radius:8px; background-color:var(--bg-input); color:var(--text-primary); font:inherit; font-size:12px; }
      /* The dashboard puts a magnifier on every search box; another dark-mode
         rule resets it to repeat. Pin it to a single icon here. */
      .as-wrap input.as-search { background-repeat:no-repeat !important; background-position:10px center !important; background-size:14px 14px !important; padding-left:32px !important; }
      .as-btn { height:34px; padding:0 14px; border:1px solid var(--border); border-radius:8px; background:var(--bg-card); color:var(--text-primary); font:inherit; font-size:12px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px; }
      .as-btn:hover { border-color:var(--accent-blue); }
      .as-btn.primary { background:var(--accent-emerald); border-color:var(--accent-emerald); color:#fff; }
      .as-btn.primary:disabled { opacity:.5; cursor:not-allowed; }
      .as-btn.sm { height:28px; padding:0 10px; font-size:11px; }
      .as-chip { display:inline-block; padding:2px 9px; border-radius:999px; font-size:10.5px; font-weight:700; white-space:nowrap; }
      .as-blue  { background:rgba(59,130,246,.14);  color:#2563eb; }
      .as-green { background:rgba(16,185,129,.14);  color:#059669; }
      .as-red   { background:rgba(244,63,94,.14);   color:#e11d48; }
      .as-amber { background:rgba(245,158,11,.16);  color:#b45309; }
      .as-gray  { background:rgba(100,116,139,.14); color:#64748b; }
      html[data-theme="dark"] .as-blue  { color:#93c5fd; }
      html[data-theme="dark"] .as-green { color:#6ee7b7; }
      html[data-theme="dark"] .as-red   { color:#fda4af; }
      html[data-theme="dark"] .as-amber { color:#fcd34d; }
      html[data-theme="dark"] .as-gray  { color:#cbd5e1; }
      .as-table { width:100%; border-collapse:collapse; font-size:12px; }
      .as-table th { text-align:left; font-size:10.5px; text-transform:uppercase; letter-spacing:.5px; color:var(--text-muted); padding:10px 12px; border-bottom:1px solid var(--border); background:var(--bg-input); white-space:nowrap; }
      .as-table td { padding:10px 12px; border-bottom:1px solid var(--border-light); color:var(--text-primary); vertical-align:top; }
      .as-table td.num, .as-table th.num { text-align:right; white-space:nowrap; }
      .as-table small { display:block; color:var(--text-muted); font-size:11px; margin-top:2px; }
      .as-scroll { overflow-x:auto; border:1px solid var(--border); border-radius:10px; }
      .as-empty { padding:28px; text-align:center; color:var(--text-muted); font-size:12px; }
      .as-pager { display:flex; justify-content:space-between; align-items:center; gap:10px; font-size:12px; color:var(--text-secondary); }
      .as-sum { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:10px; }
      .as-sum button { text-align:left; border:1px solid var(--border); border-radius:10px; padding:10px 12px; background:var(--bg-card); cursor:pointer; font:inherit; color:var(--text-primary); }
      .as-sum button.on { border-color:var(--accent-blue); box-shadow:0 0 0 2px rgba(59,130,246,.18); }
      .as-sum b { display:block; font-size:20px; }
      .as-sum span { font-size:11px; color:var(--text-secondary); }
      .as-confirm { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; padding:12px 14px; border:1px solid var(--border); border-radius:10px; background:var(--bg-input); font-size:12px; color:var(--text-primary); }
      .as-confirm label { display:flex; gap:8px; align-items:center; cursor:pointer; }
      .as-note { font-size:12px; color:var(--text-secondary); }
      .as-note.error { color:var(--accent-rose); }
      .as-note.ok { color:var(--accent-emerald); }
      .as-select { height:28px; border:1px solid var(--border); border-radius:6px; background:var(--bg-input); color:var(--text-primary); font:inherit; font-size:11px; padding:0 6px; }
      .as-row-actions { display:flex; gap:6px; align-items:center; }
    `;
    document.head.appendChild(st);
  }

  function pager(total, page) {
    const pages = Math.max(1, Math.ceil(total / PAGE));
    const from = total ? (page - 1) * PAGE + 1 : 0;
    const to = Math.min(total, page * PAGE);
    return '<div class="as-pager"><span>' + from + '–' + to + ' of ' + total + '</span><span>' +
      '<button class="as-btn sm" data-pg="prev"' + (page <= 1 ? ' disabled' : '') + '>‹ Prev</button> ' +
      '<button class="as-btn sm" data-pg="next"' + (page >= pages ? ' disabled' : '') + '>Next ›</button></span></div>';
  }

  /* ============================ LIST PAGES ============================ */
  const LIST_TEXT = {
    ONGOING: ['Floating Accounts', 'Accounts whose REMARKS say ONGOING. Fully Paid and Cancelled accounts never appear here.'],
    FINISHED: ['Fully Paid Accounts', 'Accounts whose REMARKS say FULLY PAID. Their information and payment history are kept.'],
    CANCELLED: ['Cancelled Accounts', 'Accounts whose REMARKS say CANCELLED. Their information and payment history are kept.'],
    REVIEW: ['For Review', 'Accounts with blank or unrecognized REMARKS, or never classified yet. Set the status by hand, or fix REMARKS in the Excel and upload it again.']
  };

  function mountList(el, opts) {
    injectStyles();
    const status = opts.status;
    const st = { rows: [], q: '', page: 1, loading: false };
    const [title, sub] = LIST_TEXT[status];

    el.innerHTML =
      '<div class="as-wrap">' +
        '<div class="as-intro"><div><h3>' + esc(title) + ' <span data-el="count" class="as-chip as-gray"></span></h3><p>' + esc(sub) + '</p></div>' +
        '<div class="as-tools"><input class="as-search" data-el="q" type="search" placeholder="Search client, account no., Excel code or property">' +
        '<button class="as-btn" data-el="refresh" type="button">Refresh</button></div></div>' +
        '<div data-el="note" class="as-note" role="status"></div>' +
        '<div class="as-scroll"><table class="as-table"><thead><tr>' +
          '<th>Account</th><th>Client</th><th>Property</th><th class="num">Balance</th><th class="num">Collected</th><th>Last payment</th><th>Remarks</th><th>Updated</th>' +
          (status === 'REVIEW' ? '<th>Set remarks</th>' : '') +
        '</tr></thead><tbody data-el="body"></tbody></table></div>' +
        '<div data-el="pager"></div>' +
      '</div>';
    const $ = (k) => el.querySelector('[data-el="' + k + '"]');

    function filtered() {
      const q = st.q.trim().toLowerCase();
      if (!q) return st.rows;
      return st.rows.filter(a => [a.client, a.accountCode, a.legacyCode, a.property].some(v => String(v || '').toLowerCase().includes(q)));
    }

    function render() {
      const list = filtered();
      const pages = Math.max(1, Math.ceil(list.length / PAGE));
      if (st.page > pages) st.page = pages;
      const slice = list.slice((st.page - 1) * PAGE, st.page * PAGE);
      $('count').textContent = st.rows.length;
      const cols = status === 'REVIEW' ? 9 : 8;
      $('body').innerHTML = slice.length ? slice.map(a =>
        '<tr>' +
          '<td><b>' + esc(a.accountCode) + '</b>' + (a.legacyCode ? '<small>Excel ' + esc(a.legacyCode) + '</small>' : '') + '</td>' +
          '<td>' + esc(a.client) + '</td>' +
          '<td>' + esc(a.property || '—') + '</td>' +
          '<td class="num">' + php(a.balance) + '</td>' +
          '<td class="num">' + php(a.collected) + '<small>' + a.payments + ' payment(s)</small></td>' +
          '<td>' + fmtDate(a.lastPayment) + '</td>' +
          '<td>' + (a.remarks ? esc(a.remarks) : (a.class ? '—' : '<span class="as-chip as-gray">Not yet classified</span>')) +
            (a.excelStatus ? '<small>Excel status: ' + esc(a.excelStatus) + '</small>' : '') + '</td>' +
          '<td>' + (a.classifiedAt ? fmtDate(a.classifiedAt) + '<small>' + esc(a.source === 'manual' ? 'by hand' : 'from upload') + (a.classifiedBy ? ' · ' + esc(a.classifiedBy) : '') + '</small>' : '—') + '</td>' +
          (status === 'REVIEW'
            ? '<td><div class="as-row-actions"><select class="as-select" data-set="' + a.contractId + '">' +
                '<option value="">Choose…</option><option value="ONGOING">Ongoing (Floating)</option><option value="FINISHED">Fully Paid</option><option value="CANCELLED">Cancelled</option>' +
              '</select><button class="as-btn sm" data-save="' + a.contractId + '" type="button">Save</button></div></td>'
            : '') +
        '</tr>'
      ).join('') : '<tr><td colspan="' + cols + '" class="as-empty">' + (st.loading ? 'Loading…' : (st.q ? 'No account matches your search.' : 'No accounts here yet.')) + '</td></tr>';
      $('pager').innerHTML = list.length > PAGE ? pager(list.length, st.page) : '';
    }

    async function refresh() {
      st.loading = true; render();
      $('note').textContent = ''; $('note').className = 'as-note';
      try {
        const d = await api(opts.apiBase, { action: 'list', officerId: opts.officerId, status });
        st.rows = d.accounts || [];
      } catch (e) {
        st.rows = [];
        $('note').textContent = e.message; $('note').className = 'as-note error';
      }
      st.loading = false; render();
    }

    let t = null;
    $('q').addEventListener('input', (e) => { clearTimeout(t); t = setTimeout(() => { st.q = e.target.value; st.page = 1; render(); }, 200); });
    $('refresh').addEventListener('click', refresh);
    el.addEventListener('click', async (e) => {
      const pg = e.target.closest('[data-pg]');
      if (pg) { st.page += pg.dataset.pg === 'next' ? 1 : -1; render(); return; }
      const save = e.target.closest('[data-save]');
      if (!save) return;
      const id = save.dataset.save;
      const sel = el.querySelector('select[data-set="' + id + '"]');
      if (!sel || !sel.value) { $('note').textContent = 'Choose a status first.'; $('note').className = 'as-note error'; return; }
      const row = st.rows.find(r => String(r.contractId) === String(id));
      if (!confirm('Move ' + (row ? row.accountCode + ' (' + row.client + ')' : 'this account') + ' to ' + LABEL[sel.value] + ' Accounts?')) return;
      save.disabled = true;
      try {
        await api(opts.apiBase, { action: 'set', officerId: opts.officerId, contractId: Number(id), status: sel.value });
        st.rows = st.rows.filter(r => String(r.contractId) !== String(id));
        $('note').textContent = (row ? row.accountCode : 'Account') + ' moved to ' + LABEL[sel.value] + ' Accounts.'; $('note').className = 'as-note ok';
        render();
        if (opts.onChange) opts.onChange();
      } catch (err) {
        save.disabled = false;
        $('note').textContent = err.message; $('note').className = 'as-note error';
      }
    });

    refresh();
    return { refresh };
  }

  /* ============================ UPLOAD PAGE ============================ */
  function cellValue(v) {
    if (v === null || v === undefined) return null;
    if (v instanceof Date) {
      if (isNaN(v.getTime())) return null;
      const d = new Date(v.getTime() + 60000);
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    if (typeof v === 'number' || typeof v === 'boolean') return v;
    return String(v);
  }

  function parseDelimitedCsv(text) {
    text = String(text || '').replace(/^\uFEFF/, '');
    if (!text.trim()) return [];

    // Detect the likely delimiter; quoted fields may contain commas or tabs.
    const firstLine = text.split(/\r?\n/, 1)[0] || '';
    const counts = { ',': 0, ';': 0, '\t': 0 };
    for (const ch of firstLine) if (Object.prototype.hasOwnProperty.call(counts, ch)) counts[ch]++;
    const delimiter = Object.keys(counts).sort((a, b) => counts[b] - counts[a])[0] || ',';

    const grid = [];
    let row = [];
    let field = '';
    let quoted = false;
    for (let i = 0; i < text.length; i++) {
      const ch = text[i];
      if (ch === '"') {
        if (quoted && text[i + 1] === '"') { field += '"'; i++; }
        else quoted = !quoted;
      } else if (!quoted && ch === delimiter) {
        row.push(field); field = '';
      } else if (!quoted && (ch === '\r' || ch === '\n')) {
        if (ch === '\r' && text[i + 1] === '\n') i++;
        row.push(field); field = '';
        grid.push(row); row = [];
      } else {
        field += ch;
      }
    }
    if (field !== '' || row.length) { row.push(field); grid.push(row); }
    return grid;
  }

  async function readFile(file) {
    const isCsv = /\.csv$/i.test(file.name) || /^text\/csv/i.test(file.type || '');

    if (isCsv) {
      const grid = parseDelimitedCsv(await file.text());
      const hIdx = grid.findIndex(r => r.some(c => /^\s*remarks?\s*$/i.test(String(c == null ? '' : c))));
      if (hIdx < 0) throw new Error('No header row with a "REMARKS" column was found in this CSV.');
      const width = grid.reduce((m, r) => Math.max(m, r.length), 0);
      const headers = Array.from({ length: width }, (_, j) => grid[hIdx][j] == null ? '' : String(grid[hIdx][j]).replace(/^\uFEFF/, ''));
      const rows = [];
      for (let i = hIdx + 1; i < grid.length; i++) {
        const r = grid[i] || [];
        if (!r.some(v => v !== null && String(v).trim() !== '')) continue;
        rows.push({ n: i + 1, cells: headers.map((_, j) => cellValue(r[j])) });
      }
      return { sheet: 'CSV', headers, rows };
    }

    if (typeof XLSX === 'undefined') throw new Error('The spreadsheet reader did not load. Reload the page and check your internet connection.');
    const wb = XLSX.read(await file.arrayBuffer(), { type: 'array', cellDates: true });
    for (const name of wb.SheetNames) {
      const grid = XLSX.utils.sheet_to_json(wb.Sheets[name], { header: 1, raw: true, defval: null, blankrows: true });
      const hIdx = grid.findIndex(r => Array.isArray(r) && r.some(c => /^\s*remarks?\s*$/i.test(String(c == null ? '' : c))));
      if (hIdx < 0) continue;
      const width = grid.reduce((m, r) => Math.max(m, Array.isArray(r) ? r.length : 0), 0);
      const headers = Array.from({ length: width }, (_, j) => grid[hIdx][j] == null ? '' : String(grid[hIdx][j]));
      const rows = [];
      for (let i = hIdx + 1; i < grid.length; i++) {
        const r = grid[i] || [];
        if (!r.some(v => v !== null && String(v).trim() !== '')) continue;
        rows.push({ n: i + 1, cells: headers.map((_, j) => cellValue(r[j])) });
      }
      return { sheet: name, headers, rows };
    }
    throw new Error('No sheet with a "REMARKS" column was found in this file.');
  }

  function mountUpload(el, opts) {
    injectStyles();
    const st = { file: null, parsed: null, data: null, filter: 'all', page: 1, busy: false };

    el.innerHTML =
      '<div class="nc-card imp-card">' +
        '<div class="nc-card-head"><div class="nc-card-icon"><i data-lucide="file-check-2"></i></div><div>' +
          '<h3>Step 1 · Choose the file</h3>' +
          '<p>The system reads the <strong>REMARKS</strong> column: ONGOING → Floating Accounts, FULLY PAID → Fully Paid Accounts, CANCELLED → Cancelled Accounts. Anything else goes to For Review. Nothing is saved until you confirm.</p>' +
        '</div></div>' +
        '<div class="imp-pad">' +
          '<label class="imp-drop" data-el="drop"><i data-lucide="upload-cloud" style="width:28px;height:28px;"></i>' +
            '<strong data-el="dropTitle">Click to choose a file, or drop it here</strong>' +
            '<small>.xlsx or .csv — needs a REMARKS column and an Excel code, account no. or buyer name</small>' +
            '<input type="file" data-el="file" accept=".xlsx,.xls,.csv"></label>' +
          '<div data-el="status" class="as-note" role="status" style="margin-top:10px;"></div>' +
        '</div>' +
      '</div>' +
      '<div class="nc-card imp-card" data-el="preview" hidden>' +
        '<div class="nc-card-head"><div class="nc-card-icon"><i data-lucide="list-checks"></i></div><div>' +
          '<h3>Step 2 · Review the detected statuses</h3>' +
          '<p>Only your own accounts that are already in the system are updated. Balances and payment history are not changed.</p>' +
        '</div></div>' +
        '<div class="imp-pad as-wrap">' +
          '<div class="as-sum" data-el="sum"></div>' +
          '<div class="as-scroll"><table class="as-table"><thead><tr><th>Row</th><th>Account</th><th>Client / property</th><th>REMARKS in file</th><th>Detected</th><th>Now</th><th>What happens</th></tr></thead><tbody data-el="body"></tbody></table></div>' +
          '<div data-el="pager"></div>' +
          '<div class="as-confirm"><label><input type="checkbox" data-el="ok"> I reviewed the detected statuses</label>' +
            '<span class="as-tools"><button class="as-btn" type="button" data-el="cancel">Cancel</button>' +
            '<button class="as-btn primary" type="button" data-el="commit" disabled>Confirm &amp; update</button></span></div>' +
        '</div>' +
      '</div>';
    if (window.lucide) window.lucide.createIcons();
    const $ = (k) => el.querySelector('[data-el="' + k + '"]');
    const setStatus = (text, kind) => { $('status').textContent = text || ''; $('status').className = 'as-note' + (kind ? ' ' + kind : ''); };

    const FILTERS = [
      ['all', 'All rows', d => d.summary.rows],
      ['ONGOING', 'Floating (ONGOING)', d => d.summary.ONGOING],
      ['FINISHED', 'Fully Paid', d => d.summary.FINISHED],
      ['CANCELLED', 'Cancelled', d => d.summary.CANCELLED],
      ['REVIEW', 'For review', d => d.summary.REVIEW],
      ['notFound', 'Not found / skipped', d => d.summary.notFound + d.summary.duplicates]
    ];
    const isSkipped = (r) => r.contractId === null;
    const matches = (r) => {
      if (st.filter === 'all') return true;
      if (st.filter === 'notFound') return isSkipped(r);
      return !isSkipped(r) && r.detected === st.filter;
    };

    function renderPreview() {
      const d = st.data;
      $('preview').hidden = !d;
      if (!d) return;
      $('sum').innerHTML = FILTERS.map(([k, label, fn]) =>
        '<button type="button" data-f="' + k + '" class="' + (st.filter === k ? 'on' : '') + '"><b>' + fn(d) + '</b><span>' + esc(label) + '</span></button>'
      ).join('');
      const list = d.rows.filter(matches);
      const pages = Math.max(1, Math.ceil(list.length / PAGE));
      if (st.page > pages) st.page = pages;
      $('body').innerHTML = list.slice((st.page - 1) * PAGE, st.page * PAGE).map(r => {
        let what;
        if (isSkipped(r)) what = '<span class="as-chip as-gray">Skipped</span><small>' + esc(r.note || '') + '</small>';
        else if (r.action === 'unchanged') what = '<span class="as-chip as-gray">No change</span>';
        else what = 'Move to <b>' + esc(LABEL[r.detected]) + '</b>' + (r.reason ? '<small>' + esc(r.reason) + '</small>' : '');
        return '<tr>' +
          '<td>' + r.n + '</td>' +
          '<td>' + (r.accountCode ? '<b>' + esc(r.accountCode) + '</b>' : '—') + (r.legacyCode ? '<small>Excel ' + esc(r.legacyCode) + '</small>' : '') + (r.matchedBy ? '<small>matched by ' + esc(r.matchedBy) + '</small>' : '') + '</td>' +
          '<td>' + esc(r.name || '—') + '<small>' + esc(r.property || '') + '</small></td>' +
          '<td>' + (r.remarks ? esc(r.remarks) : '<span class="as-chip as-gray">blank</span>') + '</td>' +
          '<td>' + (isSkipped(r) ? '—' : chip(r.detected)) + '</td>' +
          '<td>' + (isSkipped(r) ? '—' : (r.current ? chip(r.current) : '<span class="as-chip as-gray">Not yet</span>')) + '</td>' +
          '<td>' + what + '</td>' +
        '</tr>';
      }).join('') || '<tr><td colspan="7" class="as-empty">No rows in this group.</td></tr>';
      $('pager').innerHTML = list.length > PAGE ? pager(list.length, st.page) : '';
      const n = d.summary.updates;
      $('commit').textContent = n ? 'Confirm & update ' + n + ' account' + (n === 1 ? '' : 's') : 'Nothing to update';
      $('commit').disabled = st.busy || !n || !$('ok').checked;
    }

    async function handleFile(file) {
      if (!file) return;
      st.file = file; st.data = null; st.parsed = null; st.filter = 'all'; st.page = 1;
      $('ok').checked = false;
      $('dropTitle').textContent = file.name;
      renderPreview();
      setStatus('Reading ' + file.name + '…');
      try {
        st.parsed = await readFile(file);
        setStatus('Checking ' + st.parsed.rows.length + ' row(s) against your accounts…');
        st.data = await api(opts.apiBase, { action: 'preview', officerId: opts.officerId, headers: st.parsed.headers, rows: st.parsed.rows, fileName: file.name });
        const s = st.data.summary;
        setStatus('Sheet "' + st.parsed.sheet + '": ' + s.updates + ' account(s) will change, ' + s.unchanged + ' already match' +
          (s.notFound ? ', ' + s.notFound + ' not found' : '') + (s.otherOfficer ? ', ' + s.otherOfficer + ' belong to another collection officer (ignored)' : '') + '.');
      } catch (e) {
        st.data = null;
        setStatus(e.message, 'error');
      }
      renderPreview();
    }

    const drop = $('drop');
    $('file').addEventListener('change', (e) => handleFile(e.target.files[0]));
    ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('drag'); }));
    ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('drag'); }));
    drop.addEventListener('drop', (e) => handleFile(e.dataTransfer.files[0]));

    $('ok').addEventListener('change', renderPreview);
    $('cancel').addEventListener('click', () => {
      st.data = null; st.parsed = null; $('file').value = ''; $('dropTitle').textContent = 'Click to choose a file, or drop it here';
      setStatus(''); renderPreview();
    });
    el.addEventListener('click', (e) => {
      const f = e.target.closest('[data-f]');
      if (f) { st.filter = f.dataset.f; st.page = 1; renderPreview(); return; }
      const pg = e.target.closest('[data-pg]');
      if (pg) { st.page += pg.dataset.pg === 'next' ? 1 : -1; renderPreview(); }
    });
    $('commit').addEventListener('click', async () => {
      if (!st.data || !st.parsed || !$('ok').checked) return;
      st.busy = true; renderPreview();
      setStatus('Updating…');
      try {
        // The server re-reads the same rows; it never trusts this preview.
        const d = await api(opts.apiBase, { action: 'commit', confirm: true, officerId: opts.officerId, headers: st.parsed.headers, rows: st.parsed.rows, fileName: st.file ? st.file.name : '' });
        const s = d.summary;
        st.data = null; $('file').value = ''; $('dropTitle').textContent = 'Click to choose a file, or drop it here';
        setStatus('Done — ' + d.applied + ' account(s) updated: ' + s.ONGOING + ' Floating, ' + s.FINISHED + ' Fully Paid, ' + s.CANCELLED + ' Cancelled, ' + s.REVIEW + ' For review (counts include accounts that already matched).', 'ok');
        if (opts.onDone) opts.onDone();
      } catch (e) {
        setStatus(e.message, 'error');
      }
      st.busy = false; renderPreview();
    });
  }

  window.IHCAccountStatus = { mountList, mountUpload };
})();
