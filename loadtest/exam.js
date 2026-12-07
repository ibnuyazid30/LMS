// Skenario ujian serentak untuk k6 (https://k6.io). Satu VU = satu siswa (siswa0001, siswa0002, ...).
//   k6 run -e BASE_URL=https://lms.sekolah.sch.id -e COURSE_ID=21 -e QUIZ_ID=8 loadtest/exam.js
// Variabel: VUS (1700), FIRST_USER (1), RAMP detik login tersebar (180), THINK detik jeda rata-rata (20), PASSWORD (siswa123).
// Logika jawaban dan parsing halaman ada di lib.js (sama dengan run-node.mjs dan AnswerKey.php).
import http from 'k6/http';
import { check, fail, sleep } from 'k6';
import { Counter } from 'k6/metrics';
import { csrf, parseSlots, nextGoto, currentPage, pageForm, draftPayload } from './lib.js';

const BASE = (__ENV.BASE_URL || 'http://localhost:8080').replace(/\/$/, '');
const COURSE = __ENV.COURSE_ID;
const QUIZ = __ENV.QUIZ_ID;
const VUS = parseInt(__ENV.VUS || '1700', 10);
const FIRST = parseInt(__ENV.FIRST_USER || '1', 10);
const RAMP = parseFloat(__ENV.RAMP || '180');
const THINK = parseFloat(__ENV.THINK || '20');
const PASSWORD = __ENV.PASSWORD || 'siswa123';

const submitted = new Counter('exam_submitted');

export const options = {
  scenarios: {
    exam: { executor: 'per-vu-iterations', vus: VUS, iterations: 1, maxDuration: '60m' },
  },
  thresholds: {
    http_req_failed: ['rate<0.005'],
    http_req_duration: ['p(95)<500'],
    'http_req_duration{name:autosave}': ['p(95)<500'],
    'http_req_duration{name:save_page}': ['p(95)<500'],
    exam_submitted: ['count>=' + VUS],
  },
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
};

function think() {
  sleep(THINK * (0.5 + Math.random()));
}

function req(name, method, url, body, params, statuses) {
  const p = Object.assign({ tags: { name: name }, redirects: 0 }, params || {});
  p.responseCallback = http.expectedStatuses.apply(null, statuses || [200]);
  const res = http.request(method, BASE + url, body, p);
  if (!check(res, { [name + ' status ok']: (r) => (statuses || [200]).indexOf(r.status) >= 0 })) {
    fail(name + ': status ' + res.status + ' untuk ' + method + ' ' + url);
  }
  return res;
}

export default function () {
  if (!COURSE || !QUIZ) {
    fail('COURSE_ID dan QUIZ_ID wajib diisi (lihat keluaran bin/console loadtest:prepare).');
  }
  const n = FIRST + __VU - 1;
  const username = 'siswa' + String(n).padStart(4, '0');
  sleep(Math.random() * RAMP);

  let token = csrf(req('login_page', 'GET', '/login').body);
  if (n % 20 === 0) { // 5% salah ketik kata sandi dulu
    token = csrf(req('login_fail', 'POST', '/login', { _csrf: token, username: username, password: 'salah' }, null, [422]).body);
  }
  req('login', 'POST', '/login', { _csrf: token, username: username, password: PASSWORD }, null, [302]);
  req('home', 'GET', '/');
  req('course', 'GET', '/kelas/' + COURSE);
  token = csrf(req('quiz', 'GET', '/kelas/' + COURSE + '/kuis/' + QUIZ).body);
  let at = req('start', 'POST', '/kelas/' + COURSE + '/kuis/' + QUIZ + '/mulai', { _csrf: token }, null, [302]).headers['Location'];
  const m = /^\/attempt\/(\d+)/.exec(at || '');
  if (!m) { fail('start: redirect tak terduga ' + at); }
  const aid = m[1];

  for (let guard = 0; guard < 50; guard++) {
    const html = req('attempt_page', 'GET', at).body;
    token = csrf(html);
    const slots = parseSlots(html);
    think();
    req('autosave', 'POST', '/attempt/' + aid + '/simpan', JSON.stringify(draftPayload(username, slots, Date.now(), Math.random() < 0.05)),
      { headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token } });
    think();
    const goto = nextGoto(html);
    at = req('save_page', 'POST', '/attempt/' + aid + '/halaman', pageForm(username, slots, token, currentPage(html), goto, Date.now()), null, [302]).headers['Location'];
    if (goto === 'summary') { break; }
  }
  token = csrf(req('summary', 'GET', '/attempt/' + aid + '/ringkasan').body);
  req('submit', 'POST', '/attempt/' + aid + '/kirim', { _csrf: token }, null, [302]);
  req('review', 'GET', '/attempt/' + aid + '/tinjau');
  submitted.add(1);
}
