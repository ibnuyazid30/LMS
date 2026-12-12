/*
 * API SCORM 1.2 (window.API) dan SCORM 2004 (window.API_1484_11) untuk paket yang berjalan di iframe
 * ber-sandbox (origin opaque). Semua panggilan sinkron terhadap peta CMI lokal (window.LMS_SCORM.cmi);
 * perubahan dikirim ke halaman materi lewat postMessage, lalu halaman materi yang menyimpannya ke server.
 * Mode "preview" (guru/admin): API tetap berfungsi tetapi tidak mengirim apa pun.
 */
(function () {
  'use strict';
  var boot = window.LMS_SCORM || { version: '1.2', mode: 'preview', cmi: {} };
  var is2004 = boot.version === '2004';
  var cmi = {};
  Object.keys(boot.cmi || {}).forEach(function (k) { cmi[k] = String(boot.cmi[k]); });
  var dirty = {};
  var timer = null;
  var state = 0; // 0 = belum Initialize, 1 = berjalan, 2 = sudah Finish/Terminate
  var lastError = 0;
  var sessionKey = is2004 ? 'cmi.session_time' : 'cmi.core.session_time';
  var MAX_SUSPEND = 65536;
  var MAX_VALUE = 4096;

  var READ_ONLY = is2004
    ? ['cmi.learner_id', 'cmi.learner_name', 'cmi.credit', 'cmi.entry', 'cmi.total_time', 'cmi.mode', 'cmi.launch_data',
       'cmi.completion_threshold', 'cmi.scaled_passing_score', 'cmi.time_limit_action', 'cmi.max_time_allowed']
    : ['cmi.core.student_id', 'cmi.core.student_name', 'cmi.core.credit', 'cmi.core.entry', 'cmi.core.total_time',
       'cmi.core.lesson_mode', 'cmi.launch_data', 'cmi.student_data.mastery_score', 'cmi.student_data.max_time_allowed',
       'cmi.student_data.time_limit_action'];
  var WRITE_ONLY = is2004 ? ['cmi.session_time', 'cmi.exit'] : ['cmi.core.session_time', 'cmi.core.exit'];
  var CHILDREN = is2004 ? {
    'cmi.score._children': 'scaled,raw,min,max',
    'cmi.interactions._children': 'id,type,objectives,timestamp,correct_responses,weighting,learner_response,result,latency,description',
    'cmi.objectives._children': 'id,score,success_status,completion_status,progress_measure,description',
    'cmi.comments_from_learner._children': 'comment,location,timestamp',
    'cmi.learner_preference._children': 'audio_level,language,delivery_speed,audio_captioning'
  } : {
    'cmi.core._children': 'student_id,student_name,lesson_location,credit,lesson_status,entry,score,total_time,lesson_mode,exit,session_time',
    'cmi.core.score._children': 'raw,min,max',
    'cmi.objectives._children': 'id,score,status',
    'cmi.interactions._children': 'id,objectives,time,type,correct_responses,weighting,student_response,result,latency',
    'cmi.student_data._children': 'mastery_score,max_time_allowed,time_limit_action',
    'cmi.student_preference._children': 'audio,language,speed,text'
  };
  var ERRORS = is2004 ? {
    0: 'No Error', 101: 'General Exception', 103: 'Already Initialized', 104: 'Content Instance Terminated',
    112: 'Termination Before Initialization', 113: 'Termination After Termination', 122: 'Retrieve Data Before Initialization',
    123: 'Retrieve Data After Termination', 132: 'Store Data Before Initialization', 133: 'Store Data After Termination',
    142: 'Commit Before Initialization', 143: 'Commit After Termination', 201: 'General Argument Error',
    401: 'Undefined Data Model Element', 404: 'Data Model Element Is Read Only', 405: 'Data Model Element Is Write Only',
    406: 'Data Model Element Type Mismatch'
  } : {
    0: 'No error', 101: 'General exception', 201: 'Invalid argument error', 202: 'Element cannot have children',
    203: 'Element not an array. Cannot have count.', 301: 'Not initialized', 401: 'Not implemented error',
    402: 'Invalid set value, element is a keyword', 403: 'Element is read only', 404: 'Element is write only',
    405: 'Incorrect Data Type'
  };
  var E = is2004
    ? { notInit: 122, afterTerm: 123, setNotInit: 132, setAfterTerm: 133, commitNotInit: 142, commitAfterTerm: 143,
        undefinedEl: 401, readOnly: 404, writeOnly: 405, type: 406, keyword: 404 }
    : { notInit: 301, afterTerm: 101, setNotInit: 301, setAfterTerm: 101, commitNotInit: 301, commitAfterTerm: 101,
        undefinedEl: 401, readOnly: 403, writeOnly: 404, type: 405, keyword: 402 };

  function post(extra) {
    if (timer) { clearTimeout(timer); timer = null; }
    if (boot.mode !== 'normal') { dirty = {}; return; }
    var msg = { type: 'lms-scorm', cmi: dirty, commit: !!extra.commit, finish: !!extra.finish };
    dirty = {};
    try { window.parent.postMessage(msg, '*'); } catch (e) { /* halaman induk tidak tersedia */ }
  }

  function schedule() {
    if (!timer) { timer = setTimeout(function () { timer = null; post({}); }, 0); }
  }

  function count(key) {
    var prefix = key.slice(0, -'_count'.length);
    var max = -1;
    Object.keys(cmi).forEach(function (k) {
      if (k.indexOf(prefix) === 0) {
        var m = /^(\d+)\./.exec(k.slice(prefix.length));
        if (m && +m[1] > max) { max = +m[1]; }
      }
    });
    return String(max + 1);
  }

  function getValue(key) {
    key = String(key);
    if (state === 0) { lastError = E.notInit; return ''; }
    if (state === 2) { lastError = E.afterTerm; return ''; }
    lastError = 0;
    if (/\._children$/.test(key)) {
      if (CHILDREN[key]) { return CHILDREN[key]; }
      lastError = is2004 ? 401 : 202; return '';
    }
    if (/\._count$/.test(key)) { return count(key); }
    if (key === 'cmi._version') { return is2004 ? '1.0' : '3.4'; }
    if (!/^cmi\.[A-Za-z0-9_.]+$/.test(key)) { lastError = is2004 ? 401 : 201; return ''; }
    if (WRITE_ONLY.indexOf(key) >= 0) { lastError = E.writeOnly; return ''; }
    return Object.prototype.hasOwnProperty.call(cmi, key) ? cmi[key] : '';
  }

  function setValue(key, value) {
    key = String(key);
    value = value === null || value === undefined ? '' : String(value);
    if (state === 0) { lastError = E.setNotInit; return 'false'; }
    if (state === 2) { lastError = E.setAfterTerm; return 'false'; }
    if (/\._(children|count|version)$/.test(key)) { lastError = E.keyword; return 'false'; }
    if (!/^cmi\.[A-Za-z0-9_.]+$/.test(key)) { lastError = is2004 ? 401 : 201; return 'false'; }
    if (READ_ONLY.indexOf(key) >= 0) { lastError = E.readOnly; return 'false'; }
    var limit = key === 'cmi.suspend_data' ? MAX_SUSPEND : MAX_VALUE;
    if (new Blob([value]).size > limit) { lastError = E.type; return 'false'; }
    lastError = 0;
    cmi[key] = value;
    dirty[key] = value;
    schedule();
    return 'true';
  }

  function initialize(arg) {
    if (state === 1) { lastError = is2004 ? 103 : 101; return 'false'; }
    if (state === 2) { lastError = is2004 ? 104 : 101; return 'false'; }
    state = 1; lastError = 0;
    return 'true';
  }

  function finish(arg) {
    if (state === 0) { lastError = is2004 ? 112 : 301; return 'false'; }
    if (state === 2) { lastError = is2004 ? 113 : 101; return 'false'; }
    if (Object.prototype.hasOwnProperty.call(cmi, sessionKey)) { dirty[sessionKey] = cmi[sessionKey]; }
    post({ finish: true });
    state = 2; lastError = 0;
    return 'true';
  }

  function commit(arg) {
    if (state === 0) { lastError = E.commitNotInit; return 'false'; }
    if (state === 2) { lastError = E.commitAfterTerm; return 'false'; }
    post({ commit: true });
    lastError = 0;
    return 'true';
  }

  function errorString(code) { return ERRORS[+code] || ''; }
  function lastErrorCode() { return String(lastError); }
  function diagnostic(code) { return errorString(code === '' || code === undefined ? lastError : code); }

  if (is2004) {
    window.API_1484_11 = {
      Initialize: initialize, Terminate: finish, GetValue: getValue, SetValue: setValue, Commit: commit,
      GetLastError: lastErrorCode, GetErrorString: errorString, GetDiagnostic: diagnostic
    };
  } else {
    window.API = {
      LMSInitialize: initialize, LMSFinish: finish, LMSGetValue: getValue, LMSSetValue: setValue, LMSCommit: commit,
      LMSGetLastError: lastErrorCode, LMSGetErrorString: errorString, LMSGetDiagnostic: diagnostic
    };
  }
})();
