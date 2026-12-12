// Runner Node.js untuk skenario ujian yang sama dengan exam.js (k6). Dipakai bila k6 tidak tersedia.
// Node 18+ tanpa dependensi. Contoh:
//   BASE_URL=http://localhost:8080 COURSE_ID=21 QUIZ_ID=8 VUS=1700 RAMP=180 THINK=20 node loadtest/run-node.mjs
import { writeFileSync } from 'node:fs';
import { csrf, parseSlots, nextGoto, currentPage, pageForm, draftPayload, percentile } from './lib.js';

const env = process.env;
const BASE = (env.BASE_URL || 'http://localhost:8080').replace(/\/$/, '');
const COURSE = env.COURSE_ID, QUIZ = env.QUIZ_ID;
const VUS = parseInt(env.VUS || '1700', 10);
const FIRST = parseInt(env.FIRST_USER || '1', 10);
const RAMP = parseFloat(env.RAMP || '180');
const THINK = parseFloat(env.THINK || '20');
const PASSWORD = env.PASSWORD || 'siswa123';
const OUT = env.OUT || '';
if (!COURSE || !QUIZ) {
  console.error('COURSE_ID dan QUIZ_ID wajib diisi (lihat keluaran bin/console loadtest:prepare).');
  process.exit(2);
}

const samples = {};   // tag -> durasi (ms)
const failures = {};  // tag -> jumlah
const notes = [];
let submitted = 0, vuFailed = 0, inFlight = 0, maxInFlight = 0;
const sleep = (s) => new Promise((r) => setTimeout(r, s * 1000));
const think = () => sleep(THINK * (0.5 + Math.random()));

class Student {
  constructor(n) {
    this.username = 'siswa' + String(n).padStart(4, '0');
    this.cookies = new Map();
  }

  async req(tag, method, path, { form, json, headers = {}, expect = [200] } = {}) {
    const h = { ...headers, Cookie: [...this.cookies].map(([k, v]) => k + '=' + v).join('; ') };
    let body;
    if (form) { body = new URLSearchParams(form).toString(); h['Content-Type'] = 'application/x-www-form-urlencoded'; }
    if (json) { body = JSON.stringify(json); h['Content-Type'] = 'application/json'; h.Accept = 'application/json'; }
    const t0 = performance.now();
    inFlight++; maxInFlight = Math.max(maxInFlight, inFlight);
    let res, text;
    try {
      res = await fetch(BASE + path, { method, headers: h, body, redirect: 'manual' });
      text = await res.text();
    } catch (e) {
      (failures[tag] = (failures[tag] || 0) + 1);
      (samples[tag] || (samples[tag] = [])).push(performance.now() - t0);
      throw new Error(`${tag}: ${e.message}`);
    } finally {
      inFlight--;
    }
    (samples[tag] || (samples[tag] = [])).push(performance.now() - t0);
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      this.cookies.set(pair.slice(0, i), pair.slice(i + 1));
    }
    if (!expect.includes(res.status)) {
      failures[tag] = (failures[tag] || 0) + 1;
      throw new Error(`${tag}: status ${res.status} untuk ${method} ${path}`);
    }
    return { status: res.status, text, location: res.headers.get('location') || '' };
  }

  async run() {
    await sleep(Math.random() * RAMP);
    let token = csrf((await this.req('login_page', 'GET', '/login')).text);
    if (userIndex(this.username) % 20 === 0) {   // 5% salah ketik kata sandi dulu
      token = csrf((await this.req('login_fail', 'POST', '/login', { form: { _csrf: token, username: this.username, password: 'salah' }, expect: [422] })).text);
    }
    await this.req('login', 'POST', '/login', { form: { _csrf: token, username: this.username, password: PASSWORD }, expect: [302] });
    await this.req('home', 'GET', '/');
    await this.req('course', 'GET', `/kelas/${COURSE}`);
    token = csrf((await this.req('quiz', 'GET', `/kelas/${COURSE}/kuis/${QUIZ}`)).text);
    let at = (await this.req('start', 'POST', `/kelas/${COURSE}/kuis/${QUIZ}/mulai`, { form: { _csrf: token }, expect: [302] })).location;
    const aid = (/^\/attempt\/(\d+)/.exec(at) || [])[1];
    if (!aid) { throw new Error('start: redirect tak terduga ' + at); }
    for (let guard = 0; guard < 50; guard++) {
      const html = (await this.req('attempt_page', 'GET', at)).text;
      token = csrf(html);
      const slots = parseSlots(html);
      await think();
      await this.req('autosave', 'POST', `/attempt/${aid}/simpan`, {
        json: draftPayload(this.username, slots, Date.now(), Math.random() < 0.05), headers: { 'X-CSRF-Token': token },
      });
      await think();
      const goto = nextGoto(html);
      at = (await this.req('save_page', 'POST', `/attempt/${aid}/halaman`, {
        form: pageForm(this.username, slots, token, currentPage(html), goto, Date.now()), expect: [302],
      })).location;
      if (goto === 'summary') { break; }
    }
    token = csrf((await this.req('summary', 'GET', `/attempt/${aid}/ringkasan`)).text);
    await this.req('submit', 'POST', `/attempt/${aid}/kirim`, { form: { _csrf: token }, expect: [302] });
    await this.req('review', 'GET', `/attempt/${aid}/tinjau`);
    submitted++;
  }
}

function userIndex(username) { return parseInt(username.replace(/\D/g, ''), 10); }

function report(seconds) {
  const all = [];
  let failed = 0;
  const tags = {};
  for (const [tag, list] of Object.entries(samples)) {
    const s = list.slice().sort((a, b) => a - b);
    all.push(...s);
    failed += failures[tag] || 0;
    tags[tag] = { count: s.length, failed: failures[tag] || 0, p50: +percentile(s, 50).toFixed(1), p95: +percentile(s, 95).toFixed(1), p99: +percentile(s, 99).toFixed(1), max: +s[s.length - 1].toFixed(1) };
  }
  all.sort((a, b) => a - b);
  const r = {
    vus: VUS, duration_s: +seconds.toFixed(0), requests: all.length, rps: +(all.length / seconds).toFixed(1),
    error_rate: all.length ? +(failed / all.length).toFixed(5) : 0,
    p50: +percentile(all, 50).toFixed(1), p90: +percentile(all, 90).toFixed(1), p95: +percentile(all, 95).toFixed(1), p99: +percentile(all, 99).toFixed(1),
    exam_submitted: submitted, vu_failed: vuFailed, max_in_flight: maxInFlight, tags, notes: notes.slice(0, 20),
  };
  r.thresholds = { 'p95<500ms': r.p95 < 500, 'error<0.5%': r.error_rate < 0.005, 'semua_terkirim': submitted === VUS };
  return r;
}

const started = performance.now();
const ticker = setInterval(() => {
  const n = Object.values(samples).reduce((a, l) => a + l.length, 0);
  console.error(`[${((performance.now() - started) / 1000).toFixed(0)} dtk] permintaan ${n}, terkirim ${submitted}/${VUS}, gagal VU ${vuFailed}, sedang berjalan ${inFlight}`);
}, 15000);
await Promise.all(Array.from({ length: VUS }, (_, i) => new Student(FIRST + i).run().catch((e) => { vuFailed++; notes.push(e.message); })));
clearInterval(ticker);
const r = report((performance.now() - started) / 1000);
console.log(JSON.stringify(r, null, 2));
if (OUT) { writeFileSync(OUT, JSON.stringify(r, null, 2)); }
process.exit(Object.values(r.thresholds).every(Boolean) ? 0 : 1);
