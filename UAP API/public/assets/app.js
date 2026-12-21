const loginScreen = document.querySelector('#loginScreen');
const app = document.querySelector('#app');
const TRIAGE_MODE_KEY = 'clinicTriageMode';
const CHAT_MODE_KEY = 'clinicAssistantMode';
let activeTriageController = null;
let triageTimeoutId = null;
let noticeTimeoutId = null;
let ageWasEdited = false;
let pendingTriage = null;
let triageModePreference = readPreference(TRIAGE_MODE_KEY, ['ai', 'manual'], 'ai');
let chatMode = readPreference(CHAT_MODE_KEY, ['ai', 'quick'], 'ai');

function readPreference(key, allowedValues, fallback) {
  try {
    const stored = window.localStorage.getItem(key);
    return allowedValues.includes(stored) ? stored : fallback;
  } catch (error) {
    console.warn('Preferensi aplikasi tidak dapat dibaca.', error);
    return fallback;
  }
}

function savePreference(key, value) {
  try {
    window.localStorage.setItem(key, value);
  } catch (error) {
    console.warn('Preferensi aplikasi tidak dapat disimpan.', error);
  }
}

function showAppNotice(message) {
  const notice = document.querySelector('#appNotice');
  notice.textContent = message;
  notice.hidden = false;
  window.clearTimeout(noticeTimeoutId);
  noticeTimeoutId = window.setTimeout(() => {
    notice.hidden = true;
    notice.textContent = '';
  }, 5000);
}

async function api(path, options = {}, includeStatus = false) {
  const response = await fetch(path, {
    ...options,
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
  });
  let data;
  try { data = await response.json(); } catch { data = { success: false, error: 'Respons server tidak valid.' }; }
  if (!response.ok) {
    const error = data && typeof data === 'object' && typeof data.error === 'string'
      ? data.error
      : 'Permintaan gagal.';
    throw new Error(includeStatus ? `${error} (HTTP ${response.status})` : error);
  }
  return includeStatus ? { data, status: response.status } : data;
}

async function checkSession() {
  try {
    const result = await api('/api/auth/me');
    if (result.staff) {
      showApp(result.staff);
    } else {
      showLogin();
    }
  } catch {
    showLogin();
  }
}

function showLogin() {
  loginScreen.classList.remove('hidden');
  app.classList.add('hidden');
}

function showApp(staff) {
  loginScreen.classList.add('hidden');
  app.classList.remove('hidden');
  document.querySelector('#staffName').textContent = staff.full_name;
  switchView('queue');
}

document.querySelector('#loginForm').addEventListener('submit', async event => {
  event.preventDefault();
  const form = event.currentTarget;
  const error = document.querySelector('#loginError');
  error.textContent = '';
  const formData = new FormData(form);
  try {
    const result = await api('/api/auth/login', {
      method: 'POST',
      body: JSON.stringify(Object.fromEntries(formData)),
    });
    showApp(result.staff);
  } catch {
    error.textContent = 'Login belum berhasil. Periksa username dan password, lalu coba lagi.';
  }
});

document.querySelector('#logoutBtn').addEventListener('click', async () => {
  try { await api('/api/auth/logout', { method: 'POST', body: '{}' }); } catch {}
  showLogin();
});

function switchView(name) {
  app.dataset.view = name;
  document.querySelectorAll('.view').forEach(view => {
    view.classList.add('hidden');
    view.hidden = true;
  });
  document.querySelectorAll('.nav-link').forEach(link => {
    link.classList.remove('active');
    link.setAttribute('aria-selected', 'false');
  });
  const activeView = document.querySelector(`#${name}View`);
  const activeTab = document.querySelector(`.nav-link[data-view="${name}"]`);
  activeView.classList.remove('hidden');
  activeView.hidden = false;
  activeTab.classList.add('active');
  activeTab.setAttribute('aria-selected', 'true');
  const titles = { queue: 'Antrean Aktif', register: 'Pendaftaran', search: 'Cari Pasien' };
  document.querySelector('#viewTitle').textContent = titles[name];
  document.querySelector('#viewTitleIcon').hidden = name !== 'queue';
  if (name === 'queue') loadQueue();
}

document.querySelectorAll('.nav-link').forEach(button => {
  button.addEventListener('click', () => switchView(button.dataset.view));
});

const chatWindow = document.querySelector('#chatWindow');
const chatToggle = document.querySelector('#chatWidgetToggle');
function setChatOpen(open) {
  chatWindow.hidden = !open;
  app.classList.toggle('chat-open', open);
  chatToggle.setAttribute('aria-expanded', String(open));
  chatToggle.setAttribute('aria-label', open ? 'Tutup Asisten Klinik Hewan' : 'Buka Asisten Klinik Hewan');
  if (open) document.querySelector('#chatInput').focus();
  else chatToggle.focus();
}

chatToggle.addEventListener('click', () => setChatOpen(chatWindow.hidden));
document.querySelector('#chatClose').addEventListener('click', () => setChatOpen(false));
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && !chatWindow.hidden) setChatOpen(false);
});

document.querySelector('#chatSuggestions').addEventListener('click', event => {
  const button = event.target.closest('button[data-message]');
  const input = document.querySelector('#chatInput');
  if (!button || input.disabled) return;
  input.value = button.dataset.message;
  document.querySelector('#chatForm').requestSubmit();
});

function setChatMode(mode) {
  chatMode = mode === 'quick' ? 'quick' : 'ai';
  document.querySelector(`[name="chat_mode"][value="${chatMode}"]`).checked = true;
  document.querySelector('#chatModeBadge').textContent = chatMode === 'ai' ? 'AI Aktif' : 'Mode Cepat';
  document.querySelector('#chatModeBadge').dataset.mode = chatMode;
  chatWindow.dataset.mode = chatMode;
  savePreference(CHAT_MODE_KEY, chatMode);
}

document.querySelectorAll('[name="chat_mode"]').forEach(input => {
  input.addEventListener('change', () => setChatMode(input.value));
});

document.querySelector('#chatClear').addEventListener('click', () => {
  const messages = document.querySelector('#chatMessages');
  messages.replaceChildren();
  appendChatMessage(
    'assistant',
    'Halo! Saya Asisten Klinik Hewan. Ada yang bisa saya bantu seputar klinik, gejala awal hewan, atau pendaftaran?'
  );
  document.querySelector('#chatInput').focus();
});

document.querySelector('#refreshBtn').addEventListener('click', () => {
  const active = document.querySelector('.nav-link.active')?.dataset.view;
  if (active === 'queue') loadQueue();
  if (active === 'search') document.querySelector('#searchForm').requestSubmit();
});

