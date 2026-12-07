<?php
/**
 * Import bancaire camt.054 (QR-factures / avis de crédit) + contrôle + encaissement + rapprochement.
 * Étape 1 : téléversement (XML ou ZIP) — lu et vérifié par Twitten (camt.lib.php).
 * Étape 2 : propositions et contrôles calculés par le Bridge (camt_match), décision ligne par ligne.
 * Étape 3 : application par le Bridge (camt_apply via api/camt.php), résultat ligne par ligne.
 */
require_once __DIR__.'/app.php';
require_once __DIR__.'/camt.lib.php';

const TW_CAMT_SESSION_MAX = 5;
$_SESSION['tw_camt'] = isset($_SESSION['tw_camt']) && is_array($_SESSION['tw_camt']) ? $_SESSION['tw_camt'] : [];
// Purge : imports de plus de 24 h
foreach ($_SESSION['tw_camt'] as $k => $imp) if (($imp['time'] ?? 0) < time() - 86400) unset($_SESSION['tw_camt'][$k]);

$uploadErrors = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  if (!tw_csrf_check($_POST['_csrf'] ?? '')) $uploadErrors[] = 'Session expirée : rechargez la page puis recommencez.';
  elseif (empty($_FILES['camt']) || !is_array($_FILES['camt']) || is_array($_FILES['camt']['name'] ?? null)) $uploadErrors[] = 'Aucun fichier reçu. Si le fichier est volumineux, la limite du serveur (post_max_size) est peut-être dépassée.';
  elseif ($_FILES['camt']['error'] !== UPLOAD_ERR_OK) $uploadErrors[] = tw_upload_error((int) $_FILES['camt']['error']);
  else {
    $name = (string) $_FILES['camt']['name'];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xml', 'zip', 'camt', 'c54', 'txt'], true)) $uploadErrors[] = 'Format non pris en charge (.'.h($ext).') : choisissez le fichier camt.054 au format XML, ou une archive ZIP de fichiers XML.';
    elseif (!is_uploaded_file($_FILES['camt']['tmp_name'])) $uploadErrors[] = 'Téléversement invalide.';
    else {
      $parsed = tw_camt_parse_upload($_FILES['camt']['tmp_name'], $name);
      if ($parsed['errors']) $uploadErrors = $parsed['errors'];
      elseif (!$parsed['entries']) $uploadErrors[] = 'Le fichier est lisible mais ne contient aucune transaction.';
      else {
        $id = bin2hex(random_bytes(8));
        $_SESSION['tw_camt'][$id] = ['name' => $name, 'time' => time(), 'parsed' => $parsed, 'results' => null];
        while (count($_SESSION['tw_camt']) > TW_CAMT_SESSION_MAX) array_shift($_SESSION['tw_camt']);
        header('Location: bank-import.php?import='.$id); exit;
      }
    }
  }
}

$importId = preg_match('/^[a-f0-9]{16}$/', tw_get('import')) ? tw_get('import') : '';
$imp = $importId ? ($_SESSION['tw_camt'][$importId] ?? null) : null;

layout_start('Import bancaire camt.054', ['subtitle' => 'Paiements QR-facture et virements reçus : contrôle, encaissement des factures et rapprochement bancaire', 'active' => 'bank-import.php']);
$step = $imp ? (!empty($imp['results']) ? 3 : 2) : 1;
?>
<ol class="tw-steps mb-3" aria-label="Étapes">
  <li class="<?=$step>=1?'done':''?> <?=$step===1?'current':''?>"><span>1</span> Fichier</li>
  <li class="<?=$step>=2?'done':''?> <?=$step===2?'current':''?>"><span>2</span> Contrôle & choix</li>
  <li class="<?=$step===3?'done current':''?>"><span>3</span> Résultat</li>
</ol>
<?php if ($importId && !$imp): ?>
  <div class="alert alert-warning"><i class="bi bi-hourglass-bottom"></i> Cet import a expiré (session fermée ou plus de 24 h). Téléversez à nouveau le fichier : les transactions déjà traitées seront reconnues et <b>ne seront pas encaissées deux fois</b>.</div>
<?php endif; ?>

