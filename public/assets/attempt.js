// Pengerjaan kuis: autosave, cadangan localStorage, hitung mundur, dan pemantauan pindah tab.
// Server tetap sumber kebenaran: batas waktu dihitung server, jawaban dengan seq terbesar yang menang.
(function () {
  'use strict';
  var form = document.getElementById('attempt-form');
  if (!form) { return; }

  var attemptId = form.getAttribute('data-attempt');
  var saveUrl = form.getAttribute('data-save-url');
  var reviewUrl = form.getAttribute('data-review-url');
  var tabPolicy = form.getAttribute('data-tab-policy') || 'off';
  var tabLimit = parseInt(form.getAttribute('data-tab-limit'), 10) || 0;
  var storeKey = 'lms:attempt:' + attemptId;
  var statusEl = document.getElementById('save-status');
  var timerEl = document.getElementById('timer');
  var warnEl = document.getElementById('tab-warning');
  var SAVE_EVERY = 30000;
  var BACKOFF = [5000, 10000, 20000, 40000, 60000];

  var slots = {};          // slot -> {el, seq (tersimpan di server), pending: {seq, response} | null}
  var events = [];         // event pindah tab yang belum terkirim
  var timer = null;        // jadwal autosave berikutnya
  var inFlight = false;
  var failures = 0;
  var leaving = false;     // form sedang dikirim (navigasi biasa)
  var lastSeq = 0;

  function csrf() { return window.LMS ? window.LMS.csrf() : ''; }

  function nextSeq() {
    lastSeq = Math.max(Date.now(), lastSeq + 1);
    return lastSeq;
  }

  function setStatus(text, cls) {
    if (!statusEl) { return; }
    statusEl.textContent = text;
    statusEl.className = 'save-status' + (cls ? ' ' + cls : '');
  }

  // ---------------------------------------------------------- localStorage
  function loadStore() {
    try { return JSON.parse(window.localStorage.getItem(storeKey) || '{}') || {}; } catch (e) { return {}; }
  }
  function writeStore(data) {
    try { window.localStorage.setItem(storeKey, JSON.stringify(data)); } catch (e) { /* penuh / mode privat */ }
  }
  function remember(slot, entry) {
    var data = loadStore();
    data[slot] = entry;
    writeStore(data);
  }
  function forget(slot, seq) {
    var data = loadStore();
    if (data[slot] && data[slot].seq <= seq) { delete data[slot]; writeStore(data); }
  }

  // ---------------------------------------------------------- baca/tulis isian
  // Nama input: q[3][answer], q[3][choices][], q[3][sub][2], q[3][sub][3][]
  function pathOf(name, slot) {
    var prefix = 'q[' + slot + ']';
    if (name.indexOf(prefix) !== 0) { return null; }
    var rest = name.slice(prefix.length);
    var parts = [];
    var re = /\[([^\]]*)\]/g;
    var m;
    while ((m = re.exec(rest)) !== null) { parts.push(m[1]); }
    return parts;
  }

  function collect(slot) {
    var out = {};
    slots[slot].el.querySelectorAll('input, select, textarea').forEach(function (inp) {
      if (!inp.name || inp.disabled) { return; }
      var path = pathOf(inp.name, slot);
      if (!path || !path.length) { return; }
      var isList = path[path.length - 1] === '';
      if ((inp.type === 'radio' || inp.type === 'checkbox') && !inp.checked) {
        if (isList) { ensure(out, path.slice(0, -1), []); }
        return;
      }
      if (isList) {
        ensure(out, path.slice(0, -1), []).push(inp.value);
      } else {
        setPath(out, path, inp.value);
      }
    });
    return out;
  }
  function ensure(obj, path, empty) {
    var o = obj;
    for (var i = 0; i < path.length; i++) {
      var k = path[i];
      if (o[k] === undefined) { o[k] = i === path.length - 1 ? empty : {}; }
      o = o[k];
    }
    return o;
  }
  function setPath(obj, path, value) {
    var parent = ensure(obj, path.slice(0, -1), {});
    parent[path[path.length - 1]] = value;
  }
  function getPath(obj, path) {
    var o = obj;
    for (var i = 0; i < path.length; i++) {
      if (o === null || typeof o !== 'object') { return undefined; }
      o = o[path[i]];
    }
    return o;
  }

  function apply(slot, response) {
    slots[slot].el.querySelectorAll('input, select, textarea').forEach(function (inp) {
      var path = pathOf(inp.name, slot);
      if (!path || !path.length) { return; }
      var isList = path[path.length - 1] === '';
      var v = getPath(response, isList ? path.slice(0, -1) : path);
      if (inp.type === 'radio') {
        inp.checked = v !== undefined && String(v) === inp.value;
      } else if (inp.type === 'checkbox') {
        inp.checked = Array.isArray(v) && v.map(String).indexOf(inp.value) !== -1;
      } else {
        inp.value = v === undefined || v === null ? '' : String(v);
      }
    });
  }

  // ---------------------------------------------------------- penyimpanan
  function markDirty(slot) {
    var entry = { seq: nextSeq(), response: collect(slot) };
    slots[slot].pending = entry;
    remember(slot, entry);
    updateNav(slot, entry.response);
    setStatus('Belum tersimpan', '');
    schedule(SAVE_EVERY);
  }

  function schedule(ms) {
    if (timer === null) { timer = window.setTimeout(function () { timer = null; flush(false); }, ms); }
  }

  function payload() {
    var answers = [];
    Object.keys(slots).forEach(function (s) {
      var p = slots[s].pending;
      if (p) { answers.push({ slot: parseInt(s, 10), seq: p.seq, response: p.response }); }
    });
    return { answers: answers, events: events.slice() };
  }

  function flush(keepalive) {
    var body = payload();
    if (!body.answers.length && !body.events.length) { return; }
    if (inFlight && !keepalive) { schedule(2000); return; }
    var sentEvents = body.events.length;
    inFlight = !keepalive;
    if (!keepalive) { setStatus('Menyimpan…', ''); }
    var req = fetch(saveUrl, {
      method: 'POST', credentials: 'same-origin', keepalive: !!keepalive,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf(), 'Accept': 'application/json' },
      body: JSON.stringify(body)
    });
    if (keepalive) { req.catch(function () { /* tetap tertunda; dicoba lagi nanti */ }); return; }
    req.then(function (r) {
      // 401 = sesi berakhir; 419 = sesi sudah hilang sehingga token CSRF tidak cocok lagi.
      if (r.status === 401 || r.status === 419) { throw new Error('session'); }
      if (r.status === 403 || r.status === 404) { throw new Error('forbidden'); }
      if (!r.ok) { throw new Error('HTTP ' + r.status); }
      return r.json();
    }).then(function (res) {
      inFlight = false;
      failures = 0;
      events.splice(0, sentEvents);
      body.answers.forEach(function (a) {
        var s = slots[a.slot];
        // Jawaban yang diubah lagi selama request berjalan tetap tertunda.
        if (s.pending && s.pending.seq === a.seq) { s.pending = null; }
        s.seq = Math.max(s.seq, a.seq);
        forget(a.slot, a.seq);
      });
      syncTimer(res.remaining);
      showWarnings(res.warnings);
      if (res.status !== 'in_progress') { finish(); return; }
      if (hasPending()) { setStatus('Belum tersimpan', ''); schedule(SAVE_EVERY); } else { setStatus('Tersimpan', 'is-ok'); }
    }).catch(function (err) {
      inFlight = false;
      var delay = BACKOFF[Math.min(failures, BACKOFF.length - 1)];
      failures++;
      if (err && err.message === 'session') {
        // Sesi berakhir (mis. sandi direset). Jawaban tetap ada di perangkat ini dan terkirim setelah masuk lagi.
        // Tidak dicoba ulang: tanpa sesi semua percobaan akan gagal. Jawaban dikirim setelah halaman dimuat ulang.
        setStatus('Sesi berakhir — muat ulang halaman lalu masuk lagi. Jawaban Anda aman di perangkat ini.', 'is-error');
        window.clearTimeout(timer);
        timer = null;
        return;
      } else {
        setStatus('Belum tersimpan — mencoba lagi dalam ' + Math.round(delay / 1000) + ' detik', 'is-error');
      }
      window.clearTimeout(timer);
      timer = null;
      schedule(delay);
    });
  }

  function hasPending() {
    return Object.keys(slots).some(function (s) { return slots[s].pending; });
  }

  function finish() {
    leaving = true;
    try { window.localStorage.removeItem(storeKey); } catch (e) { /* abaikan */ }
    window.location.href = reviewUrl;
  }

  function updateNav(slot, response) {
    var btn = document.querySelector('[data-nav-slot="' + slot + '"]');
    if (!btn) { return; }
    var answered = Object.keys(response).some(function (k) {
      var v = response[k];
      if (v && typeof v === 'object') { return Object.keys(v).some(function (j) { var x = v[j]; return Array.isArray(x) ? x.length : String(x).trim() !== ''; }); }
      return String(v).trim() !== '';
    });
    btn.classList.toggle('is-answered', answered);
  }

  // ---------------------------------------------------------- waktu
  var deadline = null;
  function syncTimer(remaining) {
    if (remaining === null || remaining === undefined || remaining === '') { return; }
    deadline = Date.now() + parseInt(remaining, 10) * 1000;
  }
  function tick() {
    if (deadline === null || !timerEl) { return; }
    var left = Math.max(0, Math.round((deadline - Date.now()) / 1000));
    var h = Math.floor(left / 3600), m = Math.floor((left % 3600) / 60), s = left % 60;
    timerEl.textContent = (h ? h + ':' + pad(m) : m) + ':' + pad(s);
    timerEl.classList.toggle('is-low', left <= 60);
    if (left === 0 && !leaving) {
      // Waktu habis: kirim halaman ini sekaligus menyelesaikan attempt (server memberi grace 15 detik).
      submitWith('finish');
    }
  }
  function pad(n) { return n < 10 ? '0' + n : String(n); }

  function submitWith(goto) {
    var b = document.createElement('input');
    b.type = 'hidden'; b.name = 'goto'; b.value = goto;
    form.appendChild(b);
    beforeLeave();
    leaving = true;
    form.submit();
  }

  // ---------------------------------------------------------- pindah tab
  var lastLeave = 0;
  function onLeave() {
    if (tabPolicy === 'off' || leaving) { return; }
    var now = Date.now();
    if (now - lastLeave < 1500) { return; } // blur + visibilitychange dari satu perpindahan dihitung sekali
    lastLeave = now;
    events.push({ kind: 'tab_hidden', at: now });
    flush(false);
  }
  function showWarnings(count) {
    if (!warnEl || tabPolicy === 'off' || tabPolicy === 'log' || !count) { return; }
    var msg = 'Peringatan: Anda sudah meninggalkan halaman kuis ' + count + ' kali. Perpindahan tab dicatat dan dilaporkan ke guru.';
    if (tabPolicy === 'autosubmit' && tabLimit) {
      msg += ' Setelah ' + tabLimit + ' kali, jawaban dikirim otomatis (tersisa ' + Math.max(0, tabLimit - count) + ').';
    }
    warnEl.textContent = msg;
    warnEl.hidden = false;
  }

  // ---------------------------------------------------------- navigasi form
  function beforeLeave() {
    // Form biasa menyimpan semua soal di halaman ini dengan satu seq yang lebih baru.
    form.querySelector('input[name="seq"]').value = String(nextSeq());
    if (events.length) {
      var ev = events.slice();
      events.length = 0;
      fetch(saveUrl, {
        method: 'POST', credentials: 'same-origin', keepalive: true,
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
        body: JSON.stringify({ answers: [], events: ev })
      }).catch(function () { /* navigasi tetap berjalan */ });
    }
  }

  // ---------------------------------------------------------- mulai
  var stored = loadStore();
  form.querySelectorAll('[data-slot]').forEach(function (el) {
    var slot = el.getAttribute('data-slot');
    if (el.getAttribute('data-qtype') === 'description') { return; }
    var seq = parseInt(el.getAttribute('data-seq'), 10) || 0;
    slots[slot] = { el: el, seq: seq, pending: null };
    lastSeq = Math.max(lastSeq, seq);
    var local = stored[slot];
    if (local && local.seq > seq) {
      // Jawaban yang belum sempat tersimpan (mis. jaringan putus) dipulihkan lalu disimpan ulang.
      apply(slot, local.response);
      slots[slot].pending = local;
      lastSeq = Math.max(lastSeq, local.seq);
    } else if (local) {
      forget(slot, seq);
    }
    el.addEventListener('change', function () { markDirty(slot); });
    el.addEventListener('input', function (e) {
      if (e.target.matches('input[type="text"], textarea')) { markDirty(slot); }
    });
    el.addEventListener('click', function (e) {
      if (e.target.matches('[data-clear-choice]')) {
        el.querySelectorAll('input[type="radio"]').forEach(function (r) { r.checked = false; });
        markDirty(slot);
      }
    });
  });
  if (hasPending()) {
    setStatus('Memulihkan jawaban yang belum tersimpan…', '');
    flush(false);
  } else {
    setStatus('Tersimpan', 'is-ok');
  }

  syncTimer(form.getAttribute('data-remaining'));
  if (deadline !== null) { tick(); window.setInterval(tick, 1000); }
  var initialWarnings = parseInt(form.getAttribute('data-warnings'), 10) || 0;
  if (initialWarnings) { showWarnings(initialWarnings); }

  form.addEventListener('submit', function () { beforeLeave(); leaving = true; });
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') {
      onLeave();
      if (hasPending()) { flush(true); }
    }
  });
  window.addEventListener('blur', onLeave);
  window.addEventListener('pagehide', function () {
    if (!leaving && hasPending()) { flush(true); }
  });
})();