async function loadQueue() {
  const list = document.querySelector('#queueList');
  list.innerHTML = '<div class="empty">Memuat antrean...</div>';
  try {
    const result = await api('/api/queue');
    if (!result.data.length) {
      list.innerHTML = emptyState('Antrean masih kosong', 'Pasien yang terdaftar akan muncul di sini.');
      return;
    }
    list.innerHTML = result.data.map(item => {
      const age = formatAge(item.age_value, item.age_unit);
      const biosecurityFlag = isBiosecurityRisk(`${item.complaint || ''} ${item.ai_summary || ''}`);
      return `
        <article class="queue-card ${item.urgency === 'darurat' ? 'emergency' : ''}">
          <div class="queue-number">${escapeHtml(String(item.queue_number || '-'))}</div>
          <div>
            <strong>${escapeHtml(item.pet_name)} <span class="muted">(${escapeHtml(item.species)})</span></strong>
            <span class="muted">${escapeHtml(item.owner_name)} · ${escapeHtml(item.owner_phone)}</span>
            ${age ? `<br><span class="muted">Umur ${escapeHtml(age)}</span>` : ''}
            ${biosecurityFlag ? '<br><span class="badge sedang">Potensi penularan</span> <span class="muted">Beri tahu staf untuk penempatan terpisah.</span>' : ''}
            <br><span class="badge ${escapeHtml(item.urgency)}">${escapeHtml(item.urgency.toUpperCase())}</span>
          </div>
          <div>
            <strong>Keluhan</strong>
            <span class="muted">${escapeHtml(item.ai_summary || item.complaint)}</span>
            <br><span class="muted">Status: ${escapeHtml(item.status)}</span>
          </div>
          <div class="queue-actions">
            ${item.status === 'menunggu' ? `<button class="secondary" data-action="status" data-status="diperiksa" data-id="${item.id}">Periksa</button>` : ''}
            ${item.status === 'diperiksa' ? `<button class="primary" data-action="status" data-status="selesai" data-id="${item.id}">Selesai</button>` : ''}
            <button class="danger" data-action="cancel" data-id="${item.id}">Batal</button>
          </div>
        </article>
      `;
    }).join('');
  } catch {
    list.innerHTML = emptyState('Antrean belum dapat dimuat', 'Silakan segarkan kembali dalam beberapa saat.');
  }
}

document.querySelector('#queueList').addEventListener('click', async event => {
  const button = event.target.closest('button[data-action]');
  if (!button) return;
  if (button.dataset.action === 'status') {
    try {
      await api(`/api/visits/${button.dataset.id}/status`, {
        method: 'PATCH',
        body: JSON.stringify({ status: button.dataset.status }),
      });
      loadQueue();
    } catch { alert('Status kunjungan belum dapat diperbarui. Coba lagi.'); }
  } else {
    document.querySelector('[name="visit_id"]').value = button.dataset.id;
    document.querySelector('#cancelDialog').showModal();
  }
});

document.querySelector('#confirmCancel').addEventListener('click', async () => {
  const form = document.querySelector('#cancelForm');
  const visitId = form.elements.visit_id.value;
  try {
    await api(`/api/visits/${visitId}/cancel`, {
      method: 'POST',
      body: JSON.stringify({ reason: form.elements.reason.value }),
    });
    document.querySelector('#cancelDialog').close();
    form.reset();
    loadQueue();
  } catch { alert('Kunjungan belum dapat dibatalkan. Coba lagi.'); }
});

function syncTriageMode() {
  const form = document.querySelector('#registerForm');
  const useAi = form.elements.triage_mode.value === 'ai';
  const button = document.querySelector('#analyzeBtn');
  const box = document.querySelector('#aiResult');
  const modeBadge = document.querySelector('#triageModeBadge');

  button.hidden = !useAi;
  button.disabled = false;
  button.textContent = 'Analisis dengan AI';
  modeBadge.textContent = useAi ? 'AI Aktif' : 'Manual';
  modeBadge.dataset.mode = useAi ? 'ai' : 'manual';

  if (!useAi) {
    if (activeTriageController) {
      activeTriageController.abort();
      activeTriageController = null;
    }
    window.clearTimeout(triageTimeoutId);
    triageTimeoutId = null;
    form.querySelector('button[type="submit"]').disabled = false;
    pendingTriage = null;
    form.elements.urgency_source.value = 'manual';
    box.classList.remove('hidden');
    box.innerHTML = '<div class="triage-manual-note"><span class="mode-badge" data-mode="manual">Manual</span><span>Isi ringkasan dan urgensi sesuai penilaian staf.</span></div>';
    return;
  }

  form.querySelector('button[type="submit"]').disabled = Boolean(activeTriageController);
  box.classList.add('hidden');
  box.replaceChildren();
}

document.querySelectorAll('[name="triage_mode"]').forEach(input => {
  input.addEventListener('change', () => {
    triageModePreference = input.value;
    savePreference(TRIAGE_MODE_KEY, triageModePreference);
    syncTriageMode();
  });
});

function normalizeClinicalInput(input) {
  return String(input || '')
    .replace(/[^\p{L}\p{N}\s.,°º/%-]/gu, ' ')
    .replace(/[ \t]+/g, ' ')
    .replace(/([!?.,;:])\1+/g, '$1')
    .trim();
}

function canonicalClinicalText(input) {
  let text = normalizeClinicalInput(input).toLocaleLowerCase('id-ID');
  const synonyms = [
    [/\b(?:hit\s+by\s+(?:a\s+)?(?:car|vehicle|motorcycle|motorbike|bike)|struck\s+by\s+(?:a\s+)?vehicle|run\s+over|road\s+traffic\s+accident|car\s+accident)\b/gu, ' tertabrak '],
    [/\b(?:seizures?|convulsions?|fits?|ayan)\b/gu, ' kejang '],
    [/\bkejang\s*[- ]?2\b/gu, ' kejang '],
    [/\b(?:dyspnea|shortness\s+of\s+breath|difficulty\s+breathing|trouble\s+breathing|labou?red\s+breathing|cannot\s+breathe|can.t\s+breathe|(?:susah|sulit|sukar)\s+(?:nafas|napas)|ngos(?:-|\s)?ngosan|megap(?:-|\s)?megap)\b/gu, ' sesak '],
    [/\b(?:fainted|fainting|passed\s+out|unconscious|collapse[sd]?)\b/gu, ' tidak sadar '],
    [/\b(?:poison(?:ed|ing)?|toxin\s+exposure|overdoses?)\b/gu, ' keracunan '],
    [/\b(?:bleeding|haemorrhage|hemorrhage)\b/gu, ' pendarahan '],
    [/\b(?:fractures?|broken\s+bones?)\b/gu, ' patah '],
    [/\b(?:paralysis|paralyzed|paralysed)\b/gu, ' lumpuh '],
    [/\b(?:burn(?:ed|t|s)?|scald(?:ed|s)?)\b/gu, ' luka bakar '],
    [/\b(?:major\s+trauma|serious\s+trauma)\b/gu, ' trauma berat '],
    [/\b(?:blood\s+in\s+(?:the\s+)?vomit|bloody\s+vomit)\b/gu, ' muntah darah '],
    [/\b(?:bloody\s+diarrh?ea|blood\s+in\s+(?:the\s+)?stools?)\b/gu, ' diare darah '],
    [/\b(?:vomit(?:ed|ing)?|emesis|muntah2)\b/gu, ' muntah '],
    [/\b(?:diarr(?:h?e|ho)e?a|loose\s+stools?|diare2|mencret2)\b/gu, ' diare '],
    [/\b(?:fever|febrile)\b/gu, ' demam '],
    [/\b(?:lethargy|lethargic|weakness|weak)\b/gu, ' lemas '],
    [/\b(?:cough(?:ing)?|sneeze|sneezing)\b/gu, ' batuk '],
    [/\b(?:not eating|loss of appetite|poor appetite|anorexia)\b/gu, ' tidak mau makan '],
    [/\b(?:shock)\b/gu, ' syok '],
    [/\b(?:severe dehydration)\b/gu, ' dehidrasi berat '],
    [/\b(?:pale gums?)\b/gu, ' gusi pucat '],
    [/\b(?:fell|fallen|falling|fall)\s+(?:from|off)\b/gu, ' jatuh dari '],
  ];
  for (const [pattern, replacement] of synonyms) text = text.replace(pattern, replacement);
  return text.replace(/\s+/g, ' ').trim();
}

