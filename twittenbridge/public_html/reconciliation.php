<?php
/** Rapprochement bancaire : écritures Dolibarr non rapprochées, pointage contre le solde du relevé. */
require_once __DIR__.'/app.php';
$accountId = (int) tw_get('account_id', 0);
$from = tw_date_get('date_from'); $to = tw_date_get('date_to');
$dir = in_array(tw_get('direction'), ['credit', 'debit'], true) ? tw_get('direction') : '';
$j = tw_bridge('bank_unreconciled', ['account_id' => $accountId ?: '', 'date_from' => $from, 'date_to' => $to, 'direction' => $dir]);
$accountId = (int) ($j['account_id'] ?? $accountId);
$t = $j['totals'] ?? [];
$acc = null; foreach ($j['accounts'] ?? [] as $a) if ((int) $a['id'] === $accountId) $acc = $a;
$cur = $acc['currency'] ?? 'CHF';
layout_start('Rapprochement bancaire', ['subtitle' => 'Pointez les écritures Dolibarr avec votre relevé bancaire', 'active' => 'reconciliation.php']);
?>
<form class="cardx p-3 mb-3" method="get" id="recFilter">
  <div class="row g-2 align-items-end">
    <div class="col-md-4"><label class="form-label small mb-1">Compte bancaire</label>
      <select name="account_id" class="form-select" onchange="this.form.submit()">
        <?php foreach ($j['accounts'] ?? [] as $a): ?><option value="<?=(int) $a['id']?>" <?=(int) $a['id'] === $accountId ? 'selected' : ''?>><?=h($a['label'].' · '.$a['currency'].($a['iban'] ? ' · '.$a['iban'] : ''))?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1">Du</label><input type="date" name="date_from" class="form-control" value="<?=h($from)?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1">Au</label><input type="date" name="date_to" class="form-control" value="<?=h($to)?>"></div>
    <div class="col-md-2"><label class="form-label small mb-1">Sens</label><select name="direction" class="form-select"><option value="">Tous</option><option value="credit" <?=$dir === 'credit' ? 'selected' : ''?>>Entrées</option><option value="debit" <?=$dir === 'debit' ? 'selected' : ''?>>Sorties</option></select></div>
    <div class="col-md-2 d-flex gap-2"><button class="btn btn-dark flex-grow-1" type="submit"><i class="bi bi-funnel"></i> Filtrer</button><a class="btn btn-light" href="reconciliation.php?account_id=<?=$accountId?>" title="Réinitialiser"><i class="bi bi-x-lg"></i></a></div>
  </div>
</form>
<?=tw_warnings($j)?>
<?php if (!empty($j['ok'])): if (empty($j['accounts'])): ?>
  <div class="empty-state cardx p-5">Aucun compte bancaire actif dans Dolibarr (module Banque).</div>
<?php else: ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-xl-3"><div class="cardx fin-kpi tone-primary"><div class="metric-label">Solde comptable Dolibarr</div><div class="metric-value"><?=money($t['balance'] ?? 0, $cur)?></div><div class="metric-sub">Toutes écritures</div></div></div>
  <div class="col-6 col-xl-3"><div class="cardx fin-kpi tone-success"><div class="metric-label">Solde rapproché</div><div class="metric-value" id="recReconciled" data-v="<?=h($t['reconciled_balance'] ?? 0)?>"><?=money($t['reconciled_balance'] ?? 0, $cur)?></div><div class="metric-sub">Dernier relevé : <?=h(($t['last_releve'] ?? '') ?: '—')?></div></div></div>
  <div class="col-6 col-xl-3"><div class="cardx fin-kpi tone-warning"><div class="metric-label">Non rapprochées</div><div class="metric-value"><?=(int) ($t['count'] ?? 0)?></div><div class="metric-sub">+<?=money($t['credit'] ?? 0, '')?> / <?=money($t['debit'] ?? 0, '')?></div></div></div>
  <div class="col-6 col-xl-3"><div class="cardx fin-kpi tone-info"><div class="metric-label">Import automatique</div><div class="metric-value fs-6"><a href="bank-import.php" class="stretched-link text-decoration-none">Importer un camt.054 →</a></div><div class="metric-sub">Encaisse et rapproche en un passage</div></div></div>