<?php if (!$imp): /* ================= ÉTAPE 1 ================= */ ?>
<div class="row g-3">
  <div class="col-xl-7">
    <form class="cardx p-4 h-100" method="post" enctype="multipart/form-data" id="camtUpload" novalidate>
      <input type="hidden" name="_csrf" value="<?=h(tw_csrf_token())?>">
      <input type="hidden" name="MAX_FILE_SIZE" value="10485760">
      <h4 class="mb-1">Téléverser un relevé camt.054</h4>
      <p class="text-muted small mb-3">Fichier XML ISO 20022 (camt.054, camt.053 ou camt.052) ou archive ZIP en contenant plusieurs. 10 Mo maximum.</p>
      <?php foreach ($uploadErrors as $e): ?><div class="alert alert-danger d-flex gap-2"><i class="bi bi-x-octagon"></i><div><?=h($e)?></div></div><?php endforeach; ?>
      <label class="tw-drop" for="camtFile" id="camtDrop">
        <i class="bi bi-cloud-arrow-up fs-1 text-primary"></i>
        <div class="fw-semibold mt-2">Glissez le fichier ici ou cliquez pour le choisir</div>
        <div class="small text-muted" id="camtFileName">.xml ou .zip</div>
        <input type="file" class="visually-hidden" name="camt" id="camtFile" accept=".xml,.zip,application/xml,text/xml,application/zip" required>
      </label>
      <div class="invalid-feedback d-block mt-2 d-none" id="camtFileError">Choisissez un fichier.</div>
      <div class="d-flex justify-content-end gap-2 mt-3">
        <button class="btn btn-primary btn-lg" type="submit" id="camtSubmit"><i class="bi bi-search"></i> Analyser le fichier</button>
      </div>
      <p class="small text-muted mt-3 mb-0"><i class="bi bi-shield-check"></i> L’analyse ne modifie rien dans Dolibarr. Rien n’est encaissé avant votre validation à l’étape suivante.</p>
    </form>
  </div>
  <div class="col-xl-5">
    <div class="cardx p-4 h-100">
      <h5><i class="bi bi-question-circle"></i> Où trouver le fichier ?</h5>
      <ul class="small mb-3">
        <li><b>PostFinance</b> : E-Finance → Documents → « Avis de crédit camt.054 » (ou abonnement aux fichiers camt).</li>
        <li><b>UBS / Credit Suisse</b> : E-Banking → Paiements → Fichiers de crédit → ISO 20022 camt.054.</li>
        <li><b>Raiffeisen / BCV / banques cantonales</b> : Relevés électroniques → camt.054 (QR / BVR).</li>
      </ul>
      <h6>Ce que fait l’import</h6>
      <ul class="small mb-0">
        <li>Associe chaque paiement à la facture (référence QR, n° de facture cité, payeur + montant).</li>
        <li>Refuse les doublons : une transaction déjà importée est reconnue et bloquée.</li>
        <li>Repère les paiements déjà saisis à la main : ils sont <b>rapprochés</b>, pas ré-encaissés.</li>
        <li>Jamais de paiement supérieur au reste dû, ni sur une facture déjà payée.</li>
      </ul>
    </div>
  </div>
</div>
<?php if ($_SESSION['tw_camt']): ?>
<div class="cardx p-3 mt-3"><h6 class="mb-2">Imports récents (cette session)</h6><div class="list-group list-group-flush">
<?php foreach (array_reverse($_SESSION['tw_camt'], true) as $k => $i): $cnt = count($i['parsed']['entries'] ?? []); ?>
  <a class="list-group-item list-group-item-action d-flex justify-content-between" href="?import=<?=h($k)?>"><span><i class="bi bi-file-earmark-code"></i> <?=h($i['name'])?> <small class="text-muted">· <?=date('d.m.Y H:i', $i['time'])?> · <?=$cnt?> transaction(s)</small></span><?=!empty($i['results']) ? '<span class="badge text-bg-success">Traité</span>' : '<span class="badge text-bg-warning">À valider</span>'?></a>