function isHighFallComplaint(complaint) {
  const text = canonicalClinicalText(complaint);
  const significantFall = /\b(?:jatuh|terjatuh|terjun|fell|fallen|falling|fall)\b[\s\S]{0,80}\b(?:ketinggian\s+signifikan|significant\s+height|[1-9]\s*(?:lantai|floors?)|lantai\s+[1-9])\b/u.exec(text);
  if (significantFall && hasUnnegatedClinicalPhrase(text, significantFall[0])) return true;

  const measuredFall = /\b(?:jatuh|terjatuh|terjun|fell|fallen|falling|fall)\b[\s\S]{0,80}\b(\d+(?:[,.]\d+)?)\s*(?:meter|metre|meters|metres|m)\b/u.exec(text);
  return Boolean(measuredFall && Number(measuredFall[1].replace(',', '.')) >= 2
    && hasUnnegatedClinicalPhrase(text, measuredFall[0]));
}

function hasUnnegatedClinicalPhrase(text, phrase) {
  let position = text.indexOf(phrase);
  while (position !== -1) {
    const prefix = text.slice(Math.max(0, position - 32), position);
    if (!/(?:tidak\s+ada|tanpa|tidak|bukan|tak|no|without|not|never)\s*$/u.test(prefix)) return true;
    position = text.indexOf(phrase, position + phrase.length);
  }
  return false;
}

function isHighEnergyTraumaComplaint(complaint) {
  const text = `${normalizeClinicalInput(complaint)} ${canonicalClinicalText(complaint)}`.toLocaleLowerCase('id-ID');
  const highEnergyPatterns = [
    /\b(?:energi\s+tinggi|high.energy|kecepatan\s+tinggi|high.speed|benturan\s+(?:sangat\s+)?keras|tabrakan\s+(?:sangat\s+)?keras)\b/u,
    /\b(?:terlempar|terpental)\s+(?:sangat\s+)?keras\b/u,
    /\bterjepit\s+(?:kuat|keras|berat)\b/u,
  ];
  return highEnergyPatterns.some(pattern => {
    const match = pattern.exec(text);
    return Boolean(match && hasUnnegatedClinicalPhrase(text, match[0]));
  });
}

function isEmergencyTriageComplaint(complaint) {
  const text = `${normalizeClinicalInput(complaint)} ${canonicalClinicalText(complaint)}`.toLocaleLowerCase('id-ID');
  const redFlags = [
    'sesak napas', 'sesak', 'susah bernapas', 'sulit bernapas', 'tidak bisa bernapas',
    'tidak bisa bernafas', 'dyspnea', 'respiratory distress', 'ngos-ngosan',
    'perdarahan aktif', 'pendarahan aktif', 'perdarahan banyak', 'pendarahan banyak',
    'berdarah banyak', 'darah mengucur', 'active bleeding', 'significant bleeding',
    'pingsan', 'tidak sadar', 'stupor', 'koma', 'kejang', 'seizure',
    'gusi pucat', 'gusi dingin', 'gusi biru', 'gusi sianosis', 'sianosis',
    'nyeri hebat', 'nyeri berat', 'sakit sekali', 'severe acute pain',
    'muntah darah', 'diare darah', 'hematemesis', 'bloody vomit', 'bloody diarrhea',
    'deformitas', 'deformity', 'patah tulang terbuka', 'fraktur terbuka', 'open fracture',
    'tidak mampu menumpu', 'tidak bisa menapak', 'tidak mampu berdiri', 'unable to bear weight',
  ];
  const hasRedFlag = redFlags.some(term => hasUnnegatedClinicalPhrase(text, term));
  return hasRedFlag || isHighEnergyTraumaComplaint(complaint) || isHighFallComplaint(complaint);
}

function isMechanicalComplaint(complaint) {
  return /\b(?:jatuh|terjatuh|terjun|tertabrak|ketabrak|tetabrak|tabrak|terlempar|terpental|terjepit|melompat|lompat|tersenggol|terbentur|benturan|fell|collision)\b/u.test(canonicalClinicalText(complaint));
}

function mechanicalMissingInfo(complaint) {
  const text = canonicalClinicalText(complaint);
  const missing = [];
  if (!/\b(?:sadar|tidak sadar|pingsan|stupor|koma|responsif|unconscious|lari)\b/u.test(text)) missing.push('kesadaran/responsivitas');
  if (!/\b(?:napas|pernapasan|bernapas|bernafas|sesak|dyspnea|breathing)\b/u.test(text)) missing.push('status napas');
  if (!/\b(?:perdarahan|pendarahan|berdarah|darah|luka|lecet|robek|bleeding|wound)\b/u.test(text)) missing.push('perdarahan/luka');
  if (!/\b(?:nyeri|sakit|kesakitan|pain)\b/u.test(text)) missing.push('nyeri');
  if (!/\b(?:jalan|berjalan|menapak|pincang|bergerak|gerak|lari|lumpuh|walk)\b/u.test(text)) missing.push('kemampuan berjalan/bergerak');
  if (/\b(?:jatuh|terjatuh|terjun|fell)\b/u.test(text)
    && !/\b(?:\d+(?:[,.]\d+)?\s*(?:meter|metre|m|lantai|floor)|ketinggian\s+(?:rendah|signifikan)|height)\b/u.test(text)) {
    missing.unshift('ketinggian jatuh');
  }
  if (/\b(?:tabrak|tertabrak|ketabrak|tersenggol|terbentur|benturan)\b/u.test(text)
    && !/\b(?:kecepatan\s+tinggi|high.speed|energi\s+tinggi|high.energy|pelan|ringan|keras)\b/u.test(text)) {
    missing.unshift('kecepatan/kerasnya benturan');
  }
  if (!/\b(?:tadi|kemarin|hari ini|jam|menit|sejak|mulai|pagi|siang|malam|yesterday|today|hours?|minutes?|since|started)\b/u.test(text)) missing.push('waktu mulai kejadian');
  return missing;
}

function isBiosecurityRisk(input) {
  const text = canonicalClinicalText(input);
  return /\b(?:rabies|leptosp(?:ira|irosis)?|toxoplas(?:ma|mosis)?|kurap|ringworm|scabies|sarcoptic|flu burung|avian influenza|bird flu|zoonosis|zoonotic|zoonotik|biosekuriti|gigitan manusia|digigit manusia|human bite)\b/u.test(text);
}

function isAmbiguousComplaint(input) {
  const text = canonicalClinicalText(input);
  const knownClinicalTerms = /\b(?:muntah|diare|mencret|demam|lemas|batuk|pilek|bersin|gatal|luka|bengkak|tidak mau makan|sesak|kejang|berdarah|patah|tabrak|jatuh|keracunan|pingsan|vomit|diarrhea|fever|cough|seizure|pain|itch|swelling)\b/u;
  return (text.split(/\s+/u).length < 7 || /\b(?:aneh|tidak biasa|nggak jelas|gak jelas|weird|not itself|something wrong)\b/u.test(text))
    && !knownClinicalTerms.test(text);
}