</div>
<?php if (!empty($t['truncated'])): ?><div class="alert alert-warning small">Seules les 500 écritures les plus récentes sont affichées : réduisez la période.</div><?php endif; ?>

<form id="recForm" class="cardx p-0 overflow-hidden" novalidate>
  <input type="hidden" name="account_id" value="<?=$accountId?>">
  <div class="p-3 border-bottom bg-light-subtle">
    <div class="row g-3 align-items-end">
      <div class="col-md-3"><label class="form-label">N° de relevé <span class="text-danger">*</span></label><input name="releve" class="form-control" required maxlength="50" pattern="[A-Za-z0-9._\-\/ ]{1,50}" value="<?=h(date('Ym'))?>"><div class="invalid-feedback">Obligatoire — lettres, chiffres, . _ - /</div></div>
      <div class="col-md-3"><label class="form-label">Solde final du relevé (<?=h($cur)?>)</label><input name="statement_balance" type="number" step="0.01" class="form-control text-end" placeholder="facultatif — contrôle d’écart"></div>
      <div class="col-md-6"><div id="recCheck" class="small"></div></div>
    </div>
  </div>
  <div class="section-toolbar p-3"><div class="small text-muted" id="recSel">Aucune écriture sélectionnée.</div>
    <div class="d-flex gap-2"><a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="<?=h($j['dolibarr_url'] ?? '#')?>"><i class="bi bi-box-arrow-up-right"></i> Ouvrir dans Dolibarr</a><button type="button" class="btn btn-sm btn-outline-secondary" data-tw-export="#recTable" data-tw-filename="non-rapprochees-<?=date('Ymd')?>.csv"><i class="bi bi-download"></i> CSV</button></div></div>
  <div class="table-responsive"><table class="table table-hover table-modern align-middle mb-0" id="recTable">
    <thead><tr><th class="no-export" style="width:36px"><input type="checkbox" class="form-check-input" id="recAll" aria-label="Tout sélectionner"></th><th>Date</th><th>Libellé</th><th>Lié à</th><th class="text-end">Montant</th><th class="no-export"></th></tr></thead>
    <tbody>
    <?php foreach ($j['lines'] ?? [] as $l): ?>
      <tr data-id="<?=(int) $l['id']?>" data-amount="<?=h($l['amount'])?>">
        <td class="no-export"><input type="checkbox" class="form-check-input rec-cb" aria-label="Sélectionner"></td>
        <td data-v="<?=h($l['dateo'])?>" class="text-nowrap"><?=tw_date($l['dateo'])?><?php if (!empty($l['datev']) && $l['datev'] !== $l['dateo']): ?><div class="small text-muted">valeur <?=tw_date($l['datev'])?></div><?php endif; ?></td>
        <td><?=h(preg_replace('/^\((.*)\)$/', '$1', (string) $l['label']) ?: '—')?><?php if (!empty($l['num_chq'])): ?><div class="small text-muted"><?=h($l['num_chq'])?></div><?php endif; ?></td>
        <td class="small"><?php foreach ($l['invoices'] as $iv): ?><a href="object.php?type=invoice&id=<?=(int) $iv['id']?>" class="me-1"><?=h($iv['ref'])?></a><?php endforeach; ?><?php if (!$l['invoices']) echo h(implode(', ', array_unique(array_column($l['links'], 'type'))) ?: '—'); ?></td>
        <td class="text-end fw-semibold text-nowrap <?=$l['amount'] < 0 ? 'text-danger' : 'text-success'?>" data-v="<?=h($l['amount'])?>"><?=money($l['amount'], $cur)?></td>
        <td class="no-export text-end"><a class="btn btn-sm btn-light" target="_blank" rel="noopener" href="<?=h($l['url'])?>" title="Écriture dans Dolibarr"><i class="bi bi-box-arrow-up-right"></i></a></td>
      </tr>
    <?php endforeach; if (empty($j['lines'])): ?><tr class="no-export"><td colspan="6" class="text-center text-muted py-5">Tout est rapproché sur ce compte. 👏</td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <div class="p-3 border-top d-flex justify-content-end"><button type="submit" class="btn btn-success btn-lg" id="recApply" disabled><i class="bi bi-check2-square"></i> Rapprocher la sélection</button></div>
