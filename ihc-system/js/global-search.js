/* ============================================================
   IHC Global Search  (shared by admin + clerk dashboards)
   ------------------------------------------------------------
   IHCGlobalSearch.mount({
     input:    <input> element (the header search box),
     getItems: () => array of account rows (read fresh on every keystroke),
     onSelect: (row) => void   // click / Enter on a result
     onQuery:  (text) => void  // optional, fires on every change (live-filter a table)
     placeholder: optional string
   })

   - Matches client name, contract / account ID (IHC-14, CON-14 or just 14),
     Excel/legacy code, property, email, phone and clerk, plus — when a row
     carries them — account status/class, payment status/label/type, amount due
     and outstanding balance (raw or grouped: 50000 / 50,000.00), and due date
     in ISO, US and long forms (2026-12-15, Dec 15 2026).
   - Multi-word search: every word must match somewhere ("juan phase 2").
   - Null-safe: a row with a missing field never breaks the search.
   - Dropdown shows the top matches; arrows + Enter + Esc work.
   ============================================================ */
(function (global) {
  'use strict';

  var MAX_RESULTS = 8;
  var DEBOUNCE_MS = 120;
  var styleInjected = false;

  function norm(v) {
    return String(v == null ? '' : v).toLowerCase().trim();
  }

  function esc(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
    });
  }

  // "CON-0014", "IHC-14", "con 14", "#14"  ->  "14"
  function idDigits(v) {
    var m = String(v == null ? '' : v).match(/(\d+)\s*$/);
    return m ? String(parseInt(m[1], 10)) : '';
  }

  // "50000", "50000.00" and "50,000.00" all match an amount due / outstanding
  // balance of 50000, however the user types it.
  function moneyText(v) {
    if (v == null || v === '') return '';
    var n = Number(v);
    if (!isFinite(n)) return String(v);
    var fixed = n.toFixed(2);
    var grouped = fixed.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return String(n) + ' | ' + fixed + ' | ' + grouped;
  }

  var MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December'];

  // Due dates arrive as Date objects (clerk) or 'YYYY-MM-DD' strings (admin);
  // index every form a user might type: 2026-12-15, 12/15/2026, Dec 15 2026.
  function dateText(v) {
    if (v == null || v === '') return '';
    var d = null;
    if (v instanceof Date) d = isNaN(v.getTime()) ? null : v;
    if (!d) {
      var m = String(v).match(/^(\d{4})-(\d{2})-(\d{2})/);
      if (m) d = new Date(+m[1], +m[2] - 1, +m[3]);
      else { var parsed = new Date(v); d = isNaN(parsed.getTime()) ? null : parsed; }
    }
    if (!d) return String(v);
    var mm = String(d.getMonth() + 1).padStart(2, '0');
    var dd = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + mm + '-' + dd +
      ' | ' + mm + '/' + dd + '/' + d.getFullYear() +
      ' | ' + MONTHS_SHORT[d.getMonth()] + ' ' + d.getDate() + ' ' + d.getFullYear() +
      ' | ' + MONTHS_LONG[d.getMonth()] + ' ' + d.getDate() + ' ' + d.getFullYear() +
      ' | ' + String(v);
  }

  // One lowercase haystack per row (cached on a WeakMap so 1,300+ rows stay fast).
  var cache = typeof WeakMap === 'function' ? new WeakMap() : null;
  function haystack(row) {
    if (cache && cache.has(row)) return cache.get(row);
    var digits = idDigits(row.contractId != null ? row.contractId : row.id);
    var parts = [
      row.client, row.name, row.id, row.accountCode, row.legacyCode, row.contractId,
      row.property, row.email, row.phone, row.clerk,
      // Displayed ledger columns (present on clerk + admin rows): account
      // status/class, payment status/label/type, amounts, due date.
      row.accountStatus, row.accountClass, row.status, row.statusLabel,
      row.paymentType, row.paymentKind,
      moneyText(row.outstanding), moneyText(row.outstandingBalance), moneyText(row.balance),
      moneyText(row.amount), moneyText(row.amountDue), moneyText(row.nextAmount),
      dateText(row.dueDate), dateText(row.nextDueDate),
      digits ? ('ihc-' + digits + ' con-' + digits) : ''
    ];
    var text = parts.map(norm).filter(Boolean).join(' | ');
    if (cache) cache.set(row, text);
    return text;
  }

  function matches(row, query) {
    var q = norm(query);
    if (!q) return true;
    var hay = haystack(row);
    var words = q.split(/\s+/);
    for (var i = 0; i < words.length; i++) {
      if (hay.indexOf(words[i]) === -1) return false;
    }
    return true;
  }

  // Rank: exact id > name starts with > anything else.
  function score(row, query) {
    var q = norm(query);
    var name = norm(row.client || row.name);
    var id = norm(row.id);
    var code = norm(row.accountCode);
    if (id === q || code === q || idDigits(row.id) === q) return 0;
    if (name.indexOf(q) === 0) return 1;
    if (name.indexOf(q) > -1) return 2;
    return 3;
  }

  function injectStyle() {
    if (styleInjected) return;
    styleInjected = true;
    var css = [
      '.ihc-gs-panel{position:absolute;top:calc(100% + 6px);right:0;width:420px;max-width:92vw;max-height:420px;overflow:auto;',
      'background:var(--bg-card,#fff);border:1px solid var(--border,#e2e8f0);border-radius:10px;',
      'box-shadow:0 10px 25px rgba(0,0,0,.14);z-index:1200;display:none;}',
      '.ihc-gs-panel.open{display:block;}',
      '.ihc-gs-head{padding:8px 12px;font-size:11px;color:var(--text-muted,#94a3b8);border-bottom:1px solid var(--border-light,#f1f5f9);}',
      '.ihc-gs-item{display:flex;flex-direction:column;gap:2px;padding:9px 12px;cursor:pointer;border-bottom:1px solid var(--border-light,#f1f5f9);}',
      '.ihc-gs-item:last-child{border-bottom:0;}',
      '.ihc-gs-item:hover,.ihc-gs-item.active{background:var(--bg-input,#f8fafc);}',
      '.ihc-gs-top{display:flex;justify-content:space-between;gap:10px;align-items:baseline;}',
      '.ihc-gs-name{font-size:13px;font-weight:600;color:var(--text-primary,#0f172a);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}',
      '.ihc-gs-id{font-size:11px;font-weight:600;color:var(--accent-blue,#3b82f6);white-space:nowrap;}',
      '.ihc-gs-sub{font-size:11px;color:var(--text-secondary,#64748b);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}',
      '.ihc-gs-empty{padding:18px 12px;font-size:12px;color:var(--text-secondary,#64748b);text-align:center;}',
      '.ihc-gs-clear{position:absolute;right:8px;top:50%;transform:translateY(-50%);border:0;background:transparent;',
      'color:var(--text-muted,#94a3b8);cursor:pointer;font-size:16px;line-height:1;padding:2px 6px;display:none;}',
      '.ihc-gs-clear.show{display:block;}',
      '.ihc-gs-clear:hover{color:var(--text-primary,#0f172a);}',
      '@media (max-width:640px){.ihc-gs-panel{position:fixed;left:8px;right:8px;top:64px;width:auto;max-width:none;}}'
    ].join('');
    var el = document.createElement('style');
    el.setAttribute('data-ihc-global-search', '1');
    el.textContent = css;
    document.head.appendChild(el);
  }

  function mount(opts) {
    opts = opts || {};
    var input = opts.input;
    if (!input || input._ihcGlobalSearch) return input && input._ihcGlobalSearch;
    injectStyle();

    var getItems = typeof opts.getItems === 'function' ? opts.getItems : function () { return []; };
    var wrap = input.closest('.header-search') || input.parentElement;
    if (getComputedStyle(wrap).position === 'static') wrap.style.position = 'relative';
    if (opts.placeholder) input.setAttribute('placeholder', opts.placeholder);
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('aria-label', 'Search accounts');

    var panel = document.createElement('div');
    panel.className = 'ihc-gs-panel';
    panel.setAttribute('role', 'listbox');
    wrap.appendChild(panel);

    var clearBtn = document.createElement('button');
    clearBtn.type = 'button';
    clearBtn.className = 'ihc-gs-clear';
    clearBtn.setAttribute('aria-label', 'Clear search');
    clearBtn.innerHTML = '&times;';
    wrap.appendChild(clearBtn);

    var results = [];
    var activeIdx = -1;
    var timer = null;

    function close() {
      panel.classList.remove('open');
      activeIdx = -1;
    }

    function setActive(i) {
      var nodes = panel.querySelectorAll('.ihc-gs-item');
      nodes.forEach(function (n) { n.classList.remove('active'); });
      if (i < 0 || i >= nodes.length) { activeIdx = -1; return; }
      activeIdx = i;
      nodes[i].classList.add('active');
      nodes[i].scrollIntoView({ block: 'nearest' });
    }

    function pick(i) {
      var row = results[i];
      if (!row) return;
      close();
      if (typeof opts.onSelect === 'function') opts.onSelect(row);
    }

    function render() {
      var q = input.value;
      clearBtn.classList.toggle('show', !!q);
      if (!norm(q)) { close(); return; }

      var items = [];
      try { items = getItems() || []; } catch (e) { items = []; }
      var all = items.filter(function (r) { return r && matches(r, q); });
      all.sort(function (a, b) { return score(a, q) - score(b, q); });
      results = all.slice(0, MAX_RESULTS);

      if (!results.length) {
        panel.innerHTML = '<div class="ihc-gs-empty">No account matches \u201c' + esc(q.trim()) + '\u201d</div>';
      } else {
        panel.innerHTML =
          '<div class="ihc-gs-head">' + all.length + ' match' + (all.length === 1 ? '' : 'es') +
          (all.length > MAX_RESULTS ? ' \u2022 showing top ' + MAX_RESULTS : '') +
          ' \u2022 click to open SOA</div>' +
          results.map(function (r, i) {
            var sub = [r.property, r.clerk].filter(Boolean).join(' \u2022 ');
            return '<div class="ihc-gs-item" role="option" data-i="' + i + '">' +
              '<div class="ihc-gs-top"><span class="ihc-gs-name">' + esc(r.client || r.name || '(no name)') + '</span>' +
              '<span class="ihc-gs-id">' + esc(r.id || r.accountCode || '') + '</span></div>' +
              '<div class="ihc-gs-sub">' + esc(sub || r.email || '') + '</div></div>';
          }).join('');
      }
      panel.classList.add('open');
      activeIdx = -1;
    }

    function onChange() {
      render();
      if (typeof opts.onQuery === 'function') opts.onQuery(input.value);
    }

    input.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(onChange, DEBOUNCE_MS);
    });

    input.addEventListener('focus', function () { if (norm(input.value)) render(); });

    input.addEventListener('keydown', function (e) {
      var open = panel.classList.contains('open');
      if (e.key === 'ArrowDown' && open) { e.preventDefault(); setActive(Math.min(activeIdx + 1, results.length - 1)); }
      else if (e.key === 'ArrowUp' && open) { e.preventDefault(); setActive(Math.max(activeIdx - 1, 0)); }
      else if (e.key === 'Enter') {
        if (open && results.length) { e.preventDefault(); pick(activeIdx >= 0 ? activeIdx : 0); }
      } else if (e.key === 'Escape') {
        if (open) close();
        else if (input.value) { input.value = ''; onChange(); }
      }
    });

    panel.addEventListener('mousedown', function (e) {
      // mousedown (not click) so the input doesn't blur and close the panel first
      var item = e.target.closest('.ihc-gs-item');
      if (!item) return;
      e.preventDefault();
      pick(Number(item.getAttribute('data-i')));
    });

    clearBtn.addEventListener('click', function () {
      input.value = '';
      onChange();
      input.focus();
    });

    document.addEventListener('mousedown', function (e) {
      if (!wrap.contains(e.target)) close();
    });

    var api = {
      matches: matches,
      refresh: render,
      clear: function () { input.value = ''; onChange(); }
    };
    input._ihcGlobalSearch = api;
    return api;
  }

  global.IHCGlobalSearch = { mount: mount, matches: matches, idDigits: idDigits };
})(window);