function addInterpretationNote(summary, complaint) {
  if (!isAmbiguousComplaint(complaint)) return summary;
  const note = detectMessageLanguage(complaint) === 'en'
    ? ' Interpretation note: the complaint is unclear; clarify the main sign and when it started.'
    : ' Catatan interpretasi: keluhan belum spesifik; klarifikasi gejala utama dan kapan mulai.';
  return `${summary.slice(0, Math.max(0, 500 - note.length)).trimEnd()}${note}`;
}

function addBiosecurityNote(summary, complaint) {
  if (!isBiosecurityRisk(complaint) || /\b(?:biosekuriti|zoonosis|penularan)\b/i.test(summary)) return summary;
  const note = ' Biosekuriti: beri tahu staf sebelum tiba untuk penempatan terpisah.';
  return `${summary.slice(0, Math.max(0, 500 - note.length)).trimEnd()}${note}`;
}

function triageAttention(urgency, complaint, diagnostics = null) {
  const english = detectMessageLanguage(complaint) === 'en';
  if (urgency === 'darurat') {
    if (isHighFallComplaint(complaint)) {
      return english
        ? 'A high fall needs immediate care. Check breathing and bleeding, avoid unnecessary movement, and go to a veterinary clinic now.'
        : 'Trauma akibat jatuh dari ketinggian perlu penanganan segera. Cek pernapasan dan perdarahan, hindari pergerakan berlebih, lalu bawa ke klinik.';
    }
    if (isHighEnergyTraumaComplaint(complaint)) {
      return english
        ? 'Major trauma needs immediate care. Minimize movement, do not press the injured area, and go to a clinic now.'
        : 'Trauma berat perlu penanganan segera. Minimalkan pergerakan, jangan menekan bagian yang cedera, dan bawa ke klinik sekarang.';
    }
    if (/\b(?:sesak|tidak bisa bernapas|tidak bisa bernafas|kejang|pingsan|tidak sadar|pendarahan|gusi pucat|sianosis|nyeri hebat|muntah darah|diare darah|keracunan|luka bakar)\b/u.test(canonicalClinicalText(complaint))) {
      return english
        ? 'This critical condition needs immediate care. Prioritize breathing, consciousness, and bleeding; do not delay travel to a clinic.'
        : 'Kondisi kritis perlu penanganan segera. Prioritaskan pernapasan, kesadaran, dan perdarahan; jangan menunda perjalanan ke klinik.';
    }
    return english
      ? 'Immediate care is needed. Check breathing and bleeding, avoid unnecessary movement, and go to a clinic now.'
      : 'Butuh penanganan segera. Cek pernapasan dan perdarahan, hindari pergerakan berlebih, lalu segera bawa ke klinik.';
  }
  if (urgency === 'sedang') {
    if (isMechanicalComplaint(complaint)) {
      const missing = diagnostics?.missing_info
        || diagnostics?.cdss?.missing_info
        || mechanicalMissingInfo(complaint);
      const labels = english
        ? {
          'ketinggian jatuh': 'fall height',
          'kecepatan/kerasnya benturan': 'impact speed/force',
          'kesadaran/responsivitas': 'consciousness/responsiveness',
          'status napas': 'breathing',
          'perdarahan/luka': 'bleeding/injuries',
          nyeri: 'pain',
          'kemampuan berjalan/bergerak': 'ability to walk/move',
          'waktu mulai kejadian': 'onset/time of occurrence',
        }
        : {};
      const missingText = missing.length
        ? ` ${english ? 'Clarify the information not yet reported: ' : 'Klarifikasi informasi yang belum tersedia: '}${missing.map(item => labels[item] || item).join(', ')}.`
        : '';
      return english
        ? `Monitor for changes and arrange a veterinary assessment soon.${missingText}`
        : `Pantau perubahan kondisi dan minta dokter hewan menilai dalam waktu dekat.${missingText}`;
    }
    const missing = diagnostics?.missing_info || diagnostics?.cdss?.missing_info || [];
    const missingText = missing.length
      ? ` ${english ? 'Clarify: ' : 'Klarifikasi: '}${missing.join(', ')}.`
      : '';
    return english
      ? `Monitor for changes and arrange a scheduled veterinary assessment.${missingText}`
      : `Pantau perubahan dan atur evaluasi dokter hewan terjadwal.${missingText}`;
  }
  if (isMechanicalComplaint(complaint)) {
    const missing = diagnostics?.missing_info
      || diagnostics?.cdss?.missing_info
      || mechanicalMissingInfo(complaint);
    const missingText = missing.length
      ? ` ${english ? 'Clarify the information not yet reported: ' : 'Klarifikasi informasi yang belum tersedia: '}${missing.join(', ')}.`
      : '';
    return english
      ? `Routine observation: check comfort and basic activity, and monitor for changes.${missingText}`
      : `Observasi rutin: cek kenyamanan dan aktivitas dasar, lalu pantau perubahan.${missingText}`;
  }
  return english
    ? 'Observe comfort and basic activity routinely, and monitor for changes.'
    : 'Amati kenyamanan dan aktivitas dasar secara rutin, lalu pantau perubahan.';
}

function renderTriageResult(status = '') {
  const box = document.querySelector('#aiResult');
  if (!pendingTriage) return;
  const biosecurityNote = isBiosecurityRisk(pendingTriage.complaint)
    ? '<div class="triage-attention"><strong>Potensi risiko penularan</strong><p>Batasi kontak dengan hewan lain dan beri tahu staf sebelum tiba agar penempatan terpisah dapat diatur.</p></div>'
    : '';
  const badge = pendingTriage.source === 'ai'
    ? 'AI'
    : pendingTriage.source === 'manual' ? 'Manual' : 'Saran awal';
  const actions = pendingTriage.applied
    ? '<button class="secondary" type="button" data-triage-action="edit">Edit Manual</button>'
    : '<button class="primary" type="button" data-triage-action="apply">Terapkan ke Form</button><button class="secondary" type="button" data-triage-action="edit">Edit Manual</button>';

  box.classList.remove('hidden');
  box.innerHTML = `
    <article class="triage-result-card">
      <div class="triage-result-heading">
        <span class="mode-badge" data-mode="${pendingTriage.source === 'ai' ? 'ai' : pendingTriage.source === 'manual' ? 'manual' : 'quick'}">${badge}</span>
        <span class="muted">${escapeHtml(status || 'Tinjau usulan sebelum disimpan.')}</span>
      </div>
      <div class="triage-result-grid">
        <div>
          <span class="triage-result-label">Ringkasan</span>
          <p>${escapeHtml(pendingTriage.summary)}</p>
        </div>
        <div>
          <span class="triage-result-label">Urgensi</span>
          <span class="badge ${escapeHtml(pendingTriage.urgency)}">${escapeHtml(urgencyLabel(pendingTriage.urgency))}</span>
        </div>
      </div>
      <div class="triage-attention">
        <strong>Poin perhatian</strong>
        <p>${escapeHtml(triageAttention(pendingTriage.urgency, pendingTriage.complaint, pendingTriage.diagnostics))}</p>
      </div>
      ${biosecurityNote}
      <div class="triage-result-actions">
        ${actions}
        <button class="secondary" type="button" data-triage-action="retry">Ulangi Analisis</button>
      </div>
    </article>
  `;
}

