/* Rythmo — webapp (sans dépendance). */
(function () {
  'use strict';

  const C = window.RYTHMO || {};
  const app = document.getElementById('app');
  const S = {
    me: null,
    patientId: null,
    today: null,
    meds: [],
    history: { days: 14, med: '' },
    deferredInstall: null,
    timer: null,
  };

  /* ---------- Outils ---------- */

  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const timeFmt = new Intl.DateTimeFormat('fr-CH', { hour: '2-digit', minute: '2-digit' });
  const dayFmt = new Intl.DateTimeFormat('fr-CH', { weekday: 'long', day: 'numeric', month: 'long' });
  const hm = (d) => timeFmt.format(d instanceof Date ? d : new Date(d));
  const qtyFmt = (q) => String(Math.round(Number(q) * 100) / 100).replace('.', ',');

  function dur(ms) {
    const min = Math.max(0, Math.ceil(ms / 60000));
    const h = Math.floor(min / 60);
    const m = min % 60;
    if (h && m) return h + ' h ' + m + ' min';
    if (h) return h + ' h';
    return m + ' min';
  }
  function shortDur(ms) {
    const min = Math.max(0, Math.ceil(ms / 60000));
    const h = Math.floor(min / 60);
    const m = min % 60;
    return h ? h + ' h' + (m ? ' ' + String(m).padStart(2, '0') : '') : m + ' min';
  }
  function localInputValue(d) {
    const p = (n) => String(n).padStart(2, '0');
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function sameDay(a, b) {
    return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
  }
  function plural(n, word) {
    if (!word) return '';
    return Number(n) >= 2 && !/[sx]$/.test(word) && !/^(ml|mg)$/i.test(word) ? word + 's' : word;
  }

  class ApiError extends Error {
    constructor(message, status, code, data) { super(message); this.status = status; this.code = code; this.data = data || {}; }
  }

  async function api(path, opts) {
    opts = opts || {};
    let url = C.rest + path;
    if (opts.params) {
      const qs = new URLSearchParams();
      Object.keys(opts.params).forEach((k) => { if (opts.params[k] !== '' && opts.params[k] != null) qs.set(k, opts.params[k]); });
      const s = qs.toString();
      if (s) url += (url.indexOf('?') >= 0 ? '&' : '?') + s;
    }
    const init = { method: opts.method || 'GET', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } };
    if (opts.body !== undefined) {
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(opts.body);
    }
    let res;
    try {
      res = await fetch(url, init);
    } catch (e) {
      throw new ApiError('Pas de connexion. Réessayez quand le réseau revient.', 0, 'offline');
    }
    let json = null;
    try { json = await res.json(); } catch (e) { json = null; }
    if (!res.ok) {
      // Jeton de sécurité expiré (appli restée ouverte longtemps) : on recharge la page pour en obtenir un neuf.
      if (json && json.code === 'rest_cookie_invalid_nonce' && !sessionStorage.getItem('rythmo_reloaded')) {
        sessionStorage.setItem('rythmo_reloaded', '1');
        location.reload();
        return new Promise(() => {});
      }
      const msg = (json && json.message) || 'Une erreur est survenue.';
      throw new ApiError(msg, res.status, json && json.code, json && json.data);
    }
    return json;
  }

  let toastTimer = null;
  function toast(msg) {
    let el = document.querySelector('.toast');
    if (!el) {
      el = document.createElement('div');
      el.className = 'toast';
      el.setAttribute('role', 'status');
      document.body.appendChild(el);
    }
    el.textContent = msg;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.remove(), 4000);
  }

  function sheet(html, onReady) {
    closeSheet();
    const back = document.createElement('div');
    back.className = 'sheet-back';
    back.innerHTML = '<div class="sheet" role="dialog" aria-modal="true">' + html + '</div>';
    back.addEventListener('click', (e) => { if (e.target === back) closeSheet(); });
    document.body.appendChild(back);
    const first = back.querySelector('input, select, textarea, button');
    if (first) first.focus();
    if (onReady) onReady(back.querySelector('.sheet'));
    return back;
  }
  function closeSheet() {
    document.querySelectorAll('.sheet-back').forEach((n) => n.remove());
  }
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeSheet(); });

  const EMERGENCY = '<p class="emergency">En cas de doute ou de prise excessive : Tox Info Suisse <a href="tel:145">145</a> · urgences <a href="tel:144">144</a>.</p>';

  /* ---------- Icônes ---------- */

  const ICON = {
    today: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5" pathLength="100" stroke-dasharray="78 22" transform="rotate(-90 12 12)"/><path d="M12 12V8M12 12l3 2"/></svg>',
    meds: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="8.5" width="18" height="7" rx="3.5" transform="rotate(-40 12 12)"/><path d="M9.5 9 14.5 15"/></svg>',
    history: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M8 6h12M8 12h12M8 18h12"/><circle cx="4" cy="6" r="1" fill="currentColor"/><circle cx="4" cy="12" r="1" fill="currentColor"/><circle cx="4" cy="18" r="1" fill="currentColor"/></svg>',
    carers: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><circle cx="17" cy="9" r="2.5"/><path d="M17 14c2.6 0 4.5 1.8 4.5 4.5"/></svg>',
    settings: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>',
    check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
  };

  function ring(progress, color, label) {
    const p = Math.max(0, Math.min(1, progress));
    return '<div class="ring" aria-hidden="true"><svg viewBox="0 0 64 64"><circle cx="32" cy="32" r="26" fill="none" stroke="#E2E8F0" stroke-width="6"/>' +
      '<circle cx="32" cy="32" r="26" fill="none" stroke="' + color + '" stroke-width="6" stroke-linecap="round" pathLength="100" stroke-dasharray="' + (p * 100).toFixed(1) + ' 100" transform="rotate(-90 32 32)"/></svg>' +
      '<div class="dot">' + label + '</div></div>';
  }

  /* ---------- Cadre ---------- */

  const TABS = [
    ['today', 'Aujourd\'hui'],
    ['meds', 'Médicaments'],
    ['history', 'Historique'],
    ['carers', 'Proches'],
    ['settings', 'Réglages'],
  ];

  function route() {
    const h = (location.hash || '#/today').replace(/^#\//, '');
    const parts = h.split('/');
    return { name: parts[0] || 'today', id: parts[1] || null };
  }
  function go(hash) {
    if (location.hash === hash) render(); else location.hash = hash;
  }

  function isSelf() { return !S.patientId || S.patientId === S.me.id; }
  function patientName() {
    if (isSelf()) return S.me.name;
    const f = (S.me.following || []).find((x) => x.id === S.patientId);
    return f ? f.name : '';
  }

  function frame(active, content) {
    const following = S.me.following || [];
    const who = following.length
      ? '<div class="who"><label for="who" class="visually-hidden">Journée affichée</label><select id="who" data-change="patient">' +
        '<option value="' + S.me.id + '">Moi</option>' +
        following.map((f) => '<option value="' + f.id + '"' + (f.id === S.patientId ? ' selected' : '') + '>' + esc(f.name) + '</option>').join('') +
        '</select></div>'
      : '';
    return '<div class="shell"><header class="top"><img src="' + esc(C.logo) + '" alt="Rythmo" width="131" height="36">' + who + '</header>' +
      '<main id="main" tabindex="-1">' + content + '</main></div>' +
      '<div class="tabs"><nav aria-label="Navigation">' + TABS.map((t) =>
        '<a href="#/' + t[0] + '"' + (t[0] === active ? ' aria-current="page"' : '') + '>' + ICON[t[0]] + '<span>' + t[1] + '</span></a>').join('') +
      '</nav></div>';
  }

  async function render() {
    clearInterval(S.timer);
    closeSheet();
    const r = route();
    try {
      if (r.name === 'meds' && r.id) return await viewMedForm(r.id === 'new' ? null : Number(r.id));
      if (r.name === 'meds') return await viewMeds();
      if (r.name === 'history') return await viewHistory();
      if (r.name === 'carers') return await viewCarers();
      if (r.name === 'settings') return await viewSettings();
      return await viewToday();
    } catch (e) {
      app.innerHTML = frame(r.name, '<div class="alert danger" role="alert"><strong>Chargement impossible</strong>' + esc(e.message) + '</div><p><button class="btn ghost" data-act="reload">Réessayer</button></p>');
    }
  }

  /* ---------- Aujourd'hui ---------- */

  function medState(m, now) {
    const st = m.status;
    const canAt = st.can_take_at ? new Date(st.can_take_at).getTime() : null;
    const last = st.last_dose ? new Date(st.last_dose.taken_at).getTime() : null;
    if (canAt && canAt > now) {
      const total = last ? Math.max(1, canAt - last) : 1;
      const progress = last ? (now - last) / total : 0;
      const isMax = st.wait_reason === 'max_24h';
      return {
        cls: isMax ? 'stop' : 'wait',
        text: (isMax ? 'Dose maximale sur 24 h atteinte · possible à ' : 'Prochaine prise possible à ') + hm(canAt) + ' (dans ' + dur(canAt - now) + ')',
        ring: ring(progress, isMax ? '#B91C1C' : '#E0533D', shortDur(canAt - now)),
      };
    }
    const slots = st.slots || [];
    if (slots.length) {
      const next = slots.find((sl) => sl.state !== 'done');
      const check = '<span style="color:#15803D">' + ICON.check + '</span>';
      if (!next) return { cls: 'ok', text: 'Toutes les prises prévues aujourd\'hui sont notées', ring: ring(1, '#15803D', check) };
      const done = slots.filter((sl) => sl.state === 'done').length / slots.length;
      if (next.state === 'late') return { cls: 'stop', text: 'En retard : prise prévue à ' + next.time, ring: ring(done, '#B91C1C', next.time) };
      if (next.state === 'due') return { cls: 'wait', text: 'C\'est l\'heure : prise de ' + next.time, ring: ring(done, '#E0533D', next.time) };
      return { cls: 'info', text: 'Prochaine prise prévue à ' + next.time, ring: ring(done, '#15803D', next.time) };
    }
    return { cls: 'ok', text: last ? 'Prise possible maintenant' : 'Aucune prise notée', ring: ring(1, '#15803D', '<span style="color:#15803D">' + ICON.check + '</span>') };
  }

  function medCard(m, canRecord, now) {
    const st = m.status;
    const s = medState(m, now);
    const unit = m.unit || 'unité';
    let html = '<article class="card med" aria-labelledby="m' + m.id + '">' + s.ring + '<div>' +
      '<h3 id="m' + m.id + '"><span class="visually-hidden">Médicament : </span>' + esc(m.name) + (m.dosage ? ' <span class="muted" style="font-weight:400">' + esc(m.dosage) + '</span>' : '') + '</h3>';
    const meta = [];
    if (st.last_dose) meta.push('Dernière prise : ' + (sameDay(new Date(st.last_dose.taken_at), new Date()) ? '' : 'hier ') + hm(st.last_dose.taken_at) + ' (' + qtyFmt(st.last_dose.qty) + ' ' + esc(plural(st.last_dose.qty, unit)) + ')');
    if (m.instructions) meta.push(esc(m.instructions));
    if (meta.length) html += '<p class="meta">' + meta.join(' · ') + '</p>';
    html += '<p class="state ' + s.cls + '">' + esc(s.text) + '</p>';
    if (st.max_24h) {
      const pct = Math.min(100, (st.total_24h / st.max_24h) * 100);
      const cls = st.total_24h >= st.max_24h ? 'full' : (st.near_max ? 'near' : '');
      html += '<div class="bar ' + cls + '" role="img" aria-label="' + qtyFmt(st.total_24h) + ' sur ' + qtyFmt(st.max_24h) + ' en 24 heures"><span style="width:' + pct.toFixed(0) + '%"></span></div>' +
        '<p class="meta">' + qtyFmt(st.total_24h) + ' / ' + qtyFmt(st.max_24h) + ' ' + esc(plural(st.max_24h, unit)) + ' sur 24 h</p>';
    }
    if (st.slots && st.slots.length) {
      const label = { done: 'pris', late: 'en retard', due: 'maintenant', upcoming: 'à venir' };
      html += '<div class="slots">' + st.slots.map((sl) => '<span class="chip ' + sl.state + '">' + (sl.state === 'done' ? ICON.check : '') + esc(sl.time) + ' · ' + label[sl.state] + '</span>').join('') + '</div>';
    }
    html += '</div>';
    if (canRecord) {
      html += '<div class="actions"><button class="btn grow" data-act="take" data-id="' + m.id + '">Pris</button>' +
        '<button class="btn ghost" data-act="take-more" data-id="' + m.id + '" aria-label="Noter une prise avec une autre quantité ou une autre heure pour ' + esc(m.name) + '">Autre…</button></div>';
    }
    return html + '</article>';
  }

  async function loadToday() {
    S.today = await api('today', { params: { patient: isSelf() ? '' : S.patientId } });
    return S.today;
  }

  function todayHtml() {
    const t = S.today;
    const now = Date.now();
    const self = t.patient.self;
    let body = '<h1>' + (self ? 'Aujourd\'hui' : 'Journée de ' + esc(t.patient.name)) + '</h1><p class="sub">' + esc(dayFmt.format(new Date())) + '</p>';
    if (!t.meds.length) {
      body += '<div class="card empty">' + '<img src="' + esc(C.logo) + '" alt="" width="160" height="44">' +
        (self ? '<p>Ajoutez votre premier médicament pour commencer.</p><a class="btn" href="#/meds/new">Ajouter un médicament</a>' : '<p>Aucun médicament pour le moment.</p>') + '</div>';
    } else {
      body += '<div class="stack">' + t.meds.map((m) => medCard(m, t.patient.can_record, now)).join('') + '</div>';
    }
    if (self && S.me.push_count === 0 && 'Notification' in window) {
      body += '<div class="alert info" style="margin-top:16px"><strong>Rappels désactivés sur cet appareil</strong>Activez-les dans <a href="#/settings">Réglages</a> pour être prévenu à l\'heure.</div>';
    }
    return body + EMERGENCY;
  }

  async function viewToday() {
    await loadToday();
    app.innerHTML = frame('today', todayHtml());
    S.timer = setInterval(() => {
      if (route().name !== 'today' || document.querySelector('.sheet-back')) return;
      const main = document.getElementById('main');
      if (main) main.innerHTML = todayHtml();
    }, 30000);
  }

  async function refreshToday() {
    if (route().name !== 'today') return;
    await loadToday();
    const main = document.getElementById('main');
    if (main) main.innerHTML = todayHtml();
  }

  async function postDose(body, retry) {
    try {
      const res = await api('doses', { method: 'POST', body: body });
      const info = (res.warnings || []).find((w) => w.level === 'info');
      toast(info ? 'Prise notée. ' + info.message : 'Prise notée.');
      closeSheet();
      await refreshToday();
      return true;
    } catch (e) {
      if (e.status === 409 && e.data && e.data.warnings && !retry) {
        confirmWarnings(e.data.warnings, () => postDose(Object.assign({}, body, { confirm: true }), true));
        return false;
      }
      toast(e.message);
      return false;
    }
  }

  function confirmWarnings(warnings, onConfirm) {
    const items = warnings.map((w) => '<div class="alert ' + (w.level === 'info' ? 'info' : w.level) + '">' + esc(w.message) + '</div>').join('');
    sheet('<h2>Vérifiez avant d\'enregistrer</h2><div class="stack">' + items + '</div>' +
      '<p class="small muted">Si votre médecin vous a donné une autre consigne, vous pouvez enregistrer quand même : la prise sera signalée dans l\'historique.</p>' +
      '<div class="row" style="margin-top:12px"><button class="btn ghost grow" data-act="close">Annuler</button><button class="btn danger grow" data-act="confirm-go">Enregistrer quand même</button></div>' + EMERGENCY,
    (el) => {
      el.querySelector('[data-act="confirm-go"]').addEventListener('click', (ev) => { ev.stopPropagation(); onConfirm(); });
    });
  }

  function findMed(id) {
    return (S.today && S.today.meds.find((m) => m.id === id)) || S.meds.find((m) => m.id === id);
  }

  function takeMoreSheet(id) {
    const m = findMed(id);
    if (!m) return;
    const unit = m.unit || 'unité';
    sheet('<h2>' + esc(m.name) + '</h2><form class="stack" data-form="take-more">' +
      '<div class="grid2"><div class="field"><label for="tq">Quantité <span class="hint">(' + esc(unit) + ')</span></label><input id="tq" name="qty" type="number" inputmode="decimal" min="0.25" step="0.25" value="' + esc(m.default_qty) + '" required></div>' +
      '<div class="field"><label for="tt">Heure de la prise</label><input id="tt" name="taken_at" type="datetime-local" value="' + localInputValue(new Date()) + '" max="' + localInputValue(new Date(Date.now() + 5 * 60000)) + '" required></div></div>' +
      '<div class="field"><label for="tn">Remarque <span class="hint">(facultatif)</span></label><input id="tn" name="note" type="text" maxlength="255"></div>' +
      '<input type="hidden" name="med_id" value="' + m.id + '">' +
      '<div class="row"><button type="button" class="btn ghost grow" data-act="close">Annuler</button><button class="btn grow" type="submit">Enregistrer</button></div></form>');
  }

  /* ---------- Médicaments ---------- */

  function rulesSummary(m) {
    const unit = m.unit || 'unité';
    const r = [];
    if (m.interval_min) r.push('au moins ' + dur(m.interval_min * 60000) + ' entre deux prises');
    if (m.max_per_dose) r.push('max ' + qtyFmt(m.max_per_dose) + ' ' + plural(m.max_per_dose, unit) + ' par prise');
    if (m.max_24h) r.push('max ' + qtyFmt(m.max_24h) + ' ' + plural(m.max_24h, unit) + ' sur 24 h');
    if (m.schedule && m.schedule.length) r.push('prévu à ' + m.schedule.join(', '));
    return r.length ? r.join(' · ') : 'Aucune règle saisie';
  }

  async function viewMeds() {
    const all = !!S.showArchived;
    S.meds = await api('meds', { params: { patient: isSelf() ? '' : S.patientId, all: all ? 1 : '' } });
    const self = isSelf();
    let body = '<div class="spread"><h1>Médicaments</h1>' + (self ? '<a class="btn small" href="#/meds/new">Ajouter</a>' : '') + '</div>';
    body += '<p class="sub">' + (self ? 'Les règles viennent de votre ordonnance : vérifiez-les avec votre médecin ou votre pharmacien.' : 'Médicaments de ' + esc(patientName()) + ' (lecture seule).') + '</p>';
    if (!S.meds.length) {
      body += '<div class="card empty"><p>Aucun médicament.</p>' + (self ? '<a class="btn" href="#/meds/new">Ajouter un médicament</a>' : '') + '</div>';
    } else {
      body += '<div class="stack">' + S.meds.map((m) =>
        '<article class="card"><div class="spread"><div class="row" style="flex-wrap:nowrap"><span class="sw" style="width:14px;height:14px;border-radius:50%;background:' + esc(m.color) + ';flex:none" aria-hidden="true"></span>' +
        '<h3 style="margin:0;font-size:17px">' + esc(m.name) + ' <span class="muted" style="font-weight:400">' + esc(m.dosage) + '</span>' + (m.active ? '' : ' <span class="chip">arrêté</span>') + '</h3></div>' +
        (self ? '<a class="btn ghost small" href="#/meds/' + m.id + '" aria-label="Modifier ' + esc(m.name) + '">Modifier</a>' : '') + '</div>' +
        '<p class="meta small muted" style="margin:8px 0 0">' + esc(rulesSummary(m)) + '</p></article>').join('') + '</div>';
    }
    if (self) {
      body += '<p><label class="check"><input type="checkbox" data-change="archived"' + (all ? ' checked' : '') + '> Afficher aussi les médicaments arrêtés</label></p>';
    }
    app.innerHTML = frame('meds', body);
  }

  const FORMS = ['comprimé', 'gélule', 'sirop', 'gouttes', 'sachet', 'injection', 'inhalateur', 'pommade', 'patch', 'autre'];
  const UNITS = ['comprimé', 'gélule', 'ml', 'goutte', 'sachet', 'bouffée', 'dose', 'application', 'patch', 'unité'];
  const COLORS = ['#E0533D', '#2563EB', '#15803D', '#7C3AED', '#DB2777', '#B45309', '#0F766E', '#475569'];

  async function viewMedForm(id) {
    if (!isSelf()) { go('#/meds'); return; }
    let m = {
      name: '', dosage: '', form: 'comprimé', unit: 'comprimé', color: COLORS[0], instructions: '',
      interval_min: 0, max_per_dose: null, max_24h: null, default_qty: 1, schedule: [],
      remind_interval: true, remind_schedule: true, catalog_id: null, active: true,
    };
    if (id) {
      const list = await api('meds', { params: { all: 1 } });
      const found = list.find((x) => x.id === id);
      if (!found) { go('#/meds'); return; }
      m = found;
    }
    S.form = { schedule: (m.schedule || []).slice(), catalog_id: m.catalog_id };
    const sel = (opts, v) => opts.map((o) => '<option' + (o === v ? ' selected' : '') + '>' + esc(o) + '</option>').join('') + (v && opts.indexOf(v) < 0 ? '<option selected>' + esc(v) + '</option>' : '');
    const ih = Math.floor((m.interval_min || 0) / 60);
    const im = (m.interval_min || 0) % 60;

    const body = '<h1>' + (id ? 'Modifier' : 'Nouveau médicament') + '</h1>' +
      '<form class="stack" data-form="med" autocomplete="off" novalidate>' +
      '<div class="field"><label for="f-name">Nom du médicament</label><input id="f-name" name="name" type="text" value="' + esc(m.name) + '" required maxlength="191" aria-describedby="f-name-h">' +
      '<span class="hint" id="f-name-h">Tapez au moins 2 lettres pour chercher dans la liste des médicaments autorisés en Suisse.</span><div id="suggest" class="suggest" hidden></div></div>' +
      '<div class="grid2"><div class="field"><label for="f-dosage">Dosage</label><input id="f-dosage" name="dosage" type="text" value="' + esc(m.dosage) + '" placeholder="ex. 500 mg"></div>' +
      '<div class="field"><label for="f-form">Forme</label><select id="f-form" name="form">' + sel(FORMS, m.form) + '</select></div></div>' +
      '<div class="grid2"><div class="field"><label for="f-unit">Unité de prise</label><select id="f-unit" name="unit">' + sel(UNITS, m.unit) + '</select></div>' +
      '<div class="field"><label for="f-qty">Quantité habituelle</label><input id="f-qty" name="default_qty" type="number" inputmode="decimal" min="0.25" step="0.25" value="' + esc(m.default_qty) + '"></div></div>' +
      '<div class="field"><label for="f-ins">Consigne <span class="hint">(facultatif, ex. « pendant le repas »)</span></label><input id="f-ins" name="instructions" type="text" maxlength="255" value="' + esc(m.instructions) + '"></div>' +
      '<fieldset class="field" style="border:0;padding:0;margin:0"><legend style="font-weight:600;font-size:15px;margin-bottom:6px">Couleur</legend><div class="colors">' +
      COLORS.map((c, i) => '<label style="background:' + c + '"><input type="radio" name="color" value="' + c + '"' + (c.toLowerCase() === String(m.color).toLowerCase() || (!m.color && !i) ? ' checked' : '') + '><span class="visually-hidden">Couleur ' + (i + 1) + '</span></label>').join('') + '</div></fieldset>' +

      '<h2>Règles de prise</h2><div class="alert info">Recopiez les valeurs de votre ordonnance (ou de la notice si votre médecin n\'a rien précisé). Laissez vide s\'il n\'y a pas de limite. Rythmo ne propose aucune dose.</div>' +
      '<fieldset class="field" style="border:0;padding:0;margin:0"><legend style="font-weight:600;font-size:15px;margin-bottom:6px">Intervalle minimum entre deux prises</legend><div class="grid2">' +
      '<div class="field"><label for="f-ih" class="hint">Heures</label><input id="f-ih" name="ih" type="number" inputmode="numeric" min="0" max="168" value="' + (ih || '') + '"></div>' +
      '<div class="field"><label for="f-im" class="hint">Minutes</label><input id="f-im" name="im" type="number" inputmode="numeric" min="0" max="59" step="5" value="' + (im || '') + '"></div></div></fieldset>' +
      '<div class="grid2"><div class="field"><label for="f-mpd">Maximum par prise</label><input id="f-mpd" name="max_per_dose" type="number" inputmode="decimal" min="0" step="0.25" value="' + (m.max_per_dose == null ? '' : esc(m.max_per_dose)) + '"></div>' +
      '<div class="field"><label for="f-m24">Maximum sur 24 h</label><input id="f-m24" name="max_24h" type="number" inputmode="decimal" min="0" step="0.25" value="' + (m.max_24h == null ? '' : esc(m.max_24h)) + '"></div></div>' +

      '<h2>Heures prévues</h2><p class="small muted" style="margin:0">Pour un médicament à heure fixe. Laissez vide pour un médicament « si besoin ».</p>' +
      '<div class="row"><label for="f-time" class="visually-hidden">Nouvelle heure</label><input id="f-time" type="time" style="max-width:160px"><button type="button" class="btn ghost small" data-act="add-time">Ajouter l\'heure</button></div>' +
      '<div class="times" id="times"></div>' +

      '<h2>Rappels</h2>' +
      '<label class="check"><input type="checkbox" name="remind_interval"' + (m.remind_interval ? ' checked' : '') + '> Me prévenir quand l\'intervalle minimum est écoulé</label>' +
      '<label class="check"><input type="checkbox" name="remind_schedule"' + (m.remind_schedule ? ' checked' : '') + '> Me rappeler aux heures prévues, me relancer après 30 min et prévenir mes proches aidants après 1 h si je n\'ai rien noté</label>' +
      '<p class="small"><a href="https://www.swissmedicinfo.ch/" target="_blank" rel="noopener">Consulter la notice officielle sur swissmedicinfo.ch</a></p>' +
      '<div class="row" style="margin-top:8px"><a class="btn ghost grow" href="#/meds">Annuler</a><button class="btn grow" type="submit">Enregistrer</button></div>' +
      (id ? '<div class="row" style="margin-top:24px">' +
        (m.active ? '<button type="button" class="btn ghost grow" data-act="archive-med" data-id="' + id + '">Arrêter ce médicament</button>'
          : '<button type="button" class="btn ghost grow" data-act="restore-med" data-id="' + id + '">Reprendre ce médicament</button>') +
        '<button type="button" class="btn danger grow" data-act="delete-med" data-id="' + id + '">Supprimer avec l\'historique</button></div>' : '') +
      '</form>';
    app.innerHTML = frame('meds', body);
    renderTimes();
    bindCatalog();
  }

  function renderTimes() {
    const box = document.getElementById('times');
    if (!box) return;
    box.innerHTML = S.form.schedule.length
      ? S.form.schedule.map((t) => '<span class="chip">' + esc(t) + ' <button type="button" data-act="rm-time" data-t="' + esc(t) + '" aria-label="Retirer ' + esc(t) + '">×</button></span>').join('')
      : '<span class="small muted">Aucune heure fixe.</span>';
  }

  function bindCatalog() {
    const input = document.getElementById('f-name');
    const box = document.getElementById('suggest');
    if (!input || !box) return;
    let t = null;
    input.addEventListener('input', () => {
      clearTimeout(t);
      S.form.catalog_id = null;
      const q = input.value.trim();
      if (q.length < 2) { box.hidden = true; return; }
      t = setTimeout(async () => {
        try {
          const list = await api('catalog', { params: { q: q } });
          if (!list.length) { box.hidden = true; return; }
          box.innerHTML = list.map((c) => '<button type="button" data-act="pick-cat" data-c="' + esc(JSON.stringify(c)) + '">' + esc(c.name) +
            '<small>' + esc([c.substance, c.form, c.dosage].filter(Boolean).join(' · ')) + '</small></button>').join('');
          box.hidden = false;
        } catch (e) { box.hidden = true; }
      }, 250);
    });
  }

  function medPayload(form) {
    const fd = new FormData(form);
    const num = (v) => (v === '' || v == null ? null : Number(String(v).replace(',', '.')));
    const ih = Number(fd.get('ih') || 0);
    const im = Number(fd.get('im') || 0);
    return {
      name: String(fd.get('name') || '').trim(),
      dosage: fd.get('dosage') || '',
      form: fd.get('form') || '',
      unit: fd.get('unit') || '',
      default_qty: num(fd.get('default_qty')) || 1,
      instructions: fd.get('instructions') || '',
      color: fd.get('color') || COLORS[0],
      interval_min: Math.max(0, ih * 60 + im),
      max_per_dose: num(fd.get('max_per_dose')),
      max_24h: num(fd.get('max_24h')),
      schedule: S.form.schedule,
      remind_interval: !!fd.get('remind_interval'),
      remind_schedule: !!fd.get('remind_schedule'),
      catalog_id: S.form.catalog_id || null,
    };
  }

  /* ---------- Historique ---------- */

  async function viewHistory() {
    const to = new Date();
    const from = new Date(to.getTime() - S.history.days * 86400000);
    const params = { patient: isSelf() ? '' : S.patientId, from: from.toISOString(), to: to.toISOString(), med: S.history.med };
    const [doses, meds] = await Promise.all([api('doses', { params: params }), api('meds', { params: { patient: params.patient, all: 1 } })]);
    S.doses = doses;
    S.meds = meds;
    const canRecord = isSelf() || ((S.me.following || []).find((f) => f.id === S.patientId) || {}).can_record;
    let body = '<h1>Historique</h1><p class="sub">' + (isSelf() ? '' : esc(patientName()) + ' · ') + S.history.days + ' derniers jours</p>' +
      '<div class="row no-print"><label for="h-med" class="visually-hidden">Filtrer par médicament</label><select id="h-med" data-change="hmed" style="flex:1;min-width:180px"><option value="">Tous les médicaments</option>' +
      meds.map((m) => '<option value="' + m.id + '"' + (String(m.id) === String(S.history.med) ? ' selected' : '') + '>' + esc(m.name) + '</option>').join('') + '</select>' +
      '<button class="btn ghost small" data-act="csv">Exporter (CSV)</button><button class="btn ghost small" data-act="print">Imprimer / PDF</button></div>';
    if (!doses.length) {
      body += '<div class="card empty"><p>Aucune prise sur cette période.</p></div>';
    } else {
      const groups = [];
      doses.forEach((d) => {
        const dt = new Date(d.taken_at);
        const key = dt.toDateString();
        let g = groups.find((x) => x.key === key);
        if (!g) { g = { key: key, date: dt, items: [] }; groups.push(g); }
        g.items.push(d);
      });
      body += groups.map((g) => '<section class="day"><h3>' + esc(dayFmt.format(g.date)) + '</h3><div class="card">' + g.items.map((d) => {
        const flags = [];
        if (d.forced) flags.push('<span class="f">malgré une alerte</span>');
        if (d.late_entry) flags.push('noté après coup');
        if (d.by_name) flags.push('noté par ' + esc(d.by_name));
        if (d.note) flags.push('« ' + esc(d.note) + ' »');
        const inner = '<span class="sw" style="background:' + esc(d.med_color) + '" aria-hidden="true"></span><span class="t">' + hm(d.taken_at) + '</span>' +
          '<span>' + esc(d.med_name) + ' · ' + qtyFmt(d.qty) + ' ' + esc(plural(d.qty, d.med_unit)) + (flags.length ? '<br><span class="flags">' + flags.join(' · ') + '</span>' : '') + '</span>';
        return canRecord
          ? '<div class="dose">' + inner + '<button class="btn ghost small" data-act="edit-dose" data-id="' + d.id + '" aria-label="Modifier la prise de ' + hm(d.taken_at) + '">Modifier</button></div>'
          : '<div class="dose">' + inner + '<span></span></div>';
      }).join('') + '</div></section>').join('');
    }
    body += '<p class="no-print"><button class="btn ghost block" data-act="more-history">Afficher 14 jours de plus</button></p>';
    app.innerHTML = frame('history', body);
  }

  function editDoseSheet(id) {
    const d = (S.doses || []).find((x) => x.id === id);
    if (!d) return;
    sheet('<h2>' + esc(d.med_name) + '</h2><form class="stack" data-form="edit-dose" data-id="' + d.id + '">' +
      '<div class="grid2"><div class="field"><label for="eq">Quantité</label><input id="eq" name="qty" type="number" inputmode="decimal" min="0.25" step="0.25" value="' + esc(d.qty) + '" required></div>' +
      '<div class="field"><label for="et">Heure</label><input id="et" name="taken_at" type="datetime-local" value="' + localInputValue(new Date(d.taken_at)) + '" required></div></div>' +
      '<div class="field"><label for="en">Remarque</label><input id="en" name="note" type="text" maxlength="255" value="' + esc(d.note) + '"></div>' +
      '<div class="row"><button type="button" class="btn ghost grow" data-act="close">Annuler</button><button class="btn grow" type="submit">Enregistrer</button></div>' +
      '<button type="button" class="link" data-act="delete-dose" data-id="' + d.id + '">Supprimer cette prise</button></form>');
  }

  function exportCsv() {
    const rows = [['Date', 'Heure', 'Médicament', 'Dosage', 'Quantité', 'Unité', 'Noté après coup', 'Malgré une alerte', 'Noté par', 'Remarque']];
    (S.doses || []).slice().reverse().forEach((d) => {
      const dt = new Date(d.taken_at);
      rows.push([dt.toLocaleDateString('fr-CH'), hm(dt), d.med_name, d.med_dosage, qtyFmt(d.qty), d.med_unit, d.late_entry ? 'oui' : '', d.forced ? 'oui' : '', d.by_name, d.note]);
    });
    const csv = '﻿' + rows.map((r) => r.map((v) => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"').join(';')).join('\r\n');
    download(csv, 'rythmo-historique.csv', 'text/csv;charset=utf-8');
  }

  function download(content, name, type) {
    const url = URL.createObjectURL(new Blob([content], { type: type }));
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(url); a.remove(); }, 1000);
  }

  /* ---------- Proches ---------- */

  async function viewCarers() {
    const data = await api('carers');
    let body = '<h1>Proches aidants</h1><p class="sub">Un proche aidant voit votre journée et reçoit une alerte si une prise prévue n\'est pas notée 1 h après l\'heure.</p>';
    body += '<h2>Mes aidants</h2>';
    if (!data.carers.length) {
      body += '<p class="muted">Aucun aidant pour le moment.</p>';
    } else {
      body += '<div class="stack">' + data.carers.map((c) => '<div class="card"><div class="spread"><div><strong>' + esc(c.name || c.email) + '</strong><br><span class="small muted">' +
        (c.status === 'pending' ? 'Invitation envoyée à ' + esc(c.email) : esc(c.email)) + '</span></div>' +
        '<button class="btn ghost small" data-act="revoke-carer" data-id="' + c.id + '">Retirer</button></div>' +
        '<label class="check" style="margin-top:10px"><input type="checkbox" data-change="carer-record" data-id="' + c.id + '"' + (c.can_record ? ' checked' : '') + '> Peut aussi noter une prise à ma place</label></div>').join('') + '</div>';
    }
    body += '<form class="card stack" data-form="invite" style="margin-top:16px"><div class="field"><label for="ce">Inviter un proche</label><input id="ce" name="email" type="email" autocomplete="email" placeholder="adresse e-mail" required></div>' +
      '<label class="check"><input type="checkbox" name="can_record"> Peut aussi noter une prise à ma place</label><button class="btn" type="submit">Envoyer l\'invitation</button></form>';
    body += '<h2>Personnes que j\'accompagne</h2>';
    if (!data.following.length) {
      body += '<p class="muted">Quand quelqu\'un vous invite, ouvrez le lien reçu par e-mail : sa journée apparaîtra ici.</p>';
    } else {
      body += '<div class="stack">' + data.following.map((f) => '<div class="card spread"><div><strong>' + esc(f.name) + '</strong><br><span class="small muted">' +
        (f.can_record ? 'Consulter et noter' : 'Consulter') + '</span></div><div class="row"><button class="btn small" data-act="view-patient" data-id="' + f.patient_id + '">Voir sa journée</button>' +
        '<button class="btn ghost small" data-act="leave-carer" data-id="' + f.id + '">Ne plus suivre</button></div></div>').join('') + '</div>';
    }
    app.innerHTML = frame('carers', body);
  }

  /* ---------- Réglages ---------- */

  function isIos() { return /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); }
  function isStandalone() { return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; }
  function pushSupported() { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; }

  async function currentSub() {
    if (!pushSupported()) return null;
    const reg = await navigator.serviceWorker.getRegistration(C.scope);
    return reg ? reg.pushManager.getSubscription() : null;
  }

  async function viewSettings() {
    S.me = await api('me');
    const sub = await currentSub().catch(() => null);
    let notif;
    if (!pushSupported()) {
      notif = isIos() && !isStandalone()
        ? '<div class="alert warning"><strong>Ajoutez d\'abord Rythmo à l\'écran d\'accueil</strong>Sur iPhone, les rappels ne marchent que depuis l\'appli installée : touchez le bouton Partager de Safari, puis « Sur l\'écran d\'accueil ». Ouvrez ensuite Rythmo depuis son icône et revenez ici.</div>'
        : '<div class="alert warning">Ce navigateur ne permet pas les rappels. Essayez Chrome, Edge, Firefox ou Safari récent.</div>';
    } else if (Notification.permission === 'denied') {
      notif = '<div class="alert warning">Les notifications sont bloquées pour ce site. Autorisez-les dans les réglages du navigateur ou du téléphone, puis revenez ici.</div>';
    } else if (sub) {
      notif = '<div class="alert ok">Rappels activés sur cet appareil.</div><div class="row"><button class="btn ghost small" data-act="push-test">Envoyer un test</button><button class="btn ghost small" data-act="push-off">Désactiver ici</button></div>';
    } else {
      notif = '<p class="small muted" style="margin:0">Autorisez les notifications pour recevoir les rappels, même quand l\'appli est fermée.</p><button class="btn" data-act="push-on">Activer les rappels</button>';
    }
    const install = isStandalone() ? '<p class="small muted">Rythmo est installé sur cet appareil.</p>'
      : (S.deferredInstall ? '<button class="btn ghost" data-act="install">Installer Rythmo sur cet appareil</button>'
        : '<p class="small muted">' + (isIos() ? 'Sur iPhone : bouton Partager de Safari, puis « Sur l\'écran d\'accueil ».' : 'Dans le menu du navigateur, choisissez « Installer l\'application » ou « Ajouter à l\'écran d\'accueil ».') + '</p>');

    const body = '<h1>Réglages</h1>' +
      '<h2>Rappels</h2><div class="card stack">' + notif + '</div>' +
      '<form class="card stack" data-form="quiet" style="margin-top:12px"><strong>Heures de silence</strong><p class="small muted" style="margin:0">Aucun rappel pendant ces heures. Les alertes envoyées à vos aidants restent actives.</p>' +
      '<div class="grid2"><div class="field"><label for="qf">De</label><input id="qf" name="quiet_from" type="time" value="' + esc(S.me.quiet_from) + '"></div>' +
      '<div class="field"><label for="qt">À</label><input id="qt" name="quiet_to" type="time" value="' + esc(S.me.quiet_to) + '"></div></div>' +
      '<button class="btn ghost" type="submit">Enregistrer</button></form>' +
      '<h2>Installer l\'appli</h2><div class="card">' + install + '</div>' +
      '<h2>Mon profil</h2><form class="card stack" data-form="profile"><div class="field"><label for="pn">Prénom</label><input id="pn" name="name" type="text" value="' + esc(S.me.name) + '" required></div>' +
      '<p class="small muted" style="margin:0">E-mail : ' + esc(S.me.email) + ' · Fuseau horaire : ' + esc(S.me.tz) + '</p><button class="btn ghost" type="submit">Enregistrer</button></form>' +
      '<h2>Mes données</h2><div class="card stack"><p class="small muted" style="margin:0">Vos médicaments et vos prises sont des données de santé. Vous pouvez les télécharger ou tout supprimer à tout moment.</p>' +
      '<button class="btn ghost" data-act="export">Télécharger mes données</button><button class="btn danger" data-act="delete-account">Supprimer mon compte et mes données</button>' +
      (C.privacyUrl ? '<a href="' + esc(C.privacyUrl) + '" target="_blank" rel="noopener">Politique de confidentialité</a>' : '') + '</div>' +
      '<p style="margin-top:24px"><button class="btn ghost block" data-act="logout">Se déconnecter</button></p>' +
      '<p class="small muted">Rythmo ' + esc(C.version) + ' aide à suivre un traitement. Il ne remplace pas l\'avis d\'un médecin ou d\'un pharmacien.</p>' + EMERGENCY;
    app.innerHTML = frame('settings', body);
  }

  function b64ToBytes(b64) {
    const pad = '='.repeat((4 - (b64.length % 4)) % 4);
    const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    const out = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }

  async function registerSw() {
    if (!('serviceWorker' in navigator)) return null;
    try {
      return await navigator.serviceWorker.register(C.swUrl, { scope: C.scope });
    } catch (e) {
      return null;
    }
  }

  async function pushOn() {
    const reg = (await navigator.serviceWorker.getRegistration(C.scope)) || (await registerSw());
    if (!reg) throw new Error('Le service de notifications n\'a pas pu démarrer.');
    const perm = await Notification.requestPermission();
    if (perm !== 'granted') throw new Error('Notifications refusées.');
    await navigator.serviceWorker.ready;
    let sub = await reg.pushManager.getSubscription();
    if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(C.vapid) });
    await api('push/subscribe', { method: 'POST', body: sub.toJSON() });
  }

  /* Garde l'abonnement à jour côté serveur (il peut changer). */
  async function syncPush() {
    try {
      if (!pushSupported() || Notification.permission !== 'granted') return;
      const sub = await currentSub();
      if (sub) await api('push/subscribe', { method: 'POST', body: sub.toJSON() });
    } catch (e) { /* sans gravité */ }
  }

  /* ---------- Actions ---------- */

  const actions = {
    reload: () => location.reload(),
    close: () => closeSheet(),
    take: (el) => {
      const m = findMed(Number(el.dataset.id));
      if (!m) return;
      el.disabled = true;
      postDose({ med_id: m.id, qty: m.default_qty }).finally(() => { el.disabled = false; });
    },
    'take-more': (el) => takeMoreSheet(Number(el.dataset.id)),
    'add-time': () => {
      const inp = document.getElementById('f-time');
      const v = inp && inp.value;
      if (!v) { toast('Choisissez une heure.'); return; }
      if (S.form.schedule.indexOf(v) < 0) S.form.schedule.push(v);
      S.form.schedule.sort();
      inp.value = '';
      renderTimes();
    },
    'rm-time': (el) => { S.form.schedule = S.form.schedule.filter((t) => t !== el.dataset.t); renderTimes(); },
    'pick-cat': (el) => {
      const c = JSON.parse(el.dataset.c);
      const set = (id, v) => { const n = document.getElementById(id); if (n && v) n.value = v; };
      set('f-name', c.name);
      set('f-dosage', c.dosage);
      S.form.catalog_id = Number(c.id);
      document.getElementById('suggest').hidden = true;
      document.getElementById('f-dosage').focus();
    },
    'archive-med': async (el) => {
      await api('meds/' + el.dataset.id, { method: 'DELETE', params: { mode: 'archive' } });
      toast('Médicament arrêté. Son historique est conservé.');
      go('#/meds');
    },
    'restore-med': async (el) => {
      await api('meds/' + el.dataset.id, { method: 'PUT', body: { active: true } });
      toast('Médicament repris.');
      go('#/meds');
    },
    'delete-med': async (el) => {
      if (!window.confirm('Supprimer ce médicament et toutes ses prises ? Cette action est définitive.')) return;
      await api('meds/' + el.dataset.id, { method: 'DELETE', params: { mode: 'delete' } });
      toast('Médicament supprimé.');
      go('#/meds');
    },
    'edit-dose': (el) => editDoseSheet(Number(el.dataset.id)),
    'delete-dose': async (el) => {
      if (!window.confirm('Supprimer cette prise ?')) return;
      await api('doses/' + el.dataset.id, { method: 'DELETE' });
      closeSheet();
      toast('Prise supprimée.');
      render();
    },
    'more-history': () => { S.history.days += 14; render(); },
    csv: () => exportCsv(),
    print: () => window.print(),
    'revoke-carer': async (el) => {
      if (!window.confirm('Retirer cet aidant ? Il ne verra plus votre journée.')) return;
      await api('carers/' + el.dataset.id, { method: 'DELETE' });
      render();
    },
    'leave-carer': async (el) => {
      if (!window.confirm('Ne plus suivre cette personne ?')) return;
      await api('carers/' + el.dataset.id, { method: 'DELETE' });
      S.me = await api('me');
      if (!isSelf() && !(S.me.following || []).some((f) => f.id === S.patientId)) S.patientId = S.me.id;
      render();
    },
    'view-patient': (el) => { S.patientId = Number(el.dataset.id); go('#/today'); },
    'push-on': async (el) => {
      el.disabled = true;
      try { await pushOn(); toast('Rappels activés.'); } catch (e) { toast(e.message); }
      render();
    },
    'push-off': async () => {
      const sub = await currentSub();
      if (sub) {
        await api('push/unsubscribe', { method: 'POST', body: { endpoint: sub.endpoint } }).catch(() => null);
        await sub.unsubscribe();
      }
      toast('Rappels désactivés sur cet appareil.');
      render();
    },
    'push-test': async () => {
      const r = await api('push/test', { method: 'POST' });
      toast(r.sent ? 'Notification envoyée.' : 'Aucun appareil n\'a reçu le test. Réactivez les rappels.');
    },
    install: async () => {
      if (!S.deferredInstall) return;
      S.deferredInstall.prompt();
      await S.deferredInstall.userChoice.catch(() => null);
      S.deferredInstall = null;
      render();
    },
    export: async () => {
      const data = await api('account/export');
      download(JSON.stringify(data, null, 2), 'rythmo-mes-donnees.json', 'application/json');
    },
    'delete-account': () => {
      sheet('<h2>Supprimer mon compte</h2><form class="stack" data-form="delete-account"><div class="alert danger">Vos médicaments, vos prises, vos aidants et votre compte seront effacés définitivement.</div>' +
        '<div class="field"><label for="dc">Tapez SUPPRIMER pour confirmer</label><input id="dc" name="confirm" type="text" autocomplete="off" autocapitalize="characters" required></div>' +
        '<div class="row"><button type="button" class="btn ghost grow" data-act="close">Annuler</button><button class="btn danger grow" type="submit">Supprimer</button></div></form>');
    },
    logout: async () => {
      await api('auth/logout', { method: 'POST' }).catch(() => null);
      location.href = C.appUrl;
    },
  };

  const forms = {
    'take-more': async (f) => {
      const fd = new FormData(f);
      await postDose({ med_id: Number(fd.get('med_id')), qty: fd.get('qty'), taken_at: new Date(fd.get('taken_at')).toISOString(), note: fd.get('note') });
    },
    med: async (f) => {
      const id = route().id;
      const body = medPayload(f);
      if (!body.name) { toast('Le nom du médicament est obligatoire.'); f.querySelector('#f-name').focus(); return; }
      if (body.max_per_dose && body.max_24h && body.max_per_dose > body.max_24h) { toast('Le maximum par prise dépasse le maximum sur 24 h.'); return; }
      if (id && id !== 'new') await api('meds/' + id, { method: 'PUT', body: body });
      else await api('meds', { method: 'POST', body: body });
      toast('Médicament enregistré.');
      go('#/today');
    },
    'edit-dose': async (f) => {
      const fd = new FormData(f);
      const body = { qty: fd.get('qty'), taken_at: new Date(fd.get('taken_at')).toISOString(), note: fd.get('note') };
      const send = async (confirm) => {
        try {
          await api('doses/' + f.dataset.id, { method: 'PUT', body: Object.assign({}, body, confirm ? { confirm: true } : {}) });
          closeSheet();
          toast('Prise modifiée.');
          render();
        } catch (e) {
          if (e.status === 409 && !confirm) confirmWarnings(e.data.warnings || [], () => send(true));
          else toast(e.message);
        }
      };
      await send(false);
    },
    invite: async (f) => {
      const fd = new FormData(f);
      await api('carers', { method: 'POST', body: { email: fd.get('email'), can_record: !!fd.get('can_record') } });
      toast('Invitation envoyée.');
      render();
    },
    quiet: async (f) => {
      const fd = new FormData(f);
      S.me = await api('me', { method: 'POST', body: { quiet_from: fd.get('quiet_from') || '', quiet_to: fd.get('quiet_to') || '' } });
      toast('Heures de silence enregistrées.');
    },
    profile: async (f) => {
      const fd = new FormData(f);
      S.me = await api('me', { method: 'POST', body: { name: fd.get('name') } });
      toast('Profil enregistré.');
    },
    'delete-account': async (f) => {
      const fd = new FormData(f);
      await api('account/delete', { method: 'POST', body: { confirm: String(fd.get('confirm') || '').trim().toUpperCase() } });
      location.href = C.appUrl;
    },
  };

  const changes = {
    patient: async (el) => {
      S.patientId = Number(el.value);
      render();
    },
    archived: (el) => { S.showArchived = el.checked; render(); },
    hmed: (el) => { S.history.med = el.value; render(); },
    'carer-record': async (el) => {
      await api('carers/' + el.dataset.id, { method: 'PUT', body: { can_record: el.checked } });
      toast(el.checked ? 'Cet aidant peut noter une prise.' : 'Cet aidant peut seulement consulter.');
    },
  };

  document.addEventListener('click', async (e) => {
    const el = e.target.closest('[data-act]');
    if (!el || !actions[el.dataset.act]) return;
    e.preventDefault();
    try { await actions[el.dataset.act](el); } catch (err) { toast(err.message); }
  });
  document.addEventListener('submit', async (e) => {
    const f = e.target.closest('[data-form]');
    if (!f || !forms[f.dataset.form]) return;
    e.preventDefault();
    const btn = f.querySelector('[type=submit]');
    if (btn) btn.disabled = true;
    try { await forms[f.dataset.form](f); } catch (err) { toast(err.message); } finally { if (btn) btn.disabled = false; }
  });
  document.addEventListener('change', async (e) => {
    const el = e.target.closest('[data-change]');
    if (!el || !changes[el.dataset.change]) return;
    try { await changes[el.dataset.change](el); } catch (err) { toast(err.message); }
  });

  /* ---------- Connexion / inscription ---------- */

  const L_ICON = {
    ring: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5" pathLength="100" stroke-dasharray="78 22" transform="rotate(-90 12 12)"/><path d="M12 12V8M12 12l3 2"/></svg>',
    shield: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7.5 3v5.5c0 4.6-3.2 8.4-7.5 9.5-4.3-1.1-7.5-4.9-7.5-9.5V6z"/><path d="M12 8v4.5M12 15.8v.2"/></svg>',
    bell: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2.2 2.2 0 0 0 4 0"/></svg>',
    people: ICON.carers,
    list: ICON.history,
    lock: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/></svg>',
  };

  function landingHtml() {
    const feat = (icon, title, text) => '<article class="l-feat"><span class="l-ico">' + icon + '</span><h3>' + title + '</h3><p>' + text + '</p></article>';
    const demo = '<figure class="l-demo" aria-label="Exemple d\'écran : Paracétamol, prochaine prise possible à 14:15">' +
      '<div class="card med" aria-hidden="true">' + ring(0.42, '#E0533D', '1 h 20') + '<div>' +
      '<h3>Paracétamol <span class="muted" style="font-weight:400">500 mg</span></h3><p class="meta">Dernière prise : 08:15 (2 comprimés)</p>' +
      '<p class="state wait">Prochaine prise possible à 14:15</p><div class="bar"><span style="width:50%"></span></div><p class="meta">4 / 8 comprimés sur 24 h</p></div>' +
      '<div class="actions"><span class="btn grow">Pris</span></div></div><figcaption>Exemple : la carte d\'un médicament dans l\'appli.</figcaption></figure>';
    return '<div class="landing">' +
      '<header class="l-top"><div class="l-wrap spread"><img src="' + esc(C.logo) + '" alt="Rythmo" width="146" height="40"><a class="btn ghost small" href="#connexion" data-scroll="connexion">Se connecter</a></div></header>' +
      '<main>' +
      '<section class="l-hero"><div class="l-wrap l-hero-grid"><div class="l-intro">' +
      '<p class="l-kicker">Suivi des prises de médicaments</p>' +
      '<h1>Vos médicaments, à l\'heure. Et jamais trop.</h1>' +
      '<p class="l-lead">Rythmo note chaque prise, vous dit quand la suivante est permise et vous prévient avant de dépasser la dose maximale de votre ordonnance. Un proche peut suivre votre journée si vous le souhaitez.</p>' +
      '<ul class="l-badges"><li>' + ICON.check + 'Gratuit</li><li>' + ICON.check + 'Sans publicité</li><li>' + ICON.check + 'iPhone, Android et ordinateur</li></ul>' +
      '</div>' +
      '<div class="l-auth" id="connexion"><div class="card" id="auth-box"></div></div>' + demo + '</div></section>' +

      '<section class="l-section" aria-labelledby="l-what"><div class="l-wrap"><h2 id="l-what">Ce que fait Rythmo</h2><div class="l-grid">' +
      feat(L_ICON.ring, 'Le compte à rebours', 'Pour chaque médicament, l\'appli affiche le temps restant avant la prochaine prise autorisée, d\'après l\'intervalle de votre ordonnance.') +
      feat(L_ICON.shield, 'La dose maximale surveillée', 'Le total est compté sur 24 heures glissantes. Avant une prise trop tôt ou de trop, un message vous demande de confirmer.') +
      feat(L_ICON.bell, 'Des rappels à l\'heure', 'Une notification aux heures prévues, une relance après 30 minutes en cas d\'oubli, et un signal quand l\'intervalle est écoulé.') +
      feat(L_ICON.people, 'Un proche à vos côtés', 'Invitez un parent ou un aidant : il voit votre journée et il est prévenu si une prise prévue n\'est pas notée après une heure.') +
      feat(L_ICON.list, 'Un historique clair', 'Toutes les prises, jour par jour, à exporter ou imprimer pour votre médecin ou votre pharmacien.') +
      feat(L_ICON.lock, 'Vos données vous appartiennent', 'Téléchargez-les ou supprimez votre compte à tout moment. Aucune publicité, aucun pistage.') +
      '</div></div></section>' +

      '<section class="l-section l-alt" aria-labelledby="l-how"><div class="l-wrap"><h2 id="l-how">Commencer en 3 étapes</h2><ol class="l-steps">' +
      '<li><span class="l-num">1</span><h3>Créez votre compte</h3><p>Votre prénom et votre e-mail suffisent. Un lien vous permet de choisir votre mot de passe.</p></li>' +
      '<li><span class="l-num">2</span><h3>Recopiez votre ordonnance</h3><p>Pour chaque médicament : l\'intervalle entre deux prises, le maximum par prise et sur 24 h, les heures prévues.</p></li>' +
      '<li><span class="l-num">3</span><h3>Installez l\'appli</h3><p>Ajoutez Rythmo à l\'écran d\'accueil du téléphone, puis activez les rappels dans Réglages.</p></li>' +
      '</ol></div></section>' +

      '<section class="l-section" aria-labelledby="l-install"><div class="l-wrap"><h2 id="l-install">Installer Rythmo sur le téléphone</h2><div class="l-grid l-grid2">' +
      '<article class="l-feat"><h3>iPhone et iPad</h3><ol class="l-list"><li>Ouvrez cette page dans <strong>Safari</strong>.</li><li>Touchez le bouton <strong>Partager</strong>, puis <strong>Sur l\'écran d\'accueil</strong>.</li><li>Ouvrez Rythmo depuis son icône et activez les rappels (iOS 16.4 ou plus).</li></ol></article>' +
      '<article class="l-feat"><h3>Android</h3><ol class="l-list"><li>Ouvrez cette page dans <strong>Chrome</strong>.</li><li>Menu <strong>⋮</strong>, puis <strong>Installer l\'application</strong>.</li><li>Ouvrez Rythmo et activez les rappels dans Réglages.</li></ol></article>' +
      '</div></div></section>' +

      '<section class="l-section" aria-label="Avertissement"><div class="l-wrap"><div class="l-safety"><h2>Rythmo ne remplace pas votre médecin</h2>' +
      '<p>L\'appli ne propose aucune dose : elle applique les règles que vous recopiez de votre ordonnance. En cas de doute, demandez à votre médecin ou à votre pharmacien.</p>' +
      '<p><strong>Prise excessive ou malaise :</strong> Tox Info Suisse <a href="tel:145">145</a> · urgences <a href="tel:144">144</a>.</p></div></div></section>' +
      '</main>' +
      '<footer class="l-foot"><div class="l-wrap spread"><span>' + esc(C.siteName || 'Rythmo') + ' · Rythmo ' + esc(C.version) + '</span>' +
      (C.privacyUrl ? '<a href="' + esc(C.privacyUrl) + '">Politique de confidentialité</a>' : '') + '</div></footer></div>';
  }

  function authView(mode, invite, message) {
    const signup = C.openSignup;
    mode = mode || 'login';
    if (!document.getElementById('auth-box')) {
      app.innerHTML = landingHtml();
      app.querySelectorAll('[data-scroll]').forEach((a) => a.addEventListener('click', (e) => {
        e.preventDefault();
        document.getElementById('connexion').scrollIntoView({ behavior: 'smooth', block: 'start' });
        const first = document.querySelector('#auth-box input');
        if (first) setTimeout(() => first.focus({ preventScroll: true }), 400);
      }));
    }
    const box = document.getElementById('auth-box');
    let body = '';
    if (invite) body += '<div class="alert info"><strong>' + esc(invite) + ' vous invite comme proche aidant.</strong>Connectez-vous ou créez un compte pour accepter.</div>';
    if (message) body += '<div class="alert ok" role="status" style="margin-top:12px">' + message + '</div>';
    if (mode !== 'lost' && signup) {
      body += '<div class="seg" role="group" aria-label="Choix"><button type="button" data-mode="login" aria-pressed="' + (mode === 'login') + '">Se connecter</button>' +
        '<button type="button" data-mode="register" aria-pressed="' + (mode === 'register') + '">Créer un compte</button></div>';
    } else if (mode !== 'lost') {
      body += '<h2 class="l-box-title">Se connecter</h2>';
    }
    if (mode === 'login') {
      body += '<form class="stack" data-auth="login"><div class="field"><label for="al">E-mail</label><input id="al" name="login" type="text" autocomplete="username" inputmode="email" required></div>' +
        '<div class="field"><label for="ap">Mot de passe</label><input id="ap" name="password" type="password" autocomplete="current-password" required></div>' +
        '<button class="btn block" type="submit">Se connecter</button><button type="button" class="link" data-mode="lost">Mot de passe oublié ?</button></form>';
    } else if (mode === 'register') {
      body += '<form class="stack" data-auth="register"><div class="field"><label for="rn">Prénom</label><input id="rn" name="name" type="text" autocomplete="given-name" required></div>' +
        '<div class="field"><label for="re">E-mail</label><input id="re" name="email" type="email" autocomplete="email" required></div>' +
        '<label class="check"><input type="checkbox" name="consent" required> <span>J\'accepte que Rythmo enregistre mes médicaments et mes prises (données de santé) pour m\'envoyer des rappels. Je peux les télécharger ou les supprimer à tout moment.' +
        (C.privacyUrl ? ' <a href="' + esc(C.privacyUrl) + '" target="_blank" rel="noopener">Politique de confidentialité</a>' : '') + '</span></label>' +
        '<button class="btn block" type="submit">Créer mon compte</button><p class="small muted" style="margin:0">Vous recevrez un e-mail pour choisir votre mot de passe.</p></form>';
    } else {
      body += '<h2 class="l-box-title">Mot de passe oublié</h2><form class="stack" data-auth="lost"><div class="field"><label for="le">E-mail</label><input id="le" name="email" type="email" autocomplete="email" required></div>' +
        '<button class="btn block" type="submit">Recevoir un lien</button><button type="button" class="link" data-mode="login">Retour à la connexion</button></form>';
    }
    box.innerHTML = body;

    box.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => authView(b.dataset.mode, invite)));
    const f = box.querySelector('[data-auth]');
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(f);
      const btn = f.querySelector('[type=submit]');
      btn.disabled = true;
      try {
        if (f.dataset.auth === 'login') {
          await api('auth/login', { method: 'POST', body: { login: fd.get('login'), password: fd.get('password') } });
          location.reload();
          return;
        }
        if (f.dataset.auth === 'register') {
          await api('auth/register', { method: 'POST', body: { name: fd.get('name'), email: fd.get('email'), consent: !!fd.get('consent'), tz: Intl.DateTimeFormat().resolvedOptions().timeZone } });
          authView('login', invite, '<strong>Vérifiez votre boîte e-mail.</strong>Nous vous avons envoyé un lien pour choisir votre mot de passe. Revenez ensuite ici pour vous connecter.');
          return;
        }
        await api('auth/lost', { method: 'POST', body: { email: fd.get('email') } });
        authView('login', invite, 'Si un compte existe pour cette adresse, un lien vient de vous être envoyé.');
      } catch (err) {
        toast(err.message);
        btn.disabled = false;
      }
    });
  }

  function consentView() {
    app.innerHTML = '<div class="auth"><div class="logo"><img src="' + esc(C.logo) + '" alt="Rythmo" width="175" height="48"></div>' +
      '<form class="stack" data-form-consent><h1 style="font-size:22px">Avant de commencer</h1><label class="check"><input type="checkbox" name="consent" required> <span>J\'accepte que Rythmo enregistre mes médicaments et mes prises (données de santé) pour m\'envoyer des rappels. Je peux les télécharger ou les supprimer à tout moment.</span></label>' +
      '<button class="btn block" type="submit">Continuer</button></form></div>';
    app.querySelector('form').addEventListener('submit', async (e) => {
      e.preventDefault();
      S.me = await api('me', { method: 'POST', body: { consent: true } });
      start();
    });
  }

  /* ---------- Démarrage ---------- */

  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); S.deferredInstall = e; });
  window.addEventListener('hashchange', () => { if (S.me) render(); });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && S.me) refreshToday().catch(() => null); });

  async function start() {
    const params = new URLSearchParams(location.search);
    const invite = params.get('invite') || sessionStorage.getItem('rythmo_invite');
    if (invite) {
      try {
        const r = await api('carers/accept', { method: 'POST', body: { token: invite } });
        S.patientId = r.patient_id;
        toast('Vous suivez maintenant la journée de ' + r.name + '.');
        S.me = await api('me');
      } catch (e) {
        toast(e.message);
      }
      sessionStorage.removeItem('rythmo_invite');
    }
    if (params.get('patient')) {
      const pid = Number(params.get('patient'));
      if ((S.me.following || []).some((f) => f.id === pid)) S.patientId = pid;
    }
    if (params.has('invite') || params.has('patient')) history.replaceState(null, '', C.appUrl + location.hash);
    render();
    setInterval(() => { if (document.visibilityState === 'visible') refreshToday().catch(() => null); }, 5 * 60000);
  }

  async function boot() {
    registerSw();
    if (!C.loggedIn) {
      const invite = new URLSearchParams(location.search).get('invite');
      let who = '';
      if (invite) {
        sessionStorage.setItem('rythmo_invite', invite);
        try { who = (await api('carers/invite-info', { params: { token: invite } })).name; } catch (e) { who = ''; }
      }
      authView(invite && C.openSignup ? 'register' : 'login', who);
      return;
    }
    try {
      S.me = await api('me');
      sessionStorage.removeItem('rythmo_reloaded');
    } catch (e) {
      app.innerHTML = '<div class="auth"><div class="alert danger" role="alert"><strong>Chargement impossible</strong>' + esc(e.message) + '</div><p><button class="btn" onclick="location.reload()">Réessayer</button></p></div>';
      return;
    }
    S.patientId = S.me.id;
    const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (tz && tz !== S.me.tz) api('me', { method: 'POST', body: { tz: tz } }).then((m) => { S.me = m; }).catch(() => null);
    syncPush();
    if (!S.me.consent) { consentView(); return; }
    start();
  }

  boot();
})();