<?php endforeach; ?></div></div>
<?php endif; ?>
<?php
layout_end(<<<'JS'
(() => {
  const f = document.getElementById('camtUpload'), inp = document.getElementById('camtFile'), drop = document.getElementById('camtDrop'), nm = document.getElementById('camtFileName'), errEl = document.getElementById('camtFileError');
  const show = () => { const file = inp.files[0]; nm.textContent = file ? file.name + ' — ' + (file.size / 1024).toFixed(0) + ' Ko' : '.xml ou .zip'; drop.classList.toggle('has-file', !!file); errEl.classList.add('d-none'); };
  inp.addEventListener('change', show);
  ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('drag'); }));
  ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('drag'); }));
  drop.addEventListener('drop', e => { if (e.dataTransfer.files.length) { inp.files = e.dataTransfer.files; show(); } });
  f.addEventListener('submit', e => {
    const file = inp.files[0];
    let msg = '';
    if (!file) msg = 'Choisissez un fichier camt.054 (.xml ou .zip).';
    else if (file.size > 10485760) msg = 'Fichier trop volumineux (max. 10 Mo).';
    else if (!/\.(xml|zip|camt|c54|txt)$/i.test(file.name)) msg = 'Format non pris en charge : fichier .xml ou .zip attendu.';
    if (msg) { e.preventDefault(); errEl.textContent = msg; errEl.classList.remove('d-none'); return; }
    const b = document.getElementById('camtSubmit'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Analyse…';
  });
})();
JS);
exit;
endif;

/* ================= ÉTAPE 2 / 3 ================= */
$parsed = $imp['parsed'];
$entries = $parsed['entries'];
$accountParam = (int) tw_get('account', 0);
$m = tw_bridge('camt_match', ['entries' => json_encode($entries, JSON_UNESCAPED_UNICODE), 'account_id' => $accountParam ?: ''], true, 60);
$rows = $m['rows'] ?? [];
$rowByKey = array_column($rows, null, 'key');
$accounts = $m['accounts'] ?? [];
$modes = $m['payment_modes'] ?? [];
$accountId = (int) ($m['account_id'] ?? 0);
$defaultMode = 0; foreach ($modes as $md) if (in_array(strtoupper((string) $md['code']), ['VIR', 'VIREMENT', 'QR'], true)) { $defaultMode = (int) $md['id']; break; }
$credits = array_filter($entries, fn($e) => $e['direction'] === 'credit');
$stats = ['matched' => 0, 'review' => 0, 'unmatched' => 0, 'done' => 0, 'skip' => 0, 'reconcile' => 0, 'debit' => 0, 'error' => 0];
$auto = 0.0; foreach ($rows as $r) { $stats[$r['state']] = ($stats[$r['state']] ?? 0) + 1; if ($r['action'] === 'pay') $auto += (float) $r['amount']; }
$st0 = $parsed['statements'][0] ?? [];
$period = array_filter(array_column($entries, 'booking_date'));
?>
<?=tw_warnings($m)?>
<?php foreach ($parsed['warnings'] as $w): ?><div class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle"></i> <?=h($w)?></div><?php endforeach; ?>

<div class="row g-3 mb-3">
  <div class="col-6 col-xl"><div class="cardx fin-kpi tone-primary"><div class="metric-label">Fichier</div><div class="metric-value fs-6 text-truncate" title="<?=h($imp['name'])?>"><?=h($imp['name'])?></div><div class="metric-sub"><?=h(implode(', ', array_unique(array_column($parsed['files'], 'type'))))?> · <?=$period ? tw_date(min($period)).' → '.tw_date(max($period)) : ''?></div></div></div>
  <div class="col-6 col-xl"><div class="cardx fin-kpi tone-info"><div class="metric-label">Transactions</div><div class="metric-value"><?=count($entries)?></div><div class="metric-sub"><?=count($credits)?> crédit(s) · <?=money(array_sum(array_column($credits, 'amount')))?></div></div></div>
  <div class="col-6 col-xl"><div class="cardx fin-kpi tone-success"><div class="metric-label">Reconnues automatiquement</div><div class="metric-value"><?=$stats['matched']?></div><div class="metric-sub"><?=money($auto)?> prêts à encaisser</div></div></div>
  <div class="col-6 col-xl"><div class="cardx fin-kpi tone-warning"><div class="metric-label">À vérifier</div><div class="metric-value"><?=$stats['review'] + $stats['unmatched']?></div><div class="metric-sub"><?=$stats['reconcile']?> à rapprocher · <?=$stats['debit']?> débit(s)</div></div></div>
  <div class="col-6 col-xl"><div class="cardx fin-kpi tone-secondary"><div class="metric-label">Déjà traitées / exclues</div><div class="metric-value"><?=$stats['done'] + $stats['skip']?></div><div class="metric-sub"><?=$stats['done']?> déjà importée(s) · <?=$stats['skip']?> bloquée(s)</div></div></div>
