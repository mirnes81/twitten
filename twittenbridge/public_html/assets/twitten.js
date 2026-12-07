/* Twitten — couche front partagée (V12)
 * - Appels Bridge (POST + jeton CSRF pour les écritures)
 * - Toasts, dialogues de confirmation, état « occupé » des boutons (anti double-clic)
 * - Formulaires : validation HTML5, erreur par champ renvoyée par le Bridge
 * - Boutons déclaratifs : <button data-tw-action="..." data-tw-params='{"id":1}' data-tw-confirm="..." data-tw-reload>
 * - Modale d'encaissement réutilisable (finance, listes, fiche facture)
 * - Export CSV (Excel FR/CH : séparateur « ; » + BOM UTF-8)
 */
(function () {
  'use strict';
  const TW = window.TW = window.TW || {};
  TW.csrf = (document.querySelector('meta[name="tw-csrf"]') || {}).content || '';

  /* ---------------------------------------------------------- utilitaires */
  TW.esc = s => String(s ?? '').replace(/[&<>'"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c]));
  TW.money = (v, cur = 'CHF') => {
    const n = Number(v || 0);
    const s = n.toLocaleString('de-CH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).replace(/[’`]/g, "'");
    return cur ? s + ' ' + cur : s;
  };
  TW.date = d => { if (!d) return '—'; const s = String(d).slice(0, 10).split('-'); return s.length === 3 ? `${s[2]}.${s[1]}.${s[0]}` : d; };
  TW.today = () => new Date().toISOString().slice(0, 10);

  /* ---------------------------------------------------------- API Bridge */
  TW.api = async function (action, params = {}, post = false, endpoint = 'api/twitten-api.php') {
    let url = endpoint + '?action=' + encodeURIComponent(action);
    const opt = { headers: { Accept: 'application/json' } };
    if (post) {
      opt.method = 'POST';
      opt.headers['Content-Type'] = 'application/x-www-form-urlencoded';
      opt.headers['X-CSRF-Token'] = TW.csrf;
      opt.body = new URLSearchParams(params);
    } else {
      url += '&' + new URLSearchParams(params);
    }
    let r;
    try { r = await fetch(url, opt); } catch (e) { return { ok: false, error: 'Connexion impossible : vérifiez le réseau puis réessayez.' }; }
    const txt = await r.text();
    try {
      const j = JSON.parse(txt);
      if (j && typeof j === 'object') { if (!j.ok && !j.error && !j.results) j.error = 'Opération refusée (HTTP ' + r.status + ')'; return j; }
    } catch (e) { /* réponse non JSON : message explicite ci-dessous */ }
    const why = { 401: 'Accès refusé : reconnectez-vous.', 403: 'Accès refusé par le serveur.', 404: 'Service introuvable sur le serveur Twitten.', 413: 'Données trop volumineuses pour le serveur.', 419: 'Session expirée : rechargez la page.', 500: 'Erreur interne du serveur Twitten.', 502: 'Serveur Dolibarr injoignable.', 504: 'Délai dépassé : l’opération a peut-être abouti, rechargez avant de réessayer.' }[r.status];
    return { ok: false, error: why || ('Réponse invalide du serveur (HTTP ' + r.status + ')') };
  };
  // compatibilité avec l'ancien code (object.php)
  window.api = TW.api;

  /* ---------------------------------------------------------- toasts */
  function toastZone() {
    let z = document.getElementById('toastZone');
    if (!z) { z = document.createElement('div'); z.id = 'toastZone'; z.className = 'position-fixed top-0 end-0 p-3'; z.style.zIndex = 2000; document.body.appendChild(z); }
    return z;
  }
  TW.toast = function (message, ok = true) {
    const el = document.createElement('div');
    const cls = ok === 'info' ? 'primary' : ok ? 'success' : 'danger';
    el.className = 'toast show align-items-center text-bg-' + cls + ' border-0 mb-2 shadow';
    el.setAttribute('role', ok ? 'status' : 'alert');
    el.innerHTML = '<div class="d-flex"><div class="toast-body">' + TW.esc(message) + '</div><button type="button" class="btn-close btn-close-white me-2 m-auto" aria-label="Fermer"></button></div>';
    el.querySelector('button').onclick = () => el.remove();
    toastZone().appendChild(el);
    setTimeout(() => el.remove(), ok ? 4500 : 9000);
  };
  window.toast = TW.toast;

  /* ---------------------------------------------------------- busy */
  TW.busy = async function (btn, fn) {
    if (!btn) return fn();
    if (btn.dataset.busy) return;
    btn.dataset.busy = '1';
    const html = btn.innerHTML; const w = btn.offsetWidth;
    btn.disabled = true; btn.style.minWidth = w + 'px';
    btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';
    try { return await fn(); }
    finally { btn.disabled = false; btn.innerHTML = html; btn.style.minWidth = ''; delete btn.dataset.busy; }
  };

  /* ---------------------------------------------------------- dialogue */
  TW.dialog = function (opts) {
    // opts: title, message (html autorisé si opts.html), confirmText, danger, fields:[{name,label,type,options,required,value,placeholder,help}]
    return new Promise(resolve => {
      const id = 'twDlg' + Date.now();
      const fields = (opts.fields || []).map(f => {
        const req = f.required ? ' required' : '';
        let input;
        if (f.type === 'select') input = `<select class="form-select" name="${f.name}"${req}><option value="">— Choisir —</option>${(f.options || []).map(o => `<option value="${TW.esc(o.value)}"${String(o.value) === String(f.value ?? '') ? ' selected' : ''}>${TW.esc(o.label)}</option>`).join('')}</select>`;
        else if (f.type === 'textarea') input = `<textarea class="form-control" rows="3" name="${f.name}" placeholder="${TW.esc(f.placeholder || '')}"${req}>${TW.esc(f.value || '')}</textarea>`;
        else input = `<input class="form-control" type="${f.type || 'text'}" name="${f.name}" value="${TW.esc(f.value || '')}" placeholder="${TW.esc(f.placeholder || '')}"${req}>`;
        return `<div class="mb-3"><label class="form-label">${TW.esc(f.label)}${f.required ? ' <span class="text-danger">*</span>' : ''}</label>${input}${f.help ? `<div class="form-text">${TW.esc(f.help)}</div>` : ''}</div>`;
      }).join('');
      const wrap = document.createElement('div');
      wrap.innerHTML = `<div class="modal fade" id="${id}" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form class="modal-content" novalidate>
        <div class="modal-header"><h5 class="modal-title">${TW.esc(opts.title || 'Confirmer')}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button></div>
        <div class="modal-body">${opts.message ? `<p class="mb-3" style="white-space:pre-line">${opts.html ? opts.message : TW.esc(opts.message)}</p>` : ''}${fields}</div>
        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Annuler</button><button type="submit" class="btn btn-${opts.danger ? 'danger' : 'primary'}">${TW.esc(opts.confirmText || 'Confirmer')}</button></div>
      </form></div></div>`;
      const el = wrap.firstElementChild; document.body.appendChild(el);
      const modal = new bootstrap.Modal(el); let result = null;
      el.querySelector('form').addEventListener('submit', e => {
        e.preventDefault();
        if (!e.target.checkValidity()) { e.target.classList.add('was-validated'); return; }
        result = Object.fromEntries(new FormData(e.target)); modal.hide();
      });
      el.addEventListener('shown.bs.modal', () => { const f = el.querySelector('input,select,textarea,button[type=submit]'); f && f.focus(); });
      el.addEventListener('hidden.bs.modal', () => { el.remove(); resolve(result); });
      modal.show();
    });
  };
  TW.confirm = (message, opts = {}) => TW.dialog({ title: opts.title || 'Confirmer', message, danger: opts.danger, confirmText: opts.confirmText }).then(r => r !== null);

  /* ---------------------------------------------------------- exécution d'action */
  TW.run = async function (action, params = {}, opts = {}) {
    const j = await TW.busy(opts.btn, () => TW.api(action, params, true));
    if (!j) return j;
    TW.toast(j.message || j.error || (j.ok ? 'Action effectuée' : 'Erreur'), !!j.ok);
    if (j.ok) {
      if (j.url && opts.openUrl !== false) window.open(j.url, '_blank', 'noopener');
      if (opts.onSuccess) opts.onSuccess(j);
      if (opts.reload) setTimeout(() => location.reload(), 600);
    }
    return j;
  };

  // Boutons déclaratifs
  document.addEventListener('click', async e => {
    const btn = e.target.closest('[data-tw-action]');
    if (!btn) return;
    e.preventDefault();
    let params = {};
    try { params = JSON.parse(btn.dataset.twParams || '{}'); } catch (_) { }
    if (btn.dataset.twDialog) {
      let cfg; try { cfg = JSON.parse(btn.dataset.twDialog); } catch (_) { cfg = null; }
      if (cfg) { const v = await TW.dialog(cfg); if (v === null) return; params = { ...params, ...v }; }
    } else if (btn.dataset.twConfirm) {
      if (!(await TW.confirm(btn.dataset.twConfirm, { danger: btn.dataset.twDanger !== undefined }))) return;
    }
    TW.run(btn.dataset.twAction, params, { btn, reload: btn.dataset.twReload !== undefined });
  });

  /* ---------------------------------------------------------- formulaires */
  TW.bindForm = function (form, action, opts = {}) {
    if (typeof form === 'string') form = document.querySelector(form);
    if (!form) return;
    let dirty = false;
    form.addEventListener('input', () => { dirty = true; form.classList.add('is-dirty'); });
    window.addEventListener('beforeunload', e => { if (dirty && opts.warnUnsaved !== false) { e.preventDefault(); e.returnValue = ''; } });
    form.addEventListener('submit', async e => {
      e.preventDefault();
      form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
      if (!form.checkValidity()) { form.classList.add('was-validated'); const bad = form.querySelector(':invalid'); bad && bad.focus(); return; }
      if (opts.validate) { const err = opts.validate(form); if (err) { TW.toast(err, false); return; } }
      const data = { ...(opts.extra || {}), ...Object.fromEntries(new FormData(form)) };
      const btn = e.submitter || form.querySelector('[type=submit]');
      const j = await TW.busy(btn, () => TW.api(action, data, true));
      TW.toast(j.message || j.error || 'Enregistré', !!j.ok);
      if (!j.ok && j.field) { const f = form.querySelector(`[name="${j.field}"]`); if (f) { f.classList.add('is-invalid'); f.focus(); } }
      if (j.ok) { dirty = false; form.classList.remove('is-dirty'); if (opts.onSuccess) opts.onSuccess(j); if (opts.reload) setTimeout(() => location.reload(), 600); }
    });
  };

  /* ---------------------------------------------------------- encaissement */
  let settingsCache = null;
  TW.financeSettings = async () => settingsCache || (settingsCache = await TW.api('finance_settings').then(j => j.settings || {}));

  TW.payment = async function (inv, opts = {}) {
    // inv: {id, ref, remaining, thirdparty}
    const s = await TW.financeSettings();
    const remaining = Number(inv.remaining || 0);
    const modes = (s.payment_modes || []).map(m => `<option value="${m.id}">${TW.esc(m.label)}</option>`).join('');
    const banks = (s.bank_accounts || []).map(b => `<option value="${b.id}">${TW.esc(b.label)}${b.currency ? ' (' + TW.esc(b.currency) + ')' : ''}</option>`).join('');
    const defaultMode = (s.payment_modes || []).find(m => ['VIR', 'VIREMENT'].includes(String(m.code).toUpperCase()));
    const wrap = document.createElement('div');
    wrap.innerHTML = `<div class="modal fade" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-lg"><form class="modal-content" novalidate>
      <div class="modal-header"><div><h5 class="modal-title mb-0"><i class="bi bi-cash-coin text-success"></i> Encaisser ${TW.esc(inv.ref || '')}</h5><div class="small text-muted">${TW.esc(inv.thirdparty || '')}</div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="pay-summary mb-3"><div><small>Reste à payer</small><strong>${TW.money(remaining)}</strong></div><div class="pay-quick"><button type="button" class="btn btn-sm btn-outline-secondary" data-q="1">Solde total</button><button type="button" class="btn btn-sm btn-outline-secondary" data-q="0.5">50 %</button></div></div>
        <div class="row g-3">
          <div class="col-md-4"><label class="form-label">Montant reçu <span class="text-danger">*</span></label><div class="input-group"><input name="amount" type="number" step="0.01" min="0.01" max="${remaining.toFixed(2)}" class="form-control form-control-lg text-end" value="${remaining.toFixed(2)}" required><span class="input-group-text">CHF</span></div><div class="invalid-feedback">Entre 0.01 et ${TW.money(remaining)}</div></div>
          <div class="col-md-4"><label class="form-label">Date de paiement <span class="text-danger">*</span></label><input name="datep" type="date" max="${s.today || TW.today()}" class="form-control form-control-lg" value="${s.today || TW.today()}" required></div>
          <div class="col-md-4"><label class="form-label">Mode de règlement <span class="text-danger">*</span></label><select name="mode_id" class="form-select form-select-lg" required><option value="">— Choisir —</option>${modes}</select></div>
          <div class="col-md-6"><label class="form-label">Compte bancaire ${s.bank_required ? '<span class="text-danger">*</span>' : ''}</label><select name="account_id" class="form-select" ${s.bank_required ? 'required' : ''}><option value="">${s.bank_required ? '— Choisir —' : 'Aucun'}</option>${banks}</select></div>
          <div class="col-md-6"><label class="form-label">N° / référence (QR-facture, virement…)</label><input name="num" class="form-control" maxlength="50"></div>
          <div class="col-12"><label class="form-label">Note interne</label><textarea name="note" rows="2" class="form-control"></textarea></div>
        </div>
        <div class="pay-preview small mt-3"></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Annuler</button><button class="btn btn-success" type="submit"><i class="bi bi-check2-circle"></i> Enregistrer le paiement</button></div>
    </form></div></div>`;
    const el = wrap.firstElementChild; document.body.appendChild(el);
    const form = el.querySelector('form'); const amount = form.amount; const preview = el.querySelector('.pay-preview');
    if (defaultMode) form.mode_id.value = defaultMode.id;
    if ((s.bank_accounts || []).length === 1) form.account_id.value = s.bank_accounts[0].id;
    const upd = () => {
      const a = Number(amount.value || 0); const rest = Math.round((remaining - a) * 100) / 100;
      preview.innerHTML = a <= 0 ? '' : rest <= 0.004 ? '<span class="text-success"><i class="bi bi-check-circle"></i> La facture sera <b>soldée</b> et classée payée.</span>' : `<span class="text-warning-emphasis"><i class="bi bi-info-circle"></i> Paiement partiel — il restera <b>${TW.money(rest)}</b>.</span>`;
    };
    amount.addEventListener('input', upd); upd();
    el.querySelectorAll('[data-q]').forEach(b => b.onclick = () => { amount.value = (remaining * Number(b.dataset.q)).toFixed(2); upd(); });
    const modal = new bootstrap.Modal(el);
    el.addEventListener('shown.bs.modal', () => amount.select());
    el.addEventListener('hidden.bs.modal', () => el.remove());
    form.addEventListener('submit', async e => {
      e.preventDefault();
      form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
      if (!form.checkValidity()) { form.classList.add('was-validated'); return; }
      const data = { id: inv.id, ...Object.fromEntries(new FormData(form)) };
      const j = await TW.busy(e.submitter, () => TW.api('invoice_payment_add', data, true));
      TW.toast(j.message || j.error, !!j.ok);
      if (!j.ok) { if (j.field && form[j.field]) form[j.field].classList.add('is-invalid'); return; }
      modal.hide();
      if (opts.onSuccess) opts.onSuccess(j); else setTimeout(() => location.reload(), 600);
    });
    modal.show();
  };
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-tw-pay]');
    if (!b) return;
    e.preventDefault();
    try { TW.payment(JSON.parse(b.dataset.twPay)); } catch (_) { TW.toast('Données facture invalides', false); }
  });

  /* ---------------------------------------------------------- export CSV */
  TW.csv = function (filename, headers, rows) {
    const cell = v => { const s = String(v ?? ''); return /[;"\n\r]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
    const out = [headers.map(cell).join(';')].concat(rows.map(r => r.map(cell).join(';'))).join('\r\n');
    const blob = new Blob(['﻿' + out], { type: 'text/csv;charset=utf-8' });
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = filename; document.body.appendChild(a); a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 500);
  };
  // Exporte un tableau HTML : colonnes .no-export ignorées, valeur brute lue dans data-v si présente
  TW.exportTable = function (table, filename) {
    if (typeof table === 'string') table = document.querySelector(table);
    if (!table) return;
    const skip = [...table.querySelectorAll('thead th')].map(th => th.classList.contains('no-export'));
    const headers = [...table.querySelectorAll('thead th')].filter((_, i) => !skip[i]).map(th => th.textContent.replace(/\s+/g, ' ').trim());
    const rows = [...table.querySelectorAll('tbody tr')].filter(tr => !tr.classList.contains('no-export'))
      .map(tr => [...tr.children].filter((_, i) => !skip[i]).map(td => td.dataset.v ?? td.innerText.replace(/\s+/g, ' ').trim()));
    TW.csv(filename, headers, rows);
  };
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-tw-export]');
    if (!b) return;
    e.preventDefault();
    TW.exportTable(b.dataset.twExport, b.dataset.twFilename || 'export-twitten.csv');
  });

  /* ---------------------------------------------------------- graphiques */
  TW.chart = function (id, config) {
    const el = document.getElementById(id);
    if (!el || !window.Chart) return null;
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.color = '#667085';
    return new Chart(el, config);
  };
  TW.moneyTick = v => Math.abs(v) >= 1000 ? (v / 1000).toLocaleString('de-CH', { maximumFractionDigits: 1 }) + 'k' : v;

  /* ---------------------------------------------------------- recherche globale */
  const gs = document.getElementById('globalSearch'), box = document.getElementById('searchBox');
  if (gs && box) {
    let t, ctrl, idx = -1;
    const labels = { client: 'Client', invoice: 'Facture', propal: 'Devis' };
    const render = items => {
      idx = -1;
      box.innerHTML = items.map((x, i) => `<a class="result" data-i="${i}" href="object.php?type=${encodeURIComponent(x.type)}&id=${encodeURIComponent(x.id)}"><div><b>${TW.esc(x.title)}</b><div class="text-muted small">${TW.esc(x.subtitle || '')} ${x.meta ? '· ' + TW.esc(x.meta) : ''}</div></div><span class="badge bg-light text-dark">${TW.esc(labels[x.type] || x.type)}</span></a>`).join('') || '<div class="p-3 text-muted">Aucun résultat</div>';
      box.classList.remove('d-none');
    };
    gs.addEventListener('input', () => {
      clearTimeout(t);
      t = setTimeout(async () => {
        const q = gs.value.trim();
        if (q.length < 2) { box.classList.add('d-none'); return; }
        box.innerHTML = '<div class="p-3 text-muted"><span class="spinner-border spinner-border-sm"></span> Recherche…</div>'; box.classList.remove('d-none');
        const j = await TW.api('search', { q });
        if (gs.value.trim() === q) render(j.items || []);
      }, 220);
    });
    gs.addEventListener('keydown', e => {
      const links = [...box.querySelectorAll('a.result')];
      if (e.key === 'Escape') { box.classList.add('d-none'); gs.blur(); return; }
      if (!links.length) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault(); idx = (idx + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length;
        links.forEach((l, i) => l.classList.toggle('active', i === idx)); links[idx].scrollIntoView({ block: 'nearest' });
      }
      if (e.key === 'Enter') { e.preventDefault(); (links[idx] || links[0]).click(); }
    });
    document.addEventListener('click', e => { if (!box.contains(e.target) && e.target !== gs) box.classList.add('d-none'); });
    document.addEventListener('keydown', e => { if (e.key === '/' && !/input|textarea|select/i.test(document.activeElement.tagName)) { e.preventDefault(); gs.focus(); } });
  }

  /* ---------------------------------------------------------- navigation mobile */
  const tg = document.getElementById('twNavToggle');
  if (tg) tg.addEventListener('click', () => document.body.classList.toggle('nav-open'));

  /* ---------------------------------------------------------- compat ancien code */
  window.openObject = (type, id) => { window.location = 'object.php?type=' + encodeURIComponent(type) + '&id=' + id; };
  window.saveNote = async function (type, id) {
    const el = document.getElementById('noteText'); const note = (el.value || '').trim();
    if (!note) { el.classList.add('is-invalid'); el.focus(); return; }
    const vis = document.querySelector('input[name=noteVisibility]:checked');
    await TW.run('add_note', { type, id, note, visibility: vis ? vis.value : 'private' }, { btn: window.event && window.event.currentTarget, reload: true });
  };
  window.createTask = async function (type, id) {
    const label = document.getElementById('taskLabel'); if (!label.value.trim()) { label.classList.add('is-invalid'); label.focus(); return; }
    await TW.run('create_task', { type, id, label: label.value.trim(), datep: document.getElementById('taskDate').value, note: document.getElementById('taskNote').value }, { btn: window.event && window.event.currentTarget, reload: true });
  };
})();
