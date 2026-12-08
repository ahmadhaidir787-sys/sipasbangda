/*
 * SIPAS-BANGDA - Dropdown yang bisa diketik (searchable select).
 *
 * Semua <select> otomatis menjadi kolom isian: klik lalu ketik untuk menyaring pilihan,
 * pakai panah atas/bawah + Enter, atau klik pilihan. <select> asli tetap ada (tersembunyi)
 * sebagai sumber nilai, sehingga form, validasi "required", dan onchange tetap berfungsi.
 *
 * Opt-out: tambahkan atribut data-no-search pada <select> tertentu.
 */
(function () {
  'use strict';
  if (window.__searchableSelectLoaded) return;
  window.__searchableSelectLoaded = true;

  var css = [
    '.ss-wrap{position:relative;display:block;width:100%;min-width:0}',
    '.ss-wrap>select{position:absolute!important;left:0;top:0;width:100%!important;height:100%!important;opacity:0!important;pointer-events:none!important;margin:0!important}',
    ':where(.ss-input){height:45px;padding:0 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;font-size:14px;background:#fff;color:#1e293b}',
    '.ss-wrap .ss-input{width:100%;box-sizing:border-box;padding-right:48px;text-overflow:ellipsis;cursor:text;outline:none}',
    '.ss-wrap .ss-input::placeholder{color:#94a3b8;opacity:1}',
    '.ss-wrap .ss-input:focus,.ss-wrap.ss-open .ss-input{border-color:#3b82f6!important;box-shadow:0 0 0 1px #3b82f6!important;outline:none}',
    '.ss-caret{position:absolute;right:0;top:8px;bottom:8px;width:40px;border-left:1px solid #cbd5e1;display:flex;align-items:center;justify-content:center;pointer-events:none;color:#475569}',
    '.ss-caret svg{width:18px;height:18px;display:block}',
    '.ss-list{font-weight:400;display:none;position:absolute;left:0;right:0;top:calc(100% + 8px);z-index:3000;max-height:240px;overflow-y:auto;margin:0;padding:6px 0;list-style:none;background:#fff;border:1px solid #e2e8f0;border-radius:8px;box-shadow:0 12px 28px rgba(15,23,42,.16);font-size:13.5px;text-align:left;scrollbar-width:thin;scrollbar-color:#94a3b8 transparent}',
    '.ss-list::-webkit-scrollbar{width:8px}',
    '.ss-list::-webkit-scrollbar-thumb{background:#94a3b8;border-radius:8px}',
    '.ss-wrap.ss-up .ss-list{top:auto;bottom:calc(100% + 8px)}',
    '.ss-wrap.ss-open .ss-list{display:block}',
    '.ss-list li{padding:10px 12px;cursor:pointer;line-height:1.4;color:#1e293b;font-weight:400;white-space:normal;overflow-wrap:anywhere}',
    '.ss-list li.ss-active{background:#dbeafe}',
    '.ss-list li.ss-sel{font-weight:700;color:#1d4ed8}',
    '.ss-list li.ss-dis{color:#94a3b8;cursor:not-allowed}',
    '.ss-list li.ss-grp{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.5px;color:#64748b;cursor:default;padding:8px 12px 3px}',
    '.ss-list li.ss-none{color:#64748b;cursor:default}'
  ].join('\n');

  var styleEl = document.createElement('style');
  styleEl.textContent = css;
  document.head.appendChild(styleEl);

  var COPY_PROPS = ['height', 'fontSize', 'fontFamily', 'fontWeight', 'lineHeight', 'color', 'backgroundColor',
    'borderTopWidth', 'borderTopStyle', 'borderTopColor', 'borderRadius', 'paddingTop', 'paddingBottom', 'paddingLeft'];
  var LAYOUT_PROPS = ['flex', 'width', 'minWidth', 'maxWidth', 'margin', 'alignSelf'];

  function enhance(sel) {
    if (!sel || sel.tagName !== 'SELECT' || sel.dataset.ssDone) return;
    if (sel.multiple || sel.size > 1 || sel.hasAttribute('data-no-search')) return;
    sel.dataset.ssDone = '1';

    // Gaya tata letak inline (mis. flex:1; min-width:320px) dipindah ke pembungkus
    var wrap = document.createElement('div');
    wrap.className = 'ss-wrap';
    LAYOUT_PROPS.forEach(function (p) {
      if (sel.style[p]) { wrap.style[p] = sel.style[p]; sel.style[p] = ''; }
    });

    // Salin gaya <select> asli SEKARANG (sebelum dipindah ke pembungkus), karena getComputedStyle bersifat "hidup"
    var snap = null;
    if (sel.offsetParent !== null) {
      var cs = window.getComputedStyle(sel);
      snap = {};
      COPY_PROPS.concat(['borderTopStyle', 'borderTopWidth', 'borderTopColor']).forEach(function (p) { snap[p] = cs[p]; });
    }

    sel.parentNode.insertBefore(wrap, sel);
    wrap.appendChild(sel);
    sel.tabIndex = -1;

    var input = document.createElement('input');
    input.type = 'text';
    input.className = 'ss-input' + (sel.className ? ' ' + sel.className : '');
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('spellcheck', 'false');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-autocomplete', 'list');
    if (snap) {
      COPY_PROPS.forEach(function (p) {
        var v = snap[p];
        if (!v || v === 'auto' || v === 'normal') return;
        // latar bawaan browser (abu-abu) / transparan jangan disalin: kolom ketik tetap putih
        if (p === 'backgroundColor' && (v === 'rgb(239, 239, 239)' || v === 'rgba(0, 0, 0, 0)' || v === 'transparent')) return;
        input.style[p] = v;
      });
      input.style.borderStyle = snap.borderTopStyle;
      input.style.borderWidth = snap.borderTopWidth;
      input.style.borderColor = snap.borderTopColor;
    }
    input.style.paddingRight = '48px';
    input.style.fontWeight = '500';

    var caret = document.createElement('span');
    caret.className = 'ss-caret';
    caret.setAttribute('aria-hidden', 'true');
    caret.innerHTML = '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 8l5 5 5-5"/></svg>';

    var list = document.createElement('ul');
    list.className = 'ss-list';
    list.setAttribute('role', 'listbox');

    wrap.appendChild(input);
    wrap.appendChild(caret);
    wrap.appendChild(list);

    var items = [];   // {li, opt}
    var active = -1;
    var opened = false;
    var suppressOpen = false;

    function currentText() {
      var o = sel.options[sel.selectedIndex];
      return o ? o.text.trim() : '';
    }

    // Pilihan kosong bertuliskan "-- Pilih ... --" / "Pilih ..." ditampilkan sebagai teks petunjuk abu-abu
    function isPlaceholderOpt(o) {
      return !!o && o.value === '' && /^\s*[-\u2013\u2014]|pilih/i.test(o.text);
    }
    function cleanPlaceholder(t) {
      return t.replace(/^[\s\-\u2013\u2014]+|[\s\-\u2013\u2014.\u2026]+$/g, '') + '...';
    }

    function sync() {
      var o = sel.options[sel.selectedIndex];
      if (isPlaceholderOpt(o)) {
        input.value = '';
        input.placeholder = cleanPlaceholder(o.text);
      } else {
        input.value = currentText();
        input.placeholder = 'Ketik untuk mencari...';
      }
      input.disabled = sel.disabled;
    }

    function setActive(i, scroll) {
      if (active >= 0 && items[active]) items[active].li.classList.remove('ss-active');
      active = i;
      if (active >= 0 && items[active]) {
        items[active].li.classList.add('ss-active');
        if (scroll !== false) items[active].li.scrollIntoView({ block: 'nearest' });
      }
    }

    function build(filter) {
      list.innerHTML = '';
      items = [];
      var tokens = (filter || '').toLowerCase().split(/\s+/).filter(Boolean);
      var nodes = sel.querySelectorAll('option, optgroup');
      var pendingGroup = null;
      var selectedIdx = -1;

      Array.prototype.forEach.call(nodes, function (n) {
        if (n.tagName === 'OPTGROUP') { pendingGroup = n.label; return; }
        var text = n.text.trim();
        var low = text.toLowerCase();
        if (!tokens.every(function (t) { return low.indexOf(t) !== -1; })) return;
        if (pendingGroup && n.parentNode.tagName === 'OPTGROUP') {
          var g = document.createElement('li');
          g.className = 'ss-grp';
          g.textContent = pendingGroup;
          list.appendChild(g);
          pendingGroup = null;
        }
        var li = document.createElement('li');
        li.setAttribute('role', 'option');
        li.textContent = text !== '' ? text : '\u00a0';
        if (n.disabled) li.classList.add('ss-dis');
        if (n.selected) { if (!isPlaceholderOpt(n)) li.classList.add('ss-sel'); selectedIdx = items.length; }
        items.push({ li: li, opt: n });
        list.appendChild(li);
      });

      if (!items.length) {
        var none = document.createElement('li');
        none.className = 'ss-none';
        none.textContent = 'Tidak ada hasil';
        list.appendChild(none);
      }

      var first = -1;
      for (var i = 0; i < items.length; i++) { if (!items[i].opt.disabled) { first = i; break; } }
      active = -1;
      setActive(tokens.length ? first : (selectedIdx >= 0 ? selectedIdx : first), true);
    }

    function openList(filter) {
      if (sel.disabled) return;
      build(filter);
      wrap.classList.add('ss-open');
      input.setAttribute('aria-expanded', 'true');
      opened = true;
      // buka ke atas bila ruang di bawah sempit
      wrap.classList.remove('ss-up');
      var r = wrap.getBoundingClientRect();
      var below = window.innerHeight - r.bottom;
      if (below < 220 && r.top > below) wrap.classList.add('ss-up');
      if (active >= 0 && items[active]) items[active].li.scrollIntoView({ block: 'nearest' });
    }

    function closeList() {
      wrap.classList.remove('ss-open');
      input.setAttribute('aria-expanded', 'false');
      opened = false;
    }

    function choose(opt) {
      if (!opt || opt.disabled) return;
      var changed = sel.value !== opt.value;
      opt.selected = true;
      sel.value = opt.value;
      sync();
      closeList();
      if (changed) sel.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function move(delta) {
      if (!opened) { openList(''); return; }
      if (!items.length) return;
      var i = active;
      for (var n = 0; n < items.length; n++) {
        i = (i + delta + items.length) % items.length;
        if (!items[i].opt.disabled) break;
      }
      setActive(i, true);
    }

    input.addEventListener('focus', function () {
      sync();
      if (suppressOpen) { suppressOpen = false; return; }
      openList('');
      try { input.select(); } catch (e) {}
    });
    input.addEventListener('click', function () {
      if (!opened) { openList(''); try { input.select(); } catch (e) {} }
    });
    input.addEventListener('input', function () { openList(input.value); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
      else if (e.key === 'Enter') {
        if (opened) { e.preventDefault(); if (active >= 0 && items[active]) choose(items[active].opt); }
      }
      else if (e.key === 'Escape') { if (opened) { e.preventDefault(); closeList(); sync(); } }
    });
    input.addEventListener('blur', function () {
      // Teks yang diketik persis sama dengan salah satu pilihan -> dianggap dipilih; selain itu kembali ke pilihan semula
      var typed = input.value.trim().toLowerCase();
      var match = null;
      if (typed !== '' && typed !== currentText().toLowerCase()) {
        Array.prototype.forEach.call(sel.options, function (o) {
          if (!match && !o.disabled && o.text.trim().toLowerCase() === typed) match = o;
        });
      }
      closeList();
      if (match) choose(match); else sync();
    });

    // mousedown (bukan click) agar input tidak kehilangan fokus sebelum pilihan terbaca
    list.addEventListener('mousedown', function (e) {
      e.preventDefault();
      var li = e.target.closest ? e.target.closest('li') : null;
      if (!li) return;
      for (var i = 0; i < items.length; i++) {
        if (items[i].li === li) { choose(items[i].opt); input.blur(); return; }
      }
    });
    list.addEventListener('mousemove', function (e) {
      var li = e.target.closest ? e.target.closest('li') : null;
      if (!li) return;
      for (var i = 0; i < items.length; i++) {
        if (items[i].li === li) { if (i !== active) setActive(i, false); return; }
      }
    });

    // Fokus ke <select> asli (klik label, pesan validasi "required") dialihkan ke kolom ketik
    sel.addEventListener('focus', function () { input.focus(); });
    sel.addEventListener('change', sync);
    if (sel.form) sel.form.addEventListener('reset', function () { setTimeout(sync, 0); });

    sync();
    if (sel.hasAttribute('autofocus')) { suppressOpen = true; input.focus(); }
  }

  function enhanceAll(root) {
    var scope = root && root.querySelectorAll ? root : document;
    Array.prototype.forEach.call(scope.querySelectorAll('select'), enhance);
  }

  function init() {
    enhanceAll(document);
    // dropdown yang ditambahkan belakangan (mis. di dalam jendela modal)
    if (window.MutationObserver) {
      new MutationObserver(function (muts) {
        muts.forEach(function (m) {
          Array.prototype.forEach.call(m.addedNodes, function (n) {
            if (n.nodeType !== 1) return;
            if (n.tagName === 'SELECT') enhance(n); else enhanceAll(n);
          });
        });
      }).observe(document.body, { childList: true, subtree: true });
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
