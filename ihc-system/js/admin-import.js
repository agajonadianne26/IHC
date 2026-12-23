/* ==========================================================================
   IHC Admin — Import Table
   --------------------------------------------------------------------------
   Admin-only Excel / CSV import. The browser only reads the sheet (SheetJS);
   php/api_import.php does all mapping, validation and the database writes
   (the same engine the clerk Import Accounts page uses). An admin imports on
   behalf of a chosen clerk, so the new / updated accounts appear immediately
   on that clerk's dashboard.

   Mount:  IHCAdminImport.mount(el, { apiBase, adminId, adminName })
   ========================================================================== */
(function () {
  'use strict';

  var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];

  function esc(v) {
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function php(n) {
    var v = Number(n);
    if (!isFinite(v)) v = 0;
    return '\u20B1' + v.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function toast(msg, type) {
    if (typeof window.showToast === 'function') window.showToast(msg, type || 'success');
  }

  function mount(host, opts) {
    opts = opts || {};
    var apiBase = opts.apiBase || '';
    var adminId = String(opts.adminId || '');
    var adminName = String(opts.adminName || 'Administrator');
    var onImported = typeof opts.onImported === 'function' ? opts.onImported : null;
    var state = { clerks: [], payload: null, data: null, rows: {}, busy: false, history: [], filter: 'all', groups: null, splitUnassigned: [] };

    function clerkOptions() {
      return '<option value="">Select a clerk…</option>' +
        '<option value="__all__">All clerks (split by Collection Officer)</option>' +
        state.clerks.map(function (c) {
          return '<option value="' + esc(c.id) + '">' + esc(c.name) + (c.code ? ' (' + esc(c.code) + ')' : ' — no officer code') + '</option>';
        }).join('');
    }

    function api(body) {
      return fetch(apiBase + '/php/api_import.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(Object.assign({ officerId: adminId }, body))
      }).then(function (res) {
        return res.json().catch(function () {
          return { success: false, message: 'Server error (HTTP ' + res.status + ').' };
        }).then(function (data) {
          if (!res.ok || !data.success) {
            var err = new Error(data.message || 'Request failed.');
            err.data = data;
            throw err;
          }
          return data;
        });
      });
    }

    /* ---------------------------------------------------------------- UI */
    function render() {
      var now = new Date();
      var monthOpts = MONTHS.map(function (m, i) {
        return '<option value="' + (i + 1) + '"' + (i === now.getMonth() ? ' selected' : '') + '>' + m + '</option>';
      }).join('');
      var yearOpts = '';
      for (var y = now.getFullYear() - 2; y <= now.getFullYear() + 1; y++) {
        yearOpts += '<option value="' + y + '"' + (y === now.getFullYear() ? ' selected' : '') + '>' + y + '</option>';
      }

      host.innerHTML =
        '<div class="table-section" style="margin-bottom:24px;">' +
          '<div class="table-header">' +
            '<div class="table-header-left"><div><h2>Step 1 · Upload the table</h2>' +
              '<p>Excel (.xlsx, .xls) or CSV. Rows are validated on the server before anything is saved.</p></div></div>' +
          '</div>' +
          '<div class="ai-pad">' +
            '<div class="ai-target">' +
              '<label for="aiClerk">Import for clerk' +
                '<select id="aiClerk">' + clerkOptions() + '</select>' +
              '</label>' +
              '<div class="ai-template">' +
                '<label for="aiMonth">Cutoff month<select id="aiMonth">' + monthOpts + '</select></label>' +
                '<label for="aiYear">Year<select id="aiYear">' + yearOpts + '</select></label>' +
                '<a id="aiTemplateLink" class="ai-link" href="../php/download-template.php"><i data-lucide="download" style="width:14px;height:14px;"></i> Download template</a>' +
              '</div>' +
            '</div>' +
            '<label class="ai-drop" id="aiDrop" for="aiFile">' +
              '<i data-lucide="upload-cloud" style="width:30px;height:30px;"></i>' +
              '<strong id="aiDropTitle">Click to choose a file, or drop it here</strong>' +
              '<small>.xlsx, .xls or .csv — the collection officer workbook</small>' +
              '<input type="file" id="aiFile" accept=".xlsx,.xls,.csv">' +
            '</label>' +
            '<div id="aiStatus" class="ai-status" role="status"></div>' +
          '</div>' +
        '</div>' +

        '<div class="table-section" id="aiPreview" hidden style="margin-bottom:24px;">' +
          '<div class="table-header">' +
            '<div class="table-header-left"><div><h2>Step 2 · Review and confirm <span id="aiCutoff" class="ai-chip"></span></h2>' +
              '<p>Missing fields, duplicates and wrong formats are flagged below. Uncheck rows you do not want, then confirm.</p></div></div>' +
            '<div class="ai-actions">' +
              '<select id="aiFilter" class="ai-select">' +
                '<option value="all">All rows</option>' +
                '<option value="ok">Ready</option>' +
                '<option value="warn">Check</option>' +
                '<option value="error">Can\'t import</option>' +
                '<option value="new">Not yet in the system</option>' +
              '</select>' +
              '<button class="btn-secondary" id="aiCancel" type="button" style="height:36px;">Cancel</button>' +
              '<button class="btn-primary" id="aiCommit" type="button" style="height:36px;"><i data-lucide="database" style="width:14px;height:14px;"></i> Confirm &amp; import</button>' +
            '</div>' +
          '</div>' +
          '<div class="ai-toolbar">' +
            '<div class="ai-chips" id="aiSummary"></div>' +
            '<label class="ai-check"><input type="checkbox" id="aiSelectAll" checked> Select all importable rows</label>' +
          '</div>' +
          '<div class="ai-recon" id="aiRecon">' +
            '<div class="ai-recon-head">Totals in this file</div>' +
            '<div class="ai-recon-grid" id="aiReconGrid"></div>' +
          '</div>' +
          '<div class="table-scroll">' +
            '<table class="data-table ai-table">' +
              '<thead><tr>' +
                '<th style="width:34px;"><span class="sr-only">Include</span></th>' +
                '<th>Row</th><th>Status</th><th>Buyer / Property</th><th>Balance</th><th>Monthly</th>' +
                '<th>Terms</th><th>First due</th><th>Collected</th><th>Notes</th>' +
              '</tr></thead>' +
              '<tbody id="aiBody"></tbody>' +
            '</table>' +
          '</div>' +
        '</div>' +

        '<div class="table-section">' +
          '<div class="table-header">' +
            '<div class="table-header-left"><div><h2>Import history</h2>' +
              '<p>Who imported what, and how many records were imported, updated, skipped and rejected.</p></div></div>' +
            '<button class="btn-secondary" id="aiHistoryRefresh" type="button" style="height:34px;"><i data-lucide="refresh-cw" style="width:14px;height:14px;"></i> Refresh</button>' +
          '</div>' +
          '<div class="table-scroll">' +
            '<table class="data-table">' +
              '<thead><tr><th>Date</th><th>File</th><th>Clerk</th><th>Imported</th><th>Updated</th><th>Skipped</th><th>Rejected</th><th>Payments</th><th>Balance</th><th>Status</th><th>Imported by</th><th>Action</th></tr></thead>' +
              '<tbody id="aiHistoryBody"><tr><td colspan="11" class="ai-empty">Loading history…</td></tr></tbody>' +
            '</table>' +
          '</div>' +
        '</div>';

      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        try { window.lucide.createIcons(); } catch (e) { /* icons are cosmetic */ }
      }

      bind();
      syncTemplate();
      loadClerks();
      loadHistory();
    }

    function bind() {
      var file = host.querySelector('#aiFile');
      var drop = host.querySelector('#aiDrop');
      file.addEventListener('change', function () { if (file.files && file.files[0]) startPreview(file.files[0]); });
      ['dragenter', 'dragover'].forEach(function (ev) {
        drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('drag'); });
      });
      ['dragleave', 'drop'].forEach(function (ev) {
        drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('drag'); });
      });
      drop.addEventListener('drop', function (e) {
        var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
        if (f) startPreview(f);
      });
      host.querySelector('#aiMonth').addEventListener('change', syncTemplate);
      host.querySelector('#aiYear').addEventListener('change', syncTemplate);
      host.querySelector('#aiClerk').addEventListener('change', function () {
        // A preview belongs to the clerk(s) chosen when it was validated.
        // Changing the target must not let the old rows be committed under
        // a different clerk.
        if (state.payload && !state.busy) {
          resetPreview();
          status('Clerk changed — choose the file again to preview.', '');
        }
      });
      host.querySelector('#aiFilter').addEventListener('change', function (e) { state.filter = e.target.value; renderRows(); });
      host.querySelector('#aiSelectAll').addEventListener('change', function (e) {
        var on = e.target.checked;
        (state.data ? state.data.rows : []).forEach(function (r) {
          if (r.level === 'error' || (r.update && r.update.unchanged)) return;
          rowState(r).include = on;
        });
        renderRows();
        renderSummary();
      });
      host.querySelector('#aiCancel').addEventListener('click', resetPreview);
      host.querySelector('#aiCommit').addEventListener('click', commit);
      host.querySelector('#aiHistoryRefresh').addEventListener('click', loadHistory);
      host.querySelector('#aiHistoryBody').addEventListener('click', function (e) {
  var btn = e.target.closest('[data-review]');
  if (!btn) return;
  var h = state.history.filter(function (x) { return String(x.id) === btn.getAttribute('data-review'); })[0];
  if (h) openReview(h);
});
    }

    function syncTemplate() {
      var link = host.querySelector('#aiTemplateLink');
      if (!link) return;
      var m = host.querySelector('#aiMonth');
      var y = host.querySelector('#aiYear');
      link.href = '../php/download-template.php?month=' + encodeURIComponent(m.value) + '&year=' + encodeURIComponent(y.value);
    }

    function status(text, kind) {
      var el = host.querySelector('#aiStatus');
      if (!el) return;
      el.textContent = text || '';
      el.className = 'ai-status' + (kind ? ' ' + kind : '');
    }

    /* ------------------------------------------------------------ data */
    function loadClerks() {
      return api({ action: 'clerks' }).then(function (data) {
        state.clerks = data.clerks || [];
        var select = host.querySelector('#aiClerk');
        if (!select) return;
        var keep = select.value;
        select.innerHTML = clerkOptions();
        if (keep) select.value = keep;
      }).catch(function (err) {
        status(err.message, 'error');
      });
    }

    function loadHistory() {
      return api({ action: 'history', limit: 200 }).then(function (data) {
        state.history = data.history || [];
        renderHistory();
      }).catch(function (err) {
        var body = host.querySelector('#aiHistoryBody');
        if (body) body.innerHTML = '<tr><td colspan="11" class="ai-empty ai-error">' + esc(err.message) + '</td></tr>';
      });
    }

    function renderHistory() {
      var body = host.querySelector('#aiHistoryBody');
      if (!body) return;
      if (!state.history.length) {
        body.innerHTML = '<tr><td colspan="11" class="ai-empty">No imports recorded yet.</td></tr>';
        return;
      }
      body.innerHTML = state.history.map(function (h) {
        var when = String(h.createdAt || '').replace('T', ' ');
        return '<tr>' +
          '<td style="white-space:nowrap;">' + esc(when) + '</td>' +
          '<td>' + esc(h.fileName || '—') + '</td>' +
          '<td>' + esc(h.officerName || h.officerId) + '</td>' +
          '<td><span class="ai-num ok">' + h.imported + '</span></td>' +
          '<td><span class="ai-num warn">' + h.updated + '</span></td>' +
          '<td><span class="ai-num">' + h.skipped + '</span></td>' +
          '<td><span class="ai-num bad">' + h.rejected + '</span></td>' +
          '<td>' + h.payments + '</td>' +
          '<td>' + php(h.totalBalance) + '</td>' +
          '<td>' + esc(h.batchStatus || h.status) + '</td>' +
          '<td>' + esc(h.actorName) + '<div class="ai-sub">' + esc(h.actorRole) + '</div></td>' +
          '<td>' + (h.batchId && h.batchStatus !== 'UNDONE' ? '<button type="button" class="btn-secondary" data-review="' + h.id + '">Review</button>' : '') + '</td>' +
        '</tr>';
      }).join('');
    }

    /* ---------------------------------------------------------- workbook */
    function readWorkbook(file) {
      return new Promise(function (resolve, reject) {
        if (typeof XLSX === 'undefined') {
          reject(new Error('The spreadsheet reader did not load. Reload the page and try again.'));
          return;
        }
        file.arrayBuffer().then(function (buf) {
          var wb = XLSX.read(buf, { type: 'array', cellDates: true });
          for (var s = 0; s < wb.SheetNames.length; s++) {
            var name = wb.SheetNames[s];
            var grid = XLSX.utils.sheet_to_json(wb.Sheets[name], { header: 1, raw: true, defval: null, blankrows: true });
            var hIdx = -1;
            for (var i = 0; i < grid.length; i++) {
              if (Array.isArray(grid[i]) && grid[i].some(function (c) { return /^\s*AR Balance as of/i.test(String(c == null ? '' : c)); })) { hIdx = i; break; }
            }
            if (hIdx < 0) continue;
            var width = grid.reduce(function (m, r) { return Math.max(m, Array.isArray(r) ? r.length : 0); }, 0);
            var headers = [];
            for (var j = 0; j < width; j++) headers.push(grid[hIdx][j] == null ? '' : String(grid[hIdx][j]));
            var rows = [];
            for (var k = hIdx + 1; k < grid.length; k++) {
              var r = grid[k] || [];
              if (!r.some(function (v) { return v !== null && String(v).trim() !== ''; })) continue;
              rows.push({ n: k + 1, cells: headers.map(function (_, col) { return cell(r[col]); }) });
            }
            resolve({ sheet: name, headers: headers, rows: rows });
            return;
          }
          reject(new Error('No sheet with an "AR Balance as of …" column was found in this file.'));
        }).catch(reject);
      });
    }

    function cell(v) {
      if (v === null || v === undefined) return null;
      if (v instanceof Date) {
        if (isNaN(v.getTime())) return null;
        var d = new Date(v.getTime() + 60000);
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
      }
      if (typeof v === 'number' || typeof v === 'boolean') return v;
      return String(v);
    }

    /* ------------------------------------------------- all-clerks splitting */
    function normHeader(h) {
      return String(h == null ? '' : h).replace(/^\uFEFF/, '').replace(/\s+/g, ' ').trim().toUpperCase();
    }

    function officerColumnIndex(headers) {
      for (var i = 0; i < headers.length; i++) if (normHeader(headers[i]) === 'COLLECTION OFFICER') return i;
      return -1;
    }

    function buyerColumnIndex(headers) {
      for (var i = 0; i < headers.length; i++) {
        var h = normHeader(headers[i]);
        if (h.indexOf('BUYER') === 0 && h.indexOf('NAME') !== -1) return i;
      }
      return -1;
    }

    function clerkByCode(code) {
      var want = String(code || '').replace(/\s+/g, ' ').trim().toUpperCase();
      if (!want) return null;
      for (var i = 0; i < state.clerks.length; i++) {
        if (String(state.clerks[i].code || '').replace(/\s+/g, ' ').trim().toUpperCase() === want) return state.clerks[i];
      }
      return null;
    }

    /**
     * Split the workbook into one bucket per clerk using the workbook's
     * "Collection Officer" column. Every row goes to exactly one clerk (unlike
     * posting the whole file once per clerk, which would duplicate blank-code
     * rows). Rows whose code matches no clerk are reported, never imported.
     */
    function groupByClerk(book) {
      var idx = officerColumnIndex(book.headers);
      var nameIdx = buyerColumnIndex(book.headers);
      if (idx < 0) {
        return { groups: [], unassigned: [], missingColumn: true };
      }
      var buckets = {};       // clerk id => {clerk, rows}
      var unassigned = [];
      book.rows.forEach(function (row) {
        var cells = Array.isArray(row.cells) ? row.cells : [];
        var code = String(cells[idx] == null ? '' : cells[idx]).replace(/\s+/g, ' ').trim().toUpperCase();
        var clerk = clerkByCode(code);
        if (!clerk) {
          unassigned.push({
            n: row.n,
            code: code,
            name: nameIdx >= 0 ? String(cells[nameIdx] == null ? '' : cells[nameIdx]) : ''
          });
          return;
        }
        if (!buckets[clerk.id]) buckets[clerk.id] = { clerk: clerk, rows: [] };
        buckets[clerk.id].rows.push(row);
      });
      var groups = Object.keys(buckets).map(function (id) { return buckets[id]; });
      groups.sort(function (a, b) { return String(a.clerk.name).localeCompare(String(b.clerk.name)); });
      return { groups: groups, unassigned: unassigned, missingColumn: false };
    }

    function previewSplit(book, grouped) {
      var tasks = grouped.groups.map(function (g) {
        return api({
          action: 'preview',
          targetOfficerId: g.clerk.id,
          headers: book.headers,
          rows: g.rows
        }).then(function (data) { return { clerk: g.clerk, rows: g.rows, data: data }; });
      });
      return Promise.all(tasks).then(function (results) {
        var merged = {
          cutoff: null,
          summary: { ok: 0, warn: 0, error: 0 },
          otherOfficers: {},
          rows: [],
          split: true,
          clerksUsed: results.length
        };
        results.forEach(function (res) {
          if (!merged.cutoff && res.data && res.data.cutoff) merged.cutoff = res.data.cutoff;
          var sum = (res.data && res.data.summary) || {};
          merged.summary.ok += Number(sum.ok) || 0;
          merged.summary.warn += Number(sum.warn) || 0;
          merged.summary.error += Number(sum.error) || 0;
          ((res.data && res.data.rows) || []).forEach(function (r) {
            r.clerkId = String(res.clerk.id);
            r.clerkName = res.clerk.name;
            r.clerkCode = res.clerk.code || '';
            merged.rows.push(r);
          });
        });
        // Rows that name no known clerk stay visible as errors (never imported).
        merged.summary.error += grouped.unassigned.length;
        grouped.unassigned.forEach(function (u) {
          merged.rows.push({
            n: u.n,
            level: 'error',
            errors: [u.code
              ? 'Collection Officer "' + u.code + '" matches no clerk with that Officer Code — pick a single clerk instead or fix the code.'
              : 'No Collection Officer on this row — set one in the file, or import it for a single clerk.'],
            issues: [], info: [],
            clientName: u.name,
            propertyAddress: '',
            clerkId: '', clerkName: '', clerkCode: ''
          });
        });
        merged.rows.sort(function (a, b) { return (Number(a.n) || 0) - (Number(b.n) || 0); });
        state.groups = results.filter(function (res) { return ((res.data && res.data.rows) || []).length; });
        state.splitUnassigned = grouped.unassigned;
        return merged;
      });
    }

    function startPreview(file) {
      var select = host.querySelector('#aiClerk');
      var target = select ? select.value : '';
      if (!target) {
        status('Choose the clerk who owns these accounts first.', 'error');
        select && select.focus();
        return;
      }
      if (state.busy) return;
      var isSplit = target === '__all__';
      var title = host.querySelector('#aiDropTitle');
      if (title) title.textContent = file.name;
      status('Reading ' + file.name + '…');
      readWorkbook(file).then(function (book) {
        if (!book.rows.length) throw new Error('The file has no data rows below the header.');
        state.payload = { headers: book.headers, rows: book.rows, fileName: file.name };
        state.rows = {};
        state.groups = null;
        state.splitUnassigned = [];
        state.filter = 'all';
        var f = host.querySelector('#aiFilter');
        if (f) f.value = 'all';

        if (isSplit) {
          var grouped = groupByClerk(book);
          if (grouped.missingColumn) {
            throw new Error('This file has no "Collection Officer" column, so it cannot be split by clerk. Choose a single clerk instead.');
          }
          if (!grouped.groups.length) {
            throw new Error('No row names a clerk whose Officer Code matches this file. Choose a single clerk instead.');
          }
          status('Validating ' + book.rows.length + ' row(s) for ' + grouped.groups.length + ' clerk(s)…');
          return previewSplit(book, grouped).then(function (data) {
            state.data = data;
            showPreview(data);
            status('Preview ready — ' + grouped.groups.length + ' clerk(s), ' + (grouped.unassigned.length ? grouped.unassigned.length + ' row(s) without a known officer. ' : '') + 'Review the rows, then confirm the import.', 'ok');
          });
        }

        status('Validating ' + book.rows.length + ' row(s)…');
        return api({
          action: 'preview',
          targetOfficerId: target,
          headers: book.headers,
          rows: book.rows
        }).then(function (data) {
          state.data = data;
          showPreview(data);
          status('Preview ready. Review the rows, then confirm the import.', 'ok');
        });
      }).catch(function (err) {
        state.payload = null;
        state.data = null;
        state.groups = null;
        state.splitUnassigned = [];
        status(err.message, 'error');
      });
    }

    function showPreview(data) {
      var box = host.querySelector('#aiPreview');
      box.hidden = false;
      host.querySelector('#aiCutoff').textContent = (data.cutoff && data.cutoff.label) || '';
      renderSummary();
      renderRows();
      box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function resetPreview() {
      state.payload = null;
      state.data = null;
      state.rows = {};
      state.groups = null;
      state.splitUnassigned = [];
      var box = host.querySelector('#aiPreview');
      if (box) box.hidden = true;
      var file = host.querySelector('#aiFile');
      if (file) file.value = '';
      var title = host.querySelector('#aiDropTitle');
      if (title) title.textContent = 'Click to choose a file, or drop it here';
      status('Import cancelled. Nothing was saved.');
    }

    function rowKey(r) {
      return (r.clerkId ? r.clerkId + ':' : '') + r.n;
    }

    function rowState(r) {
      var key = rowKey(r);
      if (!state.rows[key]) {
        state.rows[key] = {
          include: r.level !== 'error' && !(r.update && r.update.unchanged)
        };
      }
      return state.rows[key];
    }

    function isUpdate(r) { return !!(r.update && !r.update.unchanged); }
    function isUnchanged(r) { return !!(r.update && r.update.unchanged); }

    function visibleRows() {
      var rows = state.data ? state.data.rows : [];
      return rows.filter(function (r) {
        if (state.filter === 'ok') return r.level === 'ok';
        if (state.filter === 'warn') return r.level === 'warn';
        if (state.filter === 'error') return r.level === 'error';
        if (state.filter === 'new') return !r.existingContractId;
        return true;
      });
    }

    function renderSummary() {
      var d = state.data;
      if (!d) return;
      var rows = d.rows || [];
      var picked = rows.filter(function (r) { return r.level !== 'error' && !isUnchanged(r) && rowState(r).include; });
      var balance = picked.reduce(function (s, r) { return s + (Number(r.openingBalance) || 0); }, 0);
      var collected = picked.reduce(function (s, r) { return s + (r.payment ? Number(r.payment.amount) || 0 : 0); }, 0);
      var dupes = rows.filter(function (r) { return r.existingContractId; }).length;
      var upd = picked.filter(isUpdate).length;
      var other = d.otherOfficers || {};
      var otherText = Object.keys(other).map(function (k) { return k + ': ' + other[k]; }).join(', ');
      var clerkCount = {};
      picked.forEach(function (r) { if (r.clerkId) clerkCount[r.clerkId] = 1; });
      var clerkTotal = Object.keys(clerkCount).length;
      var unassigned = (d.split && state.splitUnassigned) ? state.splitUnassigned.length : 0;

      host.querySelector('#aiSummary').innerHTML =
        '<span class="ai-chip ok">' + (d.summary.ok || 0) + ' ready</span>' +
        '<span class="ai-chip warn">' + (d.summary.warn || 0) + ' to check</span>' +
        '<span class="ai-chip bad">' + (d.summary.error || 0) + ' can\'t import</span>' +
        (dupes ? '<span class="ai-chip">' + dupes + ' already in the system</span>' : '') +
        (upd ? '<span class="ai-chip warn">' + upd + ' to update</span>' : '') +
        (d.split ? '<span class="ai-chip">' + clerkTotal + ' clerk' + (clerkTotal === 1 ? '' : 's') + ' selected</span>' : '') +
        (unassigned ? '<span class="ai-chip bad">' + unassigned + ' row(s) without a known Collection Officer</span>' : '') +
        (otherText ? '<span class="ai-chip">Other officers skipped — ' + esc(otherText) + '</span>' : '') +
        '<span class="ai-chip">' + picked.length + ' selected</span>';

      host.querySelector('#aiReconGrid').innerHTML =
        '<div><span>Accounts to import</span><strong>' + picked.length + '</strong></div>' +
        (d.split ? '<div><span>Clerks</span><strong>' + clerkTotal + '</strong></div>' : '') +
        '<div><span>AR balance</span><strong>' + php(balance) + '</strong></div>' +
        '<div><span>Collections</span><strong>' + php(collected) + '</strong></div>' +
        '<div><span>Cutoff</span><strong>' + esc((d.cutoff && d.cutoff.label) || '—') + '</strong></div>';
    }

    function renderRows() {
      var body = host.querySelector('#aiBody');
      if (!body || !state.data) return;
      var list = visibleRows();
      if (!list.length) {
        body.innerHTML = '<tr><td colspan="10" class="ai-empty">No rows match this filter.</td></tr>';
        return;
      }
      body.innerHTML = list.map(function (r) {
        var st = rowState(r);
        var unchanged = isUnchanged(r);
        var disabled = r.level === 'error' || unchanged;
        var badge = unchanged ? '<span class="ai-badge muted">No change</span>'
          : isUpdate(r) ? '<span class="ai-badge warn">Update</span>'
          : r.level === 'error' ? '<span class="ai-badge bad">Can\'t import</span>'
          : r.level === 'warn' ? '<span class="ai-badge warn">Check</span>'
          : '<span class="ai-badge ok">Ready</span>';
        if (r.existingContractId && !unchanged) badge += ' <span class="ai-badge">In system</span>';
        var notes = (r.errors || []).concat(r.issues || [], r.info || []).join(' ');
        if (r.needsMonthly) notes = (notes + ' Needs monthly amount.').trim();
        var clerkTag = '';
        if (state.data && state.data.split) {
          clerkTag = r.clerkId
            ? ' <span class="ai-badge">' + esc(r.clerkName) + (r.clerkCode ? ' · ' + esc(r.clerkCode) : '') + '</span>'
            : ' <span class="ai-badge bad">No clerk</span>';
        }
        return '<tr class="' + (r.level === 'error' ? 'ai-row-error' : '') + '">' +
          '<td><input type="checkbox" data-row="' + esc(rowKey(r)) + '"' + (st.include && !disabled ? ' checked' : '') + (disabled ? ' disabled' : '') + ' aria-label="Include row ' + r.n + '"></td>' +
          '<td>' + r.n + '</td>' +
          '<td>' + badge + '</td>' +
          '<td><strong>' + esc(r.clientName || '(no buyer)') + '</strong>' + clerkTag + '<div class="ai-sub">' + esc(r.propertyAddress || '—') + (r.legacyCode ? ' · ' + esc(r.legacyCode) : '') + '</div></td>' +
          '<td>' + (r.openingBalance == null ? '—' : php(r.openingBalance)) + '</td>' +
          '<td>' + (r.monthly ? php(r.monthly) : '—') + '</td>' +
          '<td>' + (r.terms || '—') + '</td>' +
          '<td>' + esc(r.firstDue || '—') + '</td>' +
          '<td>' + (r.payment ? php(r.payment.amount) : '—') + '</td>' +
          '<td class="ai-notes">' + esc(notes || '—') + '</td>' +
        '</tr>';
      }).join('');
      body.querySelectorAll('input[data-row]').forEach(function (box) {
        box.addEventListener('change', function () {
          var key = box.getAttribute('data-row');
          var row = (state.data.rows || []).filter(function (r) { return rowKey(r) === key; })[0];
          if (row) rowState(row).include = box.checked;
          renderSummary();
        });
      });
    }

    function overridesFor(rows) {
      var o = {};
      (rows || []).forEach(function (r) {
        o[r.n] = {
          include: r.level !== 'error' && !isUnchanged(r) && !!rowState(r).include,
          email: r.email || '',
          phone: r.phone || ''
        };
      });
      return o;
    }

    function hasSelected(r) {
      return r.level !== 'error' && !isUnchanged(r) && !!rowState(r).include;
    }

    function commitSplit() {
      var groups = (state.groups || []).filter(function (g) {
        return ((g.data && g.data.rows) || []).some(hasSelected);
      });
      if (!groups.length) {
        status('Select at least one importable row.', 'error');
        return Promise.resolve();
      }
      var results = [];
      var chain = Promise.resolve();
      groups.forEach(function (g) {
        chain = chain.then(function () {
          var rows = (g.data.rows || []).filter(hasSelected);
          status('Importing ' + rows.length + ' row' + (rows.length === 1 ? '' : 's') + ' for ' + g.clerk.name + '…');
          return api({
            action: 'commit',
            targetOfficerId: g.clerk.id,
            fileName: state.payload.fileName,
            headers: state.payload.headers,
            rows: g.rows,
            overrides: overridesFor(g.data.rows),
            reconciled: true
          }).then(function (data) {
            results.push({ clerk: g.clerk, data: data });
          }).catch(function (err) {
            results.push({ clerk: g.clerk, error: err });
          });
        });
      });
      return chain.then(function () {
        var ok = results.filter(function (r) { return r.data; });
        var failed = results.filter(function (r) { return r.error; });
        var totals = { imported: 0, updated: 0, payments: 0, skipped: 0, rejected: 0 };
        ok.forEach(function (r) {
          totals.imported += Number(r.data.imported) || 0;
          totals.updated += Number(r.data.updated) || 0;
          totals.payments += Number(r.data.payments) || 0;
          totals.skipped += Number(r.data.skipped) || 0;
          totals.rejected += Number(r.data.rejected) || 0;
        });
        var parts = [];
        if (totals.imported) parts.push(totals.imported + ' new account' + (totals.imported === 1 ? '' : 's'));
        if (totals.updated) parts.push(totals.updated + ' updated');
        if (totals.payments) parts.push(totals.payments + ' payment' + (totals.payments === 1 ? '' : 's'));
        if (totals.skipped) parts.push(totals.skipped + ' skipped');
        if (totals.rejected) parts.push(totals.rejected + ' rejected');
        var clerkNames = ok.map(function (r) { return r.clerk.name; }).join(', ');
        var msg = ok.length
          ? 'Import complete for ' + ok.length + ' clerk' + (ok.length === 1 ? '' : 's') + ' (' + clerkNames + '): '
            + (parts.join(', ') || 'nothing to save') + '. The accounts are now on their dashboards.'
          : 'Nothing was imported.';
        loadHistory();
        if (failed.length) {
          // Keep the preview open so the failed rows can be retried. Rows that
          // already committed are unticked (and would be no-change updates if
          // sent again anyway).
          ok.forEach(function (res) {
            var g = (state.groups || []).filter(function (x) { return String(x.clerk.id) === String(res.clerk.id); })[0];
            if (g) (g.data.rows || []).forEach(function (r) { if (r.level !== 'error') rowState(r).include = false; });
          });
          if (onImported) onImported({ clerkIds: ok.map(function (r) { return String(r.clerk.id); }) });
          if (state.data) { renderRows(); renderSummary(); }
          var names = failed.map(function (r) { return r.clerk.name + ': ' + (r.error.message || 'failed'); }).join(' | ');
          status(msg + ' Failed — ' + names, 'error');
          toast('Some clerks were not imported: ' + names, 'info');
        } else {
          resetPreview();
          status(msg, 'ok');
          toast(msg, 'success');
          if (onImported) onImported({ clerkIds: ok.map(function (r) { return String(r.clerk.id); }) });
        }
      });
    }

    function commit() {
      if (state.busy || !state.data || !state.payload) return;
      var target = host.querySelector('#aiClerk').value;
      if (!target) { status('Choose the clerk who owns these accounts first.', 'error'); return; }
      var picked = (state.data.rows || []).filter(hasSelected);
      if (!picked.length) {
        status('Select at least one importable row.', 'error');
        return;
      }
      var btn = host.querySelector('#aiCommit');
      state.busy = true;
      btn.disabled = true;
      var label = btn.innerHTML;
      btn.innerHTML = 'Importing…';
      status('Saving to the database…');

      var work;
      if (target === '__all__') {
        work = commitSplit();
      } else {
        work = api({
          action: 'commit',
          targetOfficerId: target,
          fileName: state.payload.fileName,
          headers: state.payload.headers,
          rows: state.payload.rows,
          overrides: overridesFor(state.data.rows),
          reconciled: true
        }).then(function (data) {
          var msg = data.message || 'Import completed.';
          resetPreview();
          loadHistory();
          status(msg, 'ok');
          toast(msg, 'success');
          if (onImported) onImported({ clerkIds: [String(target)] });
        });
      }

      work.catch(function (err) {
        var msg = err.message || 'The import failed.';
        if (err.data && err.data.problems) msg += ' ' + err.data.problems.slice(0, 3).join(' ');
        status(msg, 'error');
        toast(msg, 'info');
      }).then(function () {
        state.busy = false;
        btn.disabled = false;
        btn.innerHTML = label;
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
          try { window.lucide.createIcons(); } catch (e) { /* ignore */ }
        }
      });
    }