</form>
<?php endif; endif;
layout_end(<<<'JS'
(() => {
  const form = document.getElementById('recForm'); if (!form) return;
  const cbs = [...form.querySelectorAll('.rec-cb')], all = document.getElementById('recAll');
  const reconciled = Number(document.getElementById('recReconciled')?.dataset.v || 0);
  function upd() {
    const sel = cbs.filter(c => c.checked); const sum = sel.reduce((a, c) => a + Number(c.closest('tr').dataset.amount), 0);
    cbs.forEach(c => c.closest('tr').classList.toggle('is-selected', c.checked));
    all.checked = sel.length > 0 && sel.length === cbs.length; all.indeterminate = sel.length > 0 && sel.length < cbs.length;
    document.getElementById('recSel').innerHTML = sel.length ? `<b>${sel.length}</b> écriture(s) sélectionnée(s) · total <b>${TW.money(sum)}</b>` : 'Aucune écriture sélectionnée.';
    const target = form.statement_balance.value; const chk = document.getElementById('recCheck');
    if (target !== '') {
      const after = Math.round((reconciled + sum) * 100) / 100; const gap = Math.round((Number(target) - after) * 100) / 100;
      chk.innerHTML = Math.abs(gap) < 0.005 ? `<span class="text-success fw-semibold"><i class="bi bi-check-circle-fill"></i> Solde rapproché après pointage = solde du relevé (${TW.money(after)}).</span>` : `<span class="text-danger fw-semibold"><i class="bi bi-exclamation-triangle-fill"></i> Écart de ${TW.money(gap)}</span> <span class="text-muted">— rapproché après pointage : ${TW.money(after)}</span>`;
    } else chk.innerHTML = '<span class="text-muted">Saisissez le solde final du relevé pour contrôler l’écart avant de valider.</span>';
    document.getElementById('recApply').disabled = sel.length === 0;
    return { sel, sum };
  }
  all.addEventListener('change', () => { cbs.forEach(c => { if (!c.closest('tr').classList.contains('d-none')) c.checked = all.checked; }); upd(); });
  form.addEventListener('change', upd); form.addEventListener('input', e => { if (e.target.name === 'statement_balance') upd(); });
  form.querySelectorAll('tbody tr[data-id]').forEach(tr => tr.addEventListener('click', e => { if (e.target.closest('a,input,button')) return; const c = tr.querySelector('.rec-cb'); c.checked = !c.checked; upd(); }));
  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (!form.checkValidity()) { form.classList.add('was-validated'); form.releve.focus(); return; }
    const { sel, sum } = upd(); if (!sel.length) return;
    let warn = '';
    if (form.statement_balance.value !== '') { const gap = Math.round((Number(form.statement_balance.value) - reconciled - sum) * 100) / 100; if (Math.abs(gap) >= 0.005) warn = `\n\n⚠ Écart avec le solde du relevé : ${TW.money(gap)}.`; }
    if (!(await TW.confirm(`Marquer ${sel.length} écriture(s) (total ${TW.money(sum)}) comme rapprochée(s) sur le relevé « ${form.releve.value} » ?${warn}`, { title: 'Rapprocher', confirmText: 'Rapprocher', danger: !!warn }))) return;
    await TW.run('bank_reconcile', { account_id: form.account_id.value, releve: form.releve.value.trim(), ids: sel.map(c => c.closest('tr').dataset.id).join(',') }, { btn: document.getElementById('recApply'), reload: true });
  });
  upd();
})();
JS);
