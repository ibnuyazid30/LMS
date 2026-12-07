// Fungsi murni yang dipakai bersama oleh exam.js (k6) dan run-node.mjs (Node.js).
// Aturan jawaban HARUS sama dengan app/LoadTest/AnswerKey.php (dicek oleh tes PHPUnit).

/** Angka di akhir username: siswa0042 → 42. */
export function userNumber(username) {
  const m = /(\d+)$/.exec(username);
  return m ? parseInt(m[1], 10) : 0;
}

/** Token CSRF dari form di halaman. */
export function csrf(html) {
  const m = /name="_csrf" value="([^"]+)"/.exec(html);
  return m ? m[1] : '';
}

function attr(tag, name) {
  const m = new RegExp('\\s' + name + '="([^"]*)"').exec(tag);
  return m ? m[1] : null;
}

/**
 * Daftar soal di halaman attempt: [{slot, kind: 'radio'|'text'|'textarea', values}].
 * Hanya input jawaban utama q[N][answer]; soal yang tidak punya input (deskripsi) dilewati.
 */
export function parseSlots(html) {
  const slots = {};
  const re = /<(input|textarea)\b[^>]*\sname="q\[(\d+)\]\[answer\]"[^>]*>/g;
  let m;
  while ((m = re.exec(html)) !== null) {
    const tag = m[0];
    const slot = parseInt(m[2], 10);
    const type = m[1] === 'textarea' ? 'textarea' : (attr(tag, 'type') || 'text');
    const s = slots[slot] || (slots[slot] = { slot: slot, kind: type === 'radio' ? 'radio' : type, values: [] });
    if (type === 'radio') {
      s.values.push(attr(tag, 'value'));
    }
  }
  return Object.keys(slots).map(function (k) { return slots[k]; });
}

function sortValues(values) {
  const numeric = values.every(function (v) { return /^\d+$/.test(v); });
  return values.slice().sort(numeric ? function (a, b) { return a - b; } : undefined);
}

/** Jawaban untuk satu soal. k = angka username + slot (+1 untuk draf). */
export function answerFor(username, s, draft) {
  const k = userNumber(username) + s.slot + (draft ? 1 : 0);
  if (s.kind === 'radio') {
    const v = sortValues(s.values);
    return v[k % v.length];
  }
  if (s.kind === 'textarea') {
    return 'Esai ' + k;
  }
  return String(k);
}

/** Tujuan tombol "Berikutnya" (page:N) atau 'summary' di halaman terakhir. */
export function nextGoto(html) {
  const m = /name="goto" value="(page:\d+)">Berikutnya/.exec(html);
  return m ? m[1] : 'summary';
}

/** Nomor halaman dari form attempt. */
export function currentPage(html) {
  const m = /name="page" value="(\d+)"/.exec(html);
  return m ? parseInt(m[1], 10) : 0;
}

/** Field form untuk menyimpan satu halaman (jawaban final). */
export function pageForm(username, slots, token, page, gotoValue, seq) {
  const f = { _csrf: token, page: String(page), seq: String(seq), goto: gotoValue };
  slots.forEach(function (s) { f['q[' + s.slot + '][answer]'] = answerFor(username, s, false); });
  return f;
}

/** Body JSON autosave (jawaban draf) seperti yang dikirim attempt.js. */
export function draftPayload(username, slots, seq, tabHidden) {
  return {
    answers: slots.map(function (s) {
      return { slot: s.slot, seq: seq, response: { answer: answerFor(username, s, true) } };
    }),
    events: tabHidden ? [{ kind: 'tab_hidden' }] : [],
  };
}

/** Persentil dari daftar angka (untuk runner Node). */
export function percentile(sorted, p) {
  if (sorted.length === 0) { return 0; }
  const i = Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1);
  return sorted[Math.max(0, i)];
}
