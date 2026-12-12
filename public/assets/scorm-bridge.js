/*
 * Jembatan halaman materi ↔ paket SCORM. Menerima data CMI dari scorm-api.js (postMessage dari iframe
 * paket saja), menggabungkannya, lalu menyimpan ke server paling sering sekali per 10 detik; segera
 * saat paket selesai (LMSFinish/Terminate), dan dengan keepalive saat halaman ditinggalkan.
 */
(function () {
  'use strict';
  var status = document.getElementById('scorm-status');
  var frame = document.getElementById('scorm-frame');
  if (!status || !frame) { return; }
  var url = status.getAttribute('data-scorm-commit');
  var labelEl = status.querySelector('[data-scorm-label]');
  var gradeWrap = status.querySelector('[data-scorm-grade-wrap]');
  var gradeEl = status.querySelector('[data-scorm-grade]');
  var saveEl = status.querySelector('[data-scorm-save]');
  var INTERVAL = 10000;
  var queue = {};
  var queued = false;
  var finishQueued = false;
  var inFlight = false;
  var lastSent = 0;
  var timer = null;

  function csrf() {
    if (window.LMS && window.LMS.csrf) { return window.LMS.csrf(); }
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') : '';
  }

  function setSave(text) { if (saveEl) { saveEl.textContent = text; } }

  function render(data) {
    if (data.label && labelEl) { labelEl.textContent = data.label; }
    if (data.grade !== null && data.grade !== undefined && gradeEl && gradeWrap) {
      gradeEl.textContent = Number(data.grade).toFixed(2).replace('.', ',');
      gradeWrap.hidden = false;
    }
  }

  function take() {
    var body = { cmi: queue, finish: finishQueued };
    queue = {}; queued = false; finishQueued = false;
    return body;
  }

  function restore(body) {
    // Data yang gagal dikirim dikembalikan ke antrean, tanpa menimpa data yang lebih baru.
    Object.keys(body.cmi).forEach(function (k) {
      if (!Object.prototype.hasOwnProperty.call(queue, k)) { queue[k] = body.cmi[k]; }
    });
    finishQueued = finishQueued || body.finish;
    queued = true;
  }

  function schedule(delay) {
    if (timer) { return; }
    timer = setTimeout(function () { timer = null; send(); }, Math.max(0, delay));
  }

  function send() {
    if (!queued) { return; }
    if (inFlight) { return; } // dikirim lagi setelah permintaan yang berjalan selesai
    var wait = lastSent + INTERVAL - Date.now();
    if (!finishQueued && wait > 0) { schedule(wait); return; }
    var body = take();
    inFlight = true;
    lastSent = Date.now();
    setSave('Menyimpan…');
    fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify(body)
    }).then(function (r) {
      if (r.ok) { return r.json().then(function (data) { render(data); setSave('Tersimpan'); }); }
      if (r.status === 422) { setSave('Sebagian data dari paket ini tidak bisa disimpan.'); return; }
      if (r.status === 401 || r.status === 403 || r.status === 419) {
        setSave('Sesi berakhir. Muat ulang halaman agar kemajuan tersimpan.'); return;
      }
      throw new Error('HTTP ' + r.status);
    }).catch(function () {
      restore(body);
      setSave('Gagal menyimpan, dicoba lagi…');
      lastSent = Date.now();
    }).then(function () {
      inFlight = false;
      if (queued) { schedule(finishQueued ? 0 : lastSent + INTERVAL - Date.now()); }
    });
  }

  function flushNow() {
    if (!queued) { return; }
    var body = take();
    try {
      fetch(url, {
        method: 'POST', credentials: 'same-origin', keepalive: true,
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf() },
        body: JSON.stringify(body)
      }).catch(function () { restore(body); });
    } catch (e) { restore(body); }
  }

  window.addEventListener('message', function (e) {
    if (e.source !== frame.contentWindow) { return; }
    var d = e.data;
    if (!d || d.type !== 'lms-scorm' || typeof d.cmi !== 'object' || d.cmi === null) { return; }
    Object.keys(d.cmi).forEach(function (k) {
      if (typeof k === 'string' && /^cmi\./.test(k)) { queue[k] = String(d.cmi[k]); queued = true; }
    });
    if (d.finish) { finishQueued = true; queued = true; }
    if (!queued) { return; }
    if (d.finish) { send(); } else { schedule(Math.max(0, lastSent + INTERVAL - Date.now())); }
  });
  window.addEventListener('pagehide', flushNow);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { flushNow(); }
  });
})();