function applyTriageSuggestion(editManually = false) {
  if (!pendingTriage) return;
  const form = document.querySelector('#registerForm');
  pendingTriage.summary = addBiosecurityNote(pendingTriage.summary, pendingTriage.complaint);
  form.elements.summary.value = pendingTriage.summary;
  form.elements.urgency.value = pendingTriage.urgency;
  form.elements.urgency_source.value = editManually ? 'manual' : pendingTriage.source;
  pendingTriage.applied = true;
  pendingTriage.status = editManually ? 'Siap disunting manual.' : 'Usulan diterapkan ke form.';
  if (editManually) {
    pendingTriage = null;
    document.querySelector('#triageModeManual').checked = true;
    triageModePreference = 'manual';
    savePreference(TRIAGE_MODE_KEY, triageModePreference);
    syncTriageMode();
    form.elements.summary.focus();
    return;
  }
  renderTriageResult(pendingTriage.status);
}

document.querySelector('#aiResult').addEventListener('click', event => {
  const action = event.target.closest('button[data-triage-action]')?.dataset.triageAction;
  if (action === 'apply') applyTriageSuggestion();
  if (action === 'edit') applyTriageSuggestion(true);
  if (action === 'retry') analyzeTriage();
});

async function analyzeTriage() {
  const form = document.querySelector('#registerForm');
  if (form.elements.triage_mode.value !== 'ai') return;

  const complaint = normalizeClinicalInput(form.elements.complaint.value);
  if (!complaint) {
    form.elements.complaint.reportValidity();
    return;
  }
  const analysisText = complaint;

  const controller = new AbortController();
  activeTriageController = controller;
  let timedOut = false;
  const box = document.querySelector('#aiResult');
  const button = document.querySelector('#analyzeBtn');
  const submitButton = form.querySelector('button[type="submit"]');
  button.disabled = true;
  button.textContent = 'Menganalisis...';
  submitButton.disabled = true;
  pendingTriage = null;
  box.classList.remove('hidden');
  box.innerHTML = '<div class="triage-skeleton" aria-label="Menganalisis keluhan"><span></span><span></span><span></span></div>';
  const requestTimeoutId = window.setTimeout(() => {
    timedOut = true;
    controller.abort();
  }, 18000);
  triageTimeoutId = requestTimeoutId;

  try {
    const result = await api('/api/ai/analyze', {
      method: 'POST',
      body: JSON.stringify({ complaint: analysisText }),
      signal: controller.signal,
    });
    if (form.elements.triage_mode.value !== 'ai') return;

    pendingTriage = {
      summary: result.data.source === 'fallback' ? addInterpretationNote(result.data.summary, complaint) : result.data.summary,
      urgency: isEmergencyTriageComplaint(analysisText) ? 'darurat' : result.data.urgency,
      source: result.data.source === 'ai' ? 'ai' : 'fallback',
      complaint: analysisText,
      diagnostics: result.data.diagnostics || null,
      applied: false,
    };
    renderTriageResult();
  } catch {
    if (controller.signal.aborted && !timedOut) return;
    const fallback = localTriageFallback(analysisText);
    pendingTriage = {
      summary: addInterpretationNote(fallback.summary, complaint),
      urgency: fallback.urgency,
      source: 'fallback',
      complaint: analysisText,
      diagnostics: { missing_info: fallback.missing_info },
      applied: false,
    };
    renderTriageResult();
  } finally {
    window.clearTimeout(requestTimeoutId);
    if (triageTimeoutId === requestTimeoutId) triageTimeoutId = null;
    if (activeTriageController === controller) {
      activeTriageController = null;
      button.disabled = false;
      button.textContent = 'Analisis dengan AI';
      submitButton.disabled = false;
    }
  }
}

document.querySelector('#analyzeBtn').addEventListener('click', analyzeTriage);

function markTriageAsManual() {
  const form = document.querySelector('#registerForm');
  form.elements.urgency_source.value = 'manual';
  if (pendingTriage) {
    pendingTriage.summary = form.elements.summary.value;
    pendingTriage.urgency = form.elements.urgency.value;
    pendingTriage.source = 'manual';
    pendingTriage.applied = true;
    renderTriageResult('Diubah manual.');
  }
}

function localTriageFallback(complaint) {
  const normalizedComplaint = normalizeClinicalInput(complaint);
  const text = canonicalClinicalText(normalizedComplaint);
  const moderateTerms = [
    'demam', 'muntah', 'diare', 'tidak mau makan', 'lemas', 'luka', 'infeksi',
    'bengkak', 'memar', 'lecet', 'pincang', 'nyeri', 'batuk', 'pilek', 'mata merah',
  ];

  let urgency = 'rendah';
  if (isEmergencyTriageComplaint(complaint)) {
    urgency = 'darurat';
  } else if (isMechanicalComplaint(complaint)) {
    const unspecifiedFall = /\b(?:jatuh|terjatuh|terjun|fell)\b/u.test(text)
      && !/\b(?:\d+(?:[,.]\d+)?\s*(?:meter|metre|m|lantai|floor)|ketinggian\s+(?:rendah|signifikan)|height)\b/u.test(text);
    const reportedConcern = moderateTerms.some(term => hasUnnegatedClinicalPhrase(text, term));
    urgency = unspecifiedFall || reportedConcern ? 'sedang' : 'rendah';
  } else if (moderateTerms.some(term => hasUnnegatedClinicalPhrase(text, term))) {
    urgency = 'sedang';
  }

  let summary = (normalizedComplaint.split(/\s*Konteks klinis pasien\s*:/i, 1)[0] || normalizedComplaint).trim();
  const sentences = summary.match(/[^.!?]+[.!?]?/g);
  if (sentences && sentences.length > 2) {
    summary = sentences.slice(0, 2).join(' ').trim();
  }
  if (summary.length > 240) {
    summary = `${summary.slice(0, 239).replace(/\s+\S*$/, '').trimEnd()}…`;
  }
  if (summary) {
    summary = summary[0].toLocaleUpperCase('id-ID') + summary.slice(1);
    if (!/[.!?…]$/.test(summary)) summary += '.';
  }
  return {
    summary,
    urgency,
    missing_info: isMechanicalComplaint(complaint) ? mechanicalMissingInfo(complaint) : [],
  };
}

function urgencyLabel(urgency) {
  const labels = { rendah: 'Rendah', sedang: 'Sedang', darurat: 'Darurat' };
  return labels[urgency] || 'Rendah';
}

const ageYearsInput = document.querySelector('#ageYears');
const ageMonthsInput = document.querySelector('#ageMonths');
const ageValueField = document.querySelector('#ageValue');
const ageUnitField = document.querySelector('#ageUnit');
const agePreview = document.querySelector('#agePreview');

function formatAgeNumber(value) {
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(value);
}

function formatAge(ageValue, ageUnit) {
  if (ageValue == null || ageValue === '' || !ageUnit) return '';
  const value = Number(ageValue);
  if (!Number.isFinite(value) || value < 0) return '';
  if (ageUnit === 'hari') return `${formatAgeNumber(value)} hari`;

  const totalMonths = ageUnit === 'tahun' ? value * 12 : ageUnit === 'bulan' ? value : null;
  if (totalMonths === null) return '';
  const roundedMonths = Math.round(totalMonths);
  if (Number.isSafeInteger(roundedMonths) && Math.abs(totalMonths - roundedMonths) < 0.000001) {
    const years = Math.floor(roundedMonths / 12);
    const months = roundedMonths % 12;
    if (years > 0 && months > 0) return `${years} thn ${months} bln`;
    if (years > 0) return `${years} thn`;
    return `${formatAgeNumber(totalMonths)} bln`;
  }
  return ageUnit === 'tahun' ? `${formatAgeNumber(value)} thn` : `${formatAgeNumber(value)} bln`;
}

