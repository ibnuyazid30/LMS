// Perilaku umum LMS (tanpa build step).
(function () {
  'use strict';
  var csrf = function () {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') : '';
  };
  window.LMS = { csrf: csrf };

  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-toggle-nav]');
    if (t) {
      var nav = document.getElementById(t.getAttribute('aria-controls'));
      var open = nav.classList.toggle('open');
      t.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
  });

  // Konfirmasi sebelum aksi berbahaya: <form data-confirm="Yakin?">
  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm') ||
      (e.submitter && e.submitter.getAttribute('data-confirm-click'));
    if (msg && !window.confirm(msg)) { e.preventDefault(); }
  });

  // htmx: kirim token CSRF di header.
  document.addEventListener('htmx:configRequest', function (e) {
    e.detail.headers['X-CSRF-Token'] = csrf();
  });
  if (window.htmx) { window.htmx.config.includeIndicatorStyles = false; }

  // Drag & drop urutan: <ul data-sortable data-url="/..."> berisi <li data-id="..">
  function initSortable(root) {
    if (!window.Sortable) { return; }
    root.querySelectorAll('[data-sortable]').forEach(function (list) {
      if (list._sortable) { return; }
      list._sortable = window.Sortable.create(list, {
        handle: list.getAttribute('data-handle') || '.drag-handle', animation: 150,
        group: list.getAttribute('data-group') || undefined,
        onEnd: function (evt) {
          // Simpan daftar asal dan tujuan (item bisa pindah antar-topik).
          var lists = evt.from === evt.to ? [evt.to] : [evt.from, evt.to];
          lists.forEach(function (l) {
            var ids = Array.prototype.map.call(l.querySelectorAll(':scope > [data-id]'), function (li) { return li.getAttribute('data-id'); });
            var body = new URLSearchParams();
            ids.forEach(function (id) { body.append('ids[]', id); });
            if (l.getAttribute('data-parent')) { body.append('parent', l.getAttribute('data-parent')); }
            fetch(l.getAttribute('data-url'), {
              method: 'POST', credentials: 'same-origin',
              headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/x-www-form-urlencoded' },
              body: body.toString()
            }).then(function (r) { if (!r.ok) { alert('Gagal menyimpan urutan. Muat ulang halaman.'); } });
          });
        }
      });
    });
  }
  document.addEventListener('DOMContentLoaded', function () { initSortable(document); });
  document.addEventListener('htmx:load', function (e) { initSortable(e.target); });
})();