</div>

<?php if (!empty($m['ok'])): ?>
<form id="camtForm" class="cardx p-0 overflow-hidden" novalidate>
  <div class="p-3 border-bottom bg-light-subtle">
    <div class="row g-3 align-items-end">
      <div class="col-md-3"><label class="form-label">Compte bancaire <span class="text-danger">*</span></label>
        <select name="account_id" class="form-select" required id="camtAccount">
          <option value="">— Choisir —</option>
          <?php foreach ($accounts as $a): ?><option value="<?=(int) $a['id']?>" <?=$accountId === (int) $a['id'] ? 'selected' : ''?>><?=h($a['label'].' · '.$a['currency'])?><?=(int) ($m['detected_account_id'] ?? 0) === (int) $a['id'] ? ' ✓ IBAN' : ''?></option><?php endforeach; ?>
        </select>
        <div class="form-text"><?=!empty($st0['iban']) ? 'IBAN du relevé : '.h(trim(chunk_split($st0['iban'], 4, ' '))) : ''?></div></div>
      <div class="col-md-3"><label class="form-label">Mode de règlement <span class="text-danger">*</span></label>
        <select name="mode_id" class="form-select" required><option value="">— Choisir —</option><?php foreach ($modes as $md): ?><option value="<?=(int) $md['id']?>" <?=$defaultMode === (int) $md['id'] ? 'selected' : ''?>><?=h($md['label'])?></option><?php endforeach; ?></select></div>
      <div class="col-md-3"><label class="form-label">N° de relevé (rapprochement)</label>
        <input name="releve" class="form-control" maxlength="50" pattern="[A-Za-z0-9._\-\/ ]{1,50}" placeholder="auto : AAAAMM de la date">
        <div class="invalid-feedback">Lettres, chiffres, . _ - / uniquement.</div></div>
      <div class="col-md-3"><div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" name="reconcile" value="1" id="camtReconcile" checked><label class="form-check-label" for="camtReconcile">Marquer les encaissements comme <b>rapprochés</b></label></div></div>
    </div>
  </div>
  <div class="section-toolbar p-3 flex-wrap gap-2">
    <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="Filtre" id="camtFilter">
      <button type="button" class="btn btn-outline-secondary active" data-f="all">Toutes <span class="badge bg-light text-dark"><?=count($rows)?></span></button>
      <button type="button" class="btn btn-outline-secondary" data-f="pay">À encaisser</button>
      <button type="button" class="btn btn-outline-secondary" data-f="todo">À vérifier</button>
      <button type="button" class="btn btn-outline-secondary" data-f="reconcile">Rapprochements</button>
      <button type="button" class="btn btn-outline-secondary" data-f="closed">Traitées / exclues</button>
    </div>
    <div class="d-flex gap-2">
      <button type="button" class="btn btn-sm btn-outline-secondary" id="camtNoneAll"><i class="bi bi-x-circle"></i> Tout désélectionner</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-tw-export="#camtTable" data-tw-filename="camt054-<?=date('Ymd')?>.csv"><i class="bi bi-download"></i> CSV</button>
    </div>
  </div>
  <div class="table-responsive"><table class="table table-modern align-middle mb-0" id="camtTable">
    <thead><tr><th>#</th><th>Date</th><th>Payeur · référence · communication</th><th class="text-end">Montant</th><th style="min-width:340px;width:42%">Décision & contrôles</th></tr></thead>
    <tbody>
    <?php foreach ($entries as $e): $r = $rowByKey[$e['key']] ?? ['state' => 'error', 'action' => 'none', 'blocking' => 'Non analysée par le Bridge', 'candidates' => [], 'bank_lines' => [], 'checks' => [], 'invoice_id' => 0, 'bank_line_id' => 0];
      $closed = in_array($r['state'], ['done', 'skip', 'error'], true);
      $stateBadge = ['matched' => ['success', 'Reconnue'], 'review' => ['warning', 'À vérifier'], 'unmatched' => ['danger', 'Non trouvée'], 'done' => ['secondary', 'Déjà traitée'], 'skip' => ['dark', 'Exclue'], 'reconcile' => ['info', 'Rapprochement'], 'debit' => ['light', 'Débit'], 'error' => ['danger', 'Erreur']][$r['state']] ?? ['secondary', $r['state']]; ?>
      <tr data-key="<?=h($e['key'])?>" data-state="<?=h($r['state'])?>" data-amount="<?=h($e['amount'])?>" data-dir="<?=h($e['direction'])?>" class="<?=$closed ? 'is-closed' : ''?>">
        <td class="text-muted small"><?=(int) $e['line']?></td>
        <td data-v="<?=h($e['booking_date'])?>" class="text-nowrap"><?=tw_date($e['booking_date'])?></td>
        <td style="max-width:320px"><div class="fw-semibold"><?=h($e['debtor'] ?: '—')?></div><?php if ($e['debtor_iban']): ?><div class="small text-muted"><?=h($e['debtor_iban'])?></div><?php endif; ?>
          <?php if ($e['reference']): ?><div class="small font-monospace text-break"><?=h($e['ref_type'] ? $e['ref_type'].' ' : '')?><?=h($e['reference'])?><?php if ($e['ref_valid'] === false): ?> <span class="badge text-bg-danger" title="Clé de contrôle invalide">clé ✗</span><?php endif; ?></div><?php endif; ?>
          <?php if ($e['message']): ?><div class="small text-muted text-truncate" title="<?=h($e['message'])?>"><?=h($e['message'])?></div><?php endif; ?></td>
        <td class="text-end fw-bold text-nowrap <?=$e['direction'] === 'debit' ? 'text-danger' : 'text-success'?>" data-v="<?=h($e['signed_amount'])?>"><?=$e['direction'] === 'debit' ? '−' : '+'?><?=money($e['amount'], $e['currency'])?></td>
        <td data-v="<?=h($stateBadge[1].($r['blocking'] ? ' — '.$r['blocking'] : ''))?>">
          <?php if ($closed): ?>
            <span class="badge text-bg-<?=$stateBadge[0]?>"><?=h($stateBadge[1])?></span> <span class="small text-muted"><?=h($r['blocking'])?></span>
          <?php else: ?>
            <span class="badge text-bg-<?=$stateBadge[0]?> mb-1"><?=h($stateBadge[1])?></span>
            <div class="d-flex gap-2 flex-wrap">
              <select class="form-select form-select-sm camt-action" style="max-width:150px" aria-label="Action">
                <option value="none" <?=$r['action'] === 'none' ? 'selected' : ''?>>Ne rien faire</option>
                <?php if ($e['direction'] === 'credit'): ?><option value="pay" <?=$r['action'] === 'pay' ? 'selected' : ''?>>Encaisser</option><?php endif; ?>
                <?php if ($r['bank_lines']): ?><option value="reconcile" <?=$r['action'] === 'reconcile' ? 'selected' : ''?>>Rapprocher</option><?php endif; ?>
                <option value="ignore">Mettre de côté</option>
              </select>
              <?php if ($e['direction'] === 'credit'): ?>
              <select class="form-select form-select-sm camt-invoice flex-grow-1" style="min-width:170px" aria-label="Facture">
                <option value="">— Facture —</option>
                <?php if ($r['candidates']): ?><optgroup label="Propositions">
                  <?php foreach ($r['candidates'] as $c): ?><option value="<?=(int) $c['invoice_id']?>" data-remaining="<?=h($c['remaining'])?>" <?=(int) $r['invoice_id'] === (int) $c['invoice_id'] ? 'selected' : ''?>><?=h($c['ref'].' · '.$c['thirdparty'].' · reste '.money($c['remaining'], '').' · '.$c['score'].'%')?></option><?php endforeach; ?>
                </optgroup><?php endif; ?>
                <optgroup label="Toutes les factures ouvertes" class="camt-all-invoices"></optgroup>
              </select>
              <?php endif; ?>
              <?php if ($r['bank_lines']): ?>
              <select class="form-select form-select-sm camt-bankline flex-grow-1" style="min-width:170px" aria-label="Écriture bancaire">
                <?php foreach ($r['bank_lines'] as $bl): ?><option value="<?=(int) $bl['id']?>" <?=(int) $r['bank_line_id'] === (int) $bl['id'] ? 'selected' : ''?>>#<?=(int) $bl['id']?> · <?=tw_date($bl['date'])?> · <?=h(mb_strimwidth((string) $bl['label'], 0, 30, '…'))?><?=$bl['invoices'] ? ' · '.h(implode(', ', array_column($bl['invoices'], 'ref'))) : ''?></option><?php endforeach; ?>
              </select>
              <?php endif; ?>
            </div>
            <div class="camt-row-msg small mt-1"></div>
          <?php endif; ?>
          <div class="small">
          <?php if (!$closed && $r['blocking']): ?><div class="text-danger"><?=h($r['blocking'])?></div><?php endif; ?>
          <?php foreach ($r['checks'] as $c): ?><div class="text-warning-emphasis"><i class="bi bi-exclamation-circle"></i> <?=h($c)?></div><?php endforeach; ?>
          <?php if (!empty($r['candidates'][0]['reasons']) && !$closed): ?><div class="text-muted camt-reasons"><i class="bi bi-lightbulb"></i> <?=h(implode(' · ', $r['candidates'][0]['reasons']))?></div><?php endif; ?>
          <?php if (!empty($r['paid_invoice'])): ?><a href="object.php?type=invoice&id=<?=(int) $r['paid_invoice']['id']?>">Voir <?=h($r['paid_invoice']['ref'])?></a><?php endif; ?>
          </div>
          <div class="camt-result"></div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="camt-footer p-3 border-top d-flex flex-wrap gap-3 align-items-center justify-content-between">
    <div id="camtSummary" class="small"></div>
    <div class="d-flex gap-2">
      <a class="btn btn-light" href="bank-import.php">Autre fichier</a>
      <button type="submit" class="btn btn-success btn-lg" id="camtApply"><i class="bi bi-check2-all"></i> Valider la sélection</button>
    </div>
  </div>