function updateAgePreview() {
  ageYearsInput.setCustomValidity('');

  if (!ageYearsInput.validity.valid || !ageMonthsInput.validity.valid) {
    ageValueField.value = '';
    ageUnitField.value = '';
    agePreview.textContent = 'Tahun harus bilangan bulat ≥ 0 dan bulan 0–11.';
    return;
  }

  if (!ageWasEdited) {
    const storedAge = formatAge(ageValueField.value, ageUnitField.value);
    agePreview.textContent = storedAge
      ? `Umur tersimpan: ${storedAge}. Isi tahun/bulan untuk mengubah.`
      : 'Umur opsional; isi tahun dan/atau bulan.';
    return;
  }

  ageValueField.value = '';
  ageUnitField.value = '';
  const yearText = ageYearsInput.value;
  const monthText = ageMonthsInput.value;
  if (yearText === '' && monthText === '') {
    agePreview.textContent = 'Umur tidak diisi (opsional).';
    return;
  }

  const totalMonths = (yearText === '' ? 0 : Number(yearText)) * 12
    + (monthText === '' ? 0 : Number(monthText));
  if (!Number.isSafeInteger(totalMonths) || totalMonths > 999999) {
    ageYearsInput.setCustomValidity('Total umur tidak boleh melebihi batas yang dapat disimpan.');
    agePreview.textContent = 'Total umur terlalu besar untuk disimpan.';
    return;
  }

  ageValueField.value = String(totalMonths);
  ageUnitField.value = 'bulan';
  agePreview.textContent = `Tersimpan: ${formatAge(totalMonths, 'bulan')}.`;
}

function setAgeFieldsFromStored(ageValue, ageUnit) {
  ageWasEdited = false;
  ageValueField.value = ageValue == null ? '' : String(ageValue);
  ageUnitField.value = ageUnit || '';
  ageYearsInput.value = '';
  ageMonthsInput.value = '';
  ageYearsInput.setCustomValidity('');

  const hasAge = ageValue != null && String(ageValue).trim() !== '';
  const value = hasAge ? Number(ageValue) : NaN;
  let totalMonths = null;
  if (hasAge && ageUnit === 'tahun') totalMonths = value * 12;
  else if (hasAge && ageUnit === 'bulan') totalMonths = value;
  if (Number.isSafeInteger(totalMonths) && totalMonths >= 0) {
    const years = Math.floor(totalMonths / 12);
    const months = totalMonths % 12;
    if (totalMonths === 0) {
      ageYearsInput.value = '0';
      ageMonthsInput.value = '0';
    } else {
      ageYearsInput.value = years > 0 ? String(years) : '';
      ageMonthsInput.value = months > 0 ? String(months) : '';
    }
  }
  updateAgePreview();
}

function resetAgeFields() {
  setAgeFieldsFromStored('', '');
}

[ageYearsInput, ageMonthsInput].forEach(input => {
  input.addEventListener('input', () => {
    ageWasEdited = true;
    updateAgePreview();
  });
});

document.querySelector('.age-quick-fills').addEventListener('click', event => {
  const button = event.target.closest('button[data-age-years]');
  if (!button) return;
  ageYearsInput.value = button.dataset.ageYears;
  ageMonthsInput.value = button.dataset.ageMonths;
  ageWasEdited = true;
  updateAgePreview();
});

document.querySelector('[name="urgency"]').addEventListener('change', markTriageAsManual);
document.querySelector('[name="summary"]').addEventListener('change', markTriageAsManual);

document.querySelector('#registerForm').addEventListener('submit', async event => {
  event.preventDefault();
  const form = event.currentTarget;
  const error = document.querySelector('#registerError');
  const success = document.querySelector('#registerSuccess');
  const submitButton = form.querySelector('button[type="submit"]');
  error.textContent = '';
  success.textContent = '';
  const formData = new FormData(form);
  const data = Object.fromEntries(formData);
  delete data.triage_mode;
  data.pet_id = data.pet_id ? Number(data.pet_id) : 0;
  data.age_value = data.age_value === '' ? null : Number(data.age_value);
  data.summary = addBiosecurityNote(String(data.summary || ''), String(data.complaint || ''));
  submitButton.disabled = true;
  submitButton.textContent = 'Mendaftarkan...';
  try {
    await api('/api/patients/register', {
      method: 'POST',
      body: JSON.stringify(data),
    });
    form.reset();
    resetAgeFields();
    document.querySelector('#aiResult').classList.add('hidden');
    pendingTriage = null;
    document.querySelector(`#triageMode${triageModePreference === 'manual' ? 'Manual' : 'Ai'}`).checked = true;
    syncTriageMode();
    success.textContent = 'Pasien berhasil didaftarkan ke antrean.';
    showAppNotice(success.textContent);
    switchView('queue');
  } catch {
    error.textContent = 'Pendaftaran belum berhasil. Coba kembali atau hubungi staf klinik.';
  } finally {
    submitButton.disabled = false;
    submitButton.textContent = 'Daftarkan ke Antrean';
  }
});

document.querySelector('#registerForm').addEventListener('input', () => {
  document.querySelector('#registerError').textContent = '';
  document.querySelector('#registerSuccess').textContent = '';
});

document.querySelector('#searchForm').addEventListener('submit', async event => {
  event.preventDefault();
  const query = document.querySelector('#searchInput').value.trim();
  const resultBox = document.querySelector('#searchResults');
  resultBox.innerHTML = '<div class="empty">Mencari...</div>';
  try {
    const result = await api('/api/search?q=' + encodeURIComponent(query));
    if (!result.data.length) {
      resultBox.innerHTML = emptyState('Pasien belum ditemukan', 'Coba gunakan nama hewan atau nomor HP pemilik.');
      return;
    }
    resultBox.innerHTML = result.data.map(patient => {
      const age = formatAge(patient.age_value, patient.age_unit);
      return `
        <article class="patient-card">
          <div class="patient-header">
            <div><strong>${escapeHtml(patient.pet_name)}</strong> · ${escapeHtml(patient.species)}${patient.breed ? ' · ' + escapeHtml(patient.breed) : ''}${age ? ' · ' + escapeHtml(age) : ''}</div>
            <button class="secondary" data-patient-id="${patient.pet_id}" data-owner-name="${escapeAttribute(patient.owner_name)}" data-owner-phone="${escapeAttribute(patient.owner_phone)}" data-pet-name="${escapeAttribute(patient.pet_name)}" data-species="${escapeAttribute(patient.species)}" data-breed="${escapeAttribute(patient.breed || '')}" data-age-value="${escapeAttribute(patient.age_value == null ? '' : patient.age_value)}" data-age-unit="${escapeAttribute(patient.age_unit || '')}">Daftar kunjungan baru</button>
          </div>
          <div class="muted">${escapeHtml(patient.owner_name)} · ${escapeHtml(patient.owner_phone)}</div>
          ${patient.visits.map(visit => `
            <div class="visit-row">
              <span>${escapeHtml(formatDate(visit.visit_date))}</span>
              <span>${escapeHtml(visit.summary || visit.complaint)}${isBiosecurityRisk(`${visit.complaint || ''} ${visit.summary || ''}`) ? '<br><span class="badge sedang">Potensi penularan — beri tahu staf</span>' : ''}</span>
              <span class="badge ${escapeHtml(visit.status === 'batal' ? 'darurat' : visit.urgency)}">${escapeHtml(visit.status === 'batal' ? 'Batal' : visit.status)}</span>
            </div>
          `).join('')}
        </article>
      `;
    }).join('');
  } catch {
    resultBox.innerHTML = emptyState('Pencarian belum dapat dilakukan', 'Coba beberapa saat lagi.');
  }
});