function openReview(h) {
  var old = host.querySelector('#aiReview');
  if (old) old.remove();
  var box = document.createElement('div');
  box.id = 'aiReview';
  box.className = 'modal-overlay visible';
  box.innerHTML = '<div class="inv-modal" style="max-width:900px;">' +
    '<div class="inv-modal-head"><h3>Batch #' + h.batchId + ' · ' + esc(h.officerName) + '</h3>' +
    '<button type="button" class="inv-modal-close">&times;</button></div>' +
    '<div class="inv-modal-body"></div></div>';
  host.appendChild(box);
  var body = box.querySelector('.inv-modal-body');
  box.querySelector('.inv-modal-close').onclick = function () { box.remove(); };

  function call(data) {
    return api(Object.assign({ targetOfficerId: h.officerId }, data));
  }

  function list() {
    body.textContent = 'Loading…';
    call({ action: 'batch_accounts', batchId: h.batchId }).then(function (res) {
      if (!res.accounts.length) { body.textContent = 'No new accounts in this batch.'; return; }
      var open = res.batch.status === 'FOR_VERIFICATION';
      body.innerHTML = '<div class="table-scroll"><table class="data-table" style="min-width:700px;">' +
        '<thead><tr><th>Buyer</th><th>Property</th><th>Balance</th><th>Monthly</th><th>First due</th><th></th></tr></thead><tbody>' +
        res.accounts.map(function (a, i) {
          return '<tr><td>' + esc(a.clientName) + '</td><td>' + esc(a.propertyAddress) + '</td><td>' + php(a.balance) +
            '</td><td>' + php(a.monthly) + '</td><td>' + esc(a.firstDue) + '</td><td>' +
            (open || a.needsMonthly ? '<button type="button" class="btn-secondary" data-i="' + i + '">Edit</button>' : 'Locked') +
            '</td></tr>';
        }).join('') + '</tbody></table></div>';
      body.querySelectorAll('[data-i]').forEach(function (b) {
        b.onclick = function () { form(res.accounts[b.getAttribute('data-i')]); };
      });
    }).catch(function (err) { body.textContent = err.message; });
  }

  function form(a) {
    var fields = [['clientName', 'Buyer name'], ['project', 'Project'], ['phase', 'Phase'], ['block', 'Block'],
      ['lot', 'Lot'], ['balance', 'Balance', 'number'], ['monthly', 'Monthly', 'number'],
      ['firstDue', 'First due', 'date'], ['email', 'Email', 'email'], ['phone', 'Cellphone']];
    body.innerHTML = '<div class="inv-form-grid">' + fields.map(function (f) {
      return '<div class="inv-form-group"><label>' + f[1] + '</label><input data-f="' + f[0] + '" type="' +
        (f[2] || 'text') + '" step="0.01" value="' + esc(a[f[0]]) + '"></div>';
    }).join('') + '</div><p class="ai-status" role="status"></p>' +
      '<button type="button" class="btn-cancel-inv">Back</button> <button type="button" class="btn-save-inv">Save</button>';

    var save = body.querySelector('.btn-save-inv');
    var msg = body.querySelector('.ai-status');
    body.querySelector('.btn-cancel-inv').onclick = list;
    save.onclick = function () {
      var changed = {};
      body.querySelectorAll('[data-f]').forEach(function (input) {
        if (input.value !== input.defaultValue) changed[input.getAttribute('data-f')] = input.value;
      });
      save.disabled = true;
      call({ action: 'update_account', contractId: a.contractId, fields: changed }).then(function (res) {
        toast(res.message);
        if (onImported) onImported({ clerkIds: [String(h.officerId)] });
        list();
      }).catch(function (err) {
        msg.textContent = err.message;
        msg.className = 'ai-status error';
        save.disabled = false;
      });
    };
  }

  list();
}
    render();
    return {
      refresh: function () {
        loadClerks();
        loadHistory();
      }
    };
  }

  window.IHCAdminImport = { mount: mount };
})();