</form>
<script type="application/json" id="camtData"><?=json_encode(['import' => $importId, 'open' => $m['open_invoices'] ?? [], 'results' => $imp['results']['results'] ?? null, 'tracking' => !empty($m['tracking_ok'])], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)?></script>
<?php else: ?>
  <a class="btn btn-primary" href="<?=h(tw_qs([]))?>"><i class="bi bi-arrow-clockwise"></i> Réessayer</a> <a class="btn btn-light" href="bank-import.php">Autre fichier</a>
<?php endif;

layout_end(<<<'JS'
(() => {
  const form = document.getElementById('camtForm'); if (!form) return;
  const data = JSON.parse(document.getElementById('camtData').textContent);
  const rows = [...form.querySelectorAll('tbody tr[data-key]')];
  const openById = new Map(data.open.map(o => [String(o.id), o]));
  // Liste complète des factures ouvertes dans chaque sélecteur (choix manuel)
  const allOpts = data.open.map(o => `<option value="${o.id}" data-remaining="${o.remaining}">${TW.esc(o.ref)} · ${TW.esc(o.thirdparty || '')} · reste ${TW.money(o.remaining, '')}</option>`).join('');
  form.querySelectorAll('optgroup.camt-all-invoices').forEach(g => { g.innerHTML = allOpts; });

  // Changement de compte : recalcul des propositions (écritures existantes, devise, IBAN)
  document.getElementById('camtAccount').addEventListener('change', e => { if (e.target.value) { const u = new URL(location.href); u.searchParams.set('account', e.target.value); location.href = u; } });

  const fmt = v => TW.money(v);
  function validate() {
    const perInvoice = {}, perLine = {}; let nPay = 0, nRec = 0, nIgn = 0, sum = 0, errors = 0;
    rows.forEach(tr => {
      const act = tr.querySelector('.camt-action'); if (!act || tr.classList.contains('is-closed')) { tr.classList.remove('is-selected'); return; }
      const inv = tr.querySelector('.camt-invoice'), bl = tr.querySelector('.camt-bankline'), msg = tr.querySelector('.camt-row-msg');
      const amount = Number(tr.dataset.amount); let err = '', info = '';
      if (inv) inv.classList.toggle('d-none', act.value !== 'pay');
      if (bl) bl.classList.toggle('d-none', act.value !== 'reconcile');
      [inv, bl, act].forEach(x => x && x.classList.remove('is-invalid'));
      if (act.value === 'pay') {
        if (!inv || !inv.value) { err = 'Choisissez la facture à encaisser.'; inv && inv.classList.add('is-invalid'); }
        else {
          const o = openById.get(inv.value); const rem = o ? Number(o.remaining) : Number(inv.selectedOptions[0]?.dataset.remaining || 0);
          const used = perInvoice[inv.value] || 0; const left = Math.round((rem - used) * 100) / 100;
          if (amount - left > 0.01) { err = left <= 0.004 ? 'Facture déjà soldée par une autre ligne.' : `Montant supérieur au reste dû (${fmt(left)}).`; inv.classList.add('is-invalid'); }
          else { perInvoice[inv.value] = used + amount; info = amount < left - 0.004 ? `Paiement partiel : il restera ${fmt(left - amount)}.` : 'La facture sera soldée.'; }
        }
        if (!err) { nPay++; sum += amount; }
      } else if (act.value === 'reconcile') {
        if (!bl || !bl.value) err = 'Aucune écriture à rapprocher.';
        else if (perLine[bl.value]) { err = 'Écriture déjà utilisée par une autre ligne.'; bl.classList.add('is-invalid'); }
        else { perLine[bl.value] = 1; nRec++; }
      } else if (act.value === 'ignore') { nIgn++; info = 'Ne sera plus proposée lors des prochains imports.'; }
      if (err) { errors++; act.classList.add('is-invalid'); }
      msg.className = 'camt-row-msg small mt-1 ' + (err ? 'text-danger' : 'text-muted');
      msg.textContent = err || info;
      tr.classList.toggle('is-selected', act.value !== 'none' && !err);
      tr.classList.toggle('has-error', !!err);
      tr.dataset.act = act.value;
    });
    const parts = [];
    if (nPay) parts.push(`<b>${nPay}</b> encaissement(s) · <b>${fmt(sum)}</b>`);
    if (nRec) parts.push(`<b>${nRec}</b> rapprochement(s)`);
    if (nIgn) parts.push(`<b>${nIgn}</b> mise(s) de côté`);
    document.getElementById('camtSummary').innerHTML = (parts.join(' · ') || 'Aucune ligne sélectionnée.') + (errors ? ` <span class="text-danger ms-2"><i class="bi bi-exclamation-triangle"></i> ${errors} ligne(s) à corriger</span>` : '');
    const btn = document.getElementById('camtApply');
    btn.disabled = errors > 0 || (nPay + nRec + nIgn) === 0 || !data.tracking;
    return { nPay, nRec, nIgn, sum, errors };
  }
  form.addEventListener('change', e => { if (e.target.matches('.camt-action,.camt-invoice,.camt-bankline')) { if (e.target.matches('.camt-invoice') && e.target.value) { const a = e.target.closest('tr').querySelector('.camt-action'); if (a.value === 'none') a.value = 'pay'; } validate(); } });
  document.getElementById('camtNoneAll').addEventListener('click', () => { rows.forEach(tr => { const a = tr.querySelector('.camt-action'); if (a) a.value = 'none'; }); validate(); });

  // Filtres
  document.getElementById('camtFilter').addEventListener('click', e => {
    const b = e.target.closest('[data-f]'); if (!b) return;
    document.querySelectorAll('#camtFilter .btn').forEach(x => x.classList.toggle('active', x === b));
    const f = b.dataset.f;
    rows.forEach(tr => {
      const st = tr.dataset.state, act = tr.dataset.act || 'none';
      const show = f === 'all' || (f === 'pay' && act === 'pay') || (f === 'todo' && ['review', 'unmatched', 'debit'].includes(st)) || (f === 'reconcile' && (act === 'reconcile' || st === 'reconcile')) || (f === 'closed' && ['done', 'skip', 'error'].includes(st));
      tr.classList.toggle('d-none', !show);
    });
  });

  function showResults(results) {
    const byKey = new Map(results.map(r => [r.key, r]));
    rows.forEach(tr => {
      const r = byKey.get(tr.dataset.key); if (!r) return;
      const cell = tr.querySelector('.camt-result');
      cell.innerHTML = `<div class="mt-1 fw-semibold ${r.ok ? 'text-success' : 'text-danger'}"><i class="bi bi-${r.ok ? 'check-circle-fill' : 'x-circle-fill'}"></i> ${TW.esc(r.message)}</div>` + (r.invoice_id ? `<a class="small" href="object.php?type=invoice&id=${r.invoice_id}">Ouvrir ${TW.esc(r.invoice_ref || '')}</a>` : '');
      if (r.ok) { tr.classList.add('is-closed'); tr.dataset.state = 'done'; tr.querySelectorAll('select').forEach(s => s.disabled = true); }
    });
  }
  if (data.results) { showResults(data.results); }

  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (!form.checkValidity()) { form.classList.add('was-validated'); TW.toast('Complétez le compte bancaire et le mode de règlement.', false); form.querySelector(':invalid')?.focus(); return; }
    const s = validate(); if (s.errors) { TW.toast('Corrigez les lignes signalées en rouge.', false); return; }
    const acc = form.account_id.selectedOptions[0].textContent.trim();
    const ok = await TW.confirm(`Compte : ${acc}\n${s.nPay} encaissement(s) pour ${fmt(s.sum)}, ${s.nRec} rapprochement(s), ${s.nIgn} mise(s) de côté.\n\nLes paiements seront créés dans Dolibarr. Continuer ?`, { title: 'Valider l’import bancaire', confirmText: 'Valider et enregistrer' });
    if (!ok) return;
    const decisions = rows.filter(tr => tr.dataset.act && tr.dataset.act !== 'none' && !tr.classList.contains('is-closed')).map(tr => ({
      key: tr.dataset.key, action: tr.dataset.act,
      invoice_id: tr.dataset.act === 'pay' ? Number(tr.querySelector('.camt-invoice').value) : 0,
      bank_line_id: tr.dataset.act === 'reconcile' ? Number(tr.querySelector('.camt-bankline').value) : 0,
    }));
    const btn = document.getElementById('camtApply');
    const j = await TW.busy(btn, () => TW.api('camt_apply', { import: data.import, account_id: form.account_id.value, mode_id: form.mode_id.value, reconcile: form.reconcile.checked ? 1 : 0, releve: form.releve.value.trim(), decisions: JSON.stringify(decisions) }, true, 'api/camt.php'));
    if (j.results) showResults(j.results);
    if (j.field && form[j.field]) form[j.field].classList.add('is-invalid');
    TW.toast(j.message || j.error || 'Terminé', j.ok ? true : false);
    if (j.results) { validate(); document.querySelector('.tw-steps li:last-child')?.classList.add('done', 'current'); const nb = document.createElement('div'); nb.className = 'alert ' + (j.ok ? 'alert-success' : 'alert-warning') + ' m-3'; nb.innerHTML = `<i class="bi bi-${j.ok ? 'check2-circle' : 'exclamation-triangle'}"></i> ${TW.esc(j.message || j.error || '')} — <a href="reconciliation.php?account_id=${form.account_id.value}">Voir le rapprochement</a> · <a href="bank-import.php">Importer un autre fichier</a>`; form.prepend(nb); nb.scrollIntoView({ behavior: 'smooth' }); }
  });
  validate();
})();
JS);