document.querySelector('#searchResults').addEventListener('click', event => {
  const button = event.target.closest('button[data-patient-id]');
  if (!button) return;
  const form = document.querySelector('#registerForm');
  form.elements.pet_id.value = button.dataset.patientId;
  form.elements.owner_name.value = button.dataset.ownerName;
  form.elements.owner_phone.value = button.dataset.ownerPhone;
  form.elements.pet_name.value = button.dataset.petName;
  form.elements.species.value = button.dataset.species;
  form.elements.breed.value = button.dataset.breed;
  setAgeFieldsFromStored(button.dataset.ageValue, button.dataset.ageUnit);
  switchView('register');
  form.elements.complaint.focus();
});

document.querySelector('#chatForm').addEventListener('submit', async event => {
  event.preventDefault();
  const input = document.querySelector('#chatInput');
  const button = document.querySelector('#chatSend');
  const loading = document.querySelector('#chatLoading');
  const messages = document.querySelector('#chatMessages');
  const message = input.value.trim();
  if (!message) return;

  const history = Array.from(messages.querySelectorAll('.chat-message'))
    .map(node => {
      const content = node.querySelector('.chat-message-text');
      if (!content) return null;
      return { role: node.classList.contains('user') ? 'Pengguna' : 'Asisten', text: content.textContent };
    })
    .filter(Boolean);
  appendChatMessage('user', message);
  input.value = '';
  if (chatMode === 'quick') {
    const reply = localChatReply(message, history);
    appendChatMessage('assistant', reply || 'Silakan tanyakan gejala umum, kondisi darurat, pendaftaran, atau persiapan ke dokter hewan.', 'Mode Cepat');
    input.focus();
    return;
  }

  input.disabled = true;
  button.disabled = true;
  document.querySelectorAll('[name="chat_mode"]').forEach(mode => { mode.disabled = true; });
  document.querySelector('#chatClear').disabled = true;
  messages.append(loading);
  loading.hidden = false;

  const controller = new AbortController();
  const timeoutId = window.setTimeout(() => controller.abort(), 22000);
  try {
    const response = await api('/api/chat', {
      method: 'POST',
      body: JSON.stringify({ message: buildChatContextMessage(history, message) }),
      signal: controller.signal,
    }, true);
    loading.hidden = true;
    const payload = response.data;
    const reply = payload && typeof payload === 'object' && !Array.isArray(payload)
      ? payload.reply
      : null;
    if (typeof reply !== 'string' || reply.trim() === '') {
      const detail = payload && typeof payload === 'object' && typeof payload.error === 'string'
        ? payload.error
        : 'Field "reply" tidak ada atau kosong.';
      throw new Error(`Balasan chat kosong atau tidak valid (HTTP ${response.status}): ${detail}`);
    }
    const formattedReply = formatChatReply(reply);
    const useLocalReply = /^Maaf, saya hanya dapat membantu/i.test(formattedReply)
      || /\b(?:Konfigurasi AI belum lengkap|Fallback lokal|is_placeholder)\b/i.test(formattedReply);
    appendChatMessage(
      'assistant',
      useLocalReply ? localChatReply(message, history) : formattedReply,
      useLocalReply ? 'Mode Cepat' : 'AI'
    );
  } catch {
    loading.hidden = true;
    appendChatMessage('assistant', localChatReply(message, history), 'Mode Cepat');
  } finally {
    window.clearTimeout(timeoutId);
    loading.hidden = true;
    input.disabled = false;
    button.disabled = false;
    document.querySelectorAll('[name="chat_mode"]').forEach(mode => { mode.disabled = false; });
    document.querySelector('#chatClear').disabled = false;
    if (!chatWindow.hidden) input.focus();
  }
});

function formatChatReply(reply) {
  return reply
    .replace(/\r\n?/g, '\n')
    .replace(/[ \t]+\n/g, '\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

function buildChatContextMessage(history, message) {
  if (!history.length) return message;
  const prefix = 'Konteks percakapan sebelumnya:\n';
  const suffix = '\nPesan terbaru pengguna: ';
  const lines = history.slice(-4).map(turn => `${turn.role}: ${turn.text}`).join('\n');
  const remaining = Math.max(0, 2000 - message.length - prefix.length - suffix.length);
  if (!remaining) return message;
  return `${prefix}${lines.slice(-remaining)}${suffix}${message}`;
}

function detectMessageLanguage(input) {
  const text = normalizeClinicalInput(input).toLocaleLowerCase('id-ID');
  const indonesian = (text.match(/\b(?:saya|aku|gue|gua|lu|kamu|anjing|kucing|hewan|sakit|muntah|diare|mencret|kejang|sesak|tolong|kenapa|bagaimana|sejak|berapa|makan|minum|antrean|daftar|nggak|enggak|gak|udah|belum|pipis|pup|sih|dong)\b/gu) || []).length;
  const english = (text.match(/\b(?:my|the|is|are|dog|cat|pet|sick|vomit|diarrhea|seizure|breathing|please|why|how|since|when|eating|drinking|queue|register|hit|car|fell|fall|urgent)\b/gu) || []).length;
  return english > indonesian ? 'en' : 'id';
}

function missingLocalQuestions(context, english) {
  const text = canonicalClinicalText(context);
  const questions = [];
  if (!/\b(?:sejak|mulai|kemarin|hari|jam|minggu|bulan|today|yesterday|last night|this morning|since|started|hours?|days?|weeks?|months?)\b/u.test(text)) {
    questions.push(english ? 'When did it start?' : 'Sejak kapan keluhan mulai?');
  }
  if (!/\b(?:berapa kali|frekuensi|kali sehari|\d+\s*x|once|twice|times?|per day|how often)\b/u.test(text)) {
    questions.push(english ? 'How often does it happen, and what does it look like?' : 'Seberapa sering terjadi dan seperti apa bentuknya?');
  }
  if (!/\b(?:makan|minum|urin|kencing|feses|berak|appetite|eating|drinking|urine|stool|poop)\b/u.test(text)) {
    questions.push(english ? 'Any changes in appetite, drinking, urination, or stool?' : 'Apakah makan, minum, urin, atau feses berubah?');
  }
  return questions.slice(0, 3);
}

function localChatReply(message, history = []) {
  const text = canonicalClinicalText(message);
  const context = [...history.filter(turn => turn.role === 'Pengguna').map(turn => turn.text), message].join(' ');
  const english = detectMessageLanguage(message) === 'en';

  if (isEmergencyTriageComplaint(text)) {
    let reply = english
      ? 'This may be an emergency. Go to a veterinary clinic now; do not wait for online advice. Keep the animal as still and safely transported as possible, and tell the clinic about breathing, consciousness, bleeding, trauma, or possible toxin exposure. This is not a diagnosis.'
      : 'Kondisi ini mungkin darurat. Segera menuju klinik hewan; jangan menunggu saran daring. Batasi pergerakan dan transportasikan dengan aman, lalu beri tahu klinik tentang napas, kesadaran, perdarahan, trauma, atau kemungkinan racun. Ini bukan diagnosis.';
    if (isBiosecurityRisk(text)) {
      reply += english
        ? ' Limit contact with other animals and tell staff about the possible infection risk before arrival.'
        : ' Batasi kontak dengan hewan lain dan beri tahu staf tentang kemungkinan risiko penularan sebelum tiba.';
    }
    return reply;
  }
  if (isBiosecurityRisk(text)) {
    return english
      ? 'This history may require infection-control precautions; it is not a diagnosis. Limit contact with other animals, wash hands, and tell clinic staff before arrival so they can arrange separation. If a person was bitten or exposed, contact a human healthcare professional.'
      : 'Riwayat ini mungkin memerlukan kewaspadaan penularan; ini bukan diagnosis. Batasi kontak dengan hewan lain, cuci tangan, dan beri tahu staf sebelum tiba agar penempatan terpisah dapat diatur. Jika seseorang tergigit atau terpapar, hubungi tenaga kesehatan manusia.';
  }
  if (/\b(?:kapan|tanda|kondisi|gejala).*\bdarurat\b|\bdarurat\b|\bemergency\b|\burgent\b/u.test(text)) {
    return english
      ? 'Seek urgent veterinary care for difficult breathing, heavy bleeding, seizures, unconsciousness, a major fall or collision, burns, or suspected poisoning. Do not delay care to continue chatting.'
      : 'Segera cari pertolongan dokter hewan bila ada sesak, perdarahan hebat, kejang, tidak sadar, jatuh dari ketinggian, tabrakan, luka bakar, atau dugaan keracunan. Jangan menunda pertolongan untuk melanjutkan chat.';
  }
  if (/\b(?:antrean|antrian|daftar|pendaftaran|giliran|queue|register|registration|appointment)\b/u.test(text)) {
    return english
      ? 'Registration steps:\n• Open Registration and enter owner and animal details.\n• Add the complaint, then choose AI triage or Manual.\n• Submit and follow the turn in Active Queue.'
      : 'Alur pendaftaran:\n• Buka menu Pendaftaran dan isi data pemilik serta hewan.\n• Masukkan keluhan, lalu pilih triage AI atau Manual.\n• Setelah mendaftar, pantau giliran di Antrean Aktif.';
  }
  if (/\b(?:persiapan|siapkan|sebelum|prepare|preparation|before).*\b(?:dokter|klinik|periksa|vet|clinic|visit)\b|\b(?:dokter|klinik|vet|clinic).*\b(?:persiapan|siapkan|prepare)\b/u.test(text)) {
    return english
      ? 'Before the visit, note when signs began and how they changed, and bring vaccine and medication records. Transport the animal safely; for an emergency, leave for the clinic now.'
      : 'Sebelum ke dokter hewan, catat kapan keluhan mulai dan perubahannya, serta siapkan riwayat vaksin dan obat. Bawa hewan dengan aman; bila darurat, segera menuju klinik.';
  }
  if (/\b(?:muntah|diare|mencret|demam|lemas|batuk|pilek|bersin|gatal|luka|bengkak|tidak mau makan|vomit|diarrhea|fever|lethargy|cough|sneeze|itch|wound|swelling)\b/u.test(text)) {
    const questions = missingLocalQuestions(context, english);
    const intro = english
      ? 'These signs can have different causes and cannot be diagnosed online. Arrange a veterinary assessment if they persist or worsen.'
      : 'Gejala ini dapat memiliki berbagai penyebab dan tidak bisa didiagnosis secara daring. Jadwalkan pemeriksaan dokter hewan bila menetap atau memburuk.';
    return `${intro}${questions.length ? `\n\n${questions.join('\n')}` : ''}`;
  }

  return english
    ? 'I can help with basic animal-health guidance, urgent warning signs, clinic services, and registration. I cannot diagnose online; please share the main sign and when it started.'
    : 'Saya dapat membantu informasi awal kesehatan hewan, tanda darurat, layanan klinik, dan pendaftaran. Saya tidak dapat menetapkan diagnosis secara daring; sebutkan gejala utama dan kapan mulai.';
}

function appendChatMessage(role, text, modeLabel = '') {
  const message = document.createElement('div');
  message.className = `chat-message ${role}`;
  if (modeLabel) {
    const mode = document.createElement('span');
    mode.className = 'chat-message-mode';
    mode.textContent = modeLabel;
    message.append(mode);
  }
  const content = document.createElement('span');
  content.className = 'chat-message-text';
  content.textContent = text;
  message.append(content);
  if (role === 'assistant') {
    if (/\b(darurat|sesak napas|pendarahan hebat|kejang|keracunan|tidak sadar)\b/i.test(text)) {
      message.classList.add('chat-message-urgent');
    }
    const copy = document.createElement('button');
    copy.className = 'chat-copy';
    copy.type = 'button';
    copy.textContent = 'Salin';
    copy.setAttribute('aria-label', 'Salin balasan Asisten');
    message.append(copy);
  }
  const messages = document.querySelector('#chatMessages');
  messages.append(message);
  messages.scrollTop = messages.scrollHeight;
}

document.querySelector('#chatMessages').addEventListener('click', async event => {
  const button = event.target.closest('button.chat-copy');
  if (!button) return;
  const text = button.closest('.chat-message').querySelector('.chat-message-text').textContent;
  try {
    await navigator.clipboard.writeText(text);
    button.textContent = 'Tersalin';
  } catch {
    button.textContent = 'Belum tersalin';
  }
  window.setTimeout(() => { button.textContent = 'Salin'; }, 1800);
});

function formatDate(value) {
  const date = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(date);
}

function emptyState(title, message) {
  return `
    <div class="empty">
      <svg class="empty-paw" viewBox="0 0 48 48" aria-hidden="true" focusable="false">
        <ellipse cx="24" cy="31" rx="11" ry="8" fill="currentColor"/>
        <ellipse cx="11.5" cy="20" rx="4.3" ry="6" transform="rotate(-24 11.5 20)" fill="currentColor"/>
        <ellipse cx="21" cy="13.5" rx="4.1" ry="5.8" transform="rotate(-7 21 13.5)" fill="currentColor"/>
        <ellipse cx="31" cy="14.5" rx="4.1" ry="5.8" transform="rotate(10 31 14.5)" fill="currentColor"/>
        <ellipse cx="38" cy="21" rx="4.2" ry="5.8" transform="rotate(25 38 21)" fill="currentColor"/>
      </svg>
      <h3>${escapeHtml(title)}</h3>
      <p>${escapeHtml(message)}</p>
    </div>
  `;
}

function escapeHtml(value) {
  const div = document.createElement('div');
  div.textContent = value == null ? '' : String(value);
  return div.innerHTML;
}

function escapeAttribute(value) {
  return String(value == null ? '' : value)
    .replaceAll('&', '&amp;')
    .replaceAll('"', '&quot;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;');
}

checkSession();
document.querySelector(`#triageMode${triageModePreference === 'manual' ? 'Manual' : 'Ai'}`).checked = true;
document.querySelector(`[name="chat_mode"][value="${chatMode}"]`).checked = true;
setChatMode(chatMode);
syncTriageMode();
