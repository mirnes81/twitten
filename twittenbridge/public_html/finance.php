<?php
require_once __DIR__.'/app.php';
$presets=tw_period_presets();
$preset=tw_get('p','year'); if(!isset($presets[$preset]) && $preset!=='custom') $preset='year';
$from=tw_date_get('date_from',$presets[$preset][1]??date('Y-01-01'));
$to=tw_date_get('date_to',$presets[$preset][2]??date('Y-m-d'));
if($preset!=='custom' && !isset($_GET['date_from'])){ $from=$presets[$preset][1]; $to=$presets[$preset][2]; }
$j=tw_bridge('finance_overview',['date_from'=>$from,'date_to'=>$to]);
$k=$j['kpis']??[]; $per=$j['period']??['from'=>$from,'to'=>$to];
$periodLabel=tw_date($per['from']).' → '.tw_date($per['to']);
layout_start('Finance & trésorerie',['subtitle'=>'Créances, encaissements, fournisseurs, TVA et banques — période '.$periodLabel,'charts'=>true]);

function tw_kpi($label,$value,$icon,$sub='',$tone='primary',$href=''){
  $tag=$href?'a href="'.h($href).'"':'div';
  echo '<div class="col-6 col-xl"><'.$tag.' class="cardx fin-kpi tone-'.h($tone).' text-decoration-none"><div class="d-flex justify-content-between align-items-start"><div class="metric-label">'.h($label).'</div><i class="bi bi-'.h($icon).'"></i></div><div class="metric-value">'.$value.'</div><div class="metric-sub">'.$sub.'</div></'.($href?'a':'div').'></div>';
}
?>
<form class="cardx p-3 mb-3 period-bar" method="get" id="periodForm">
  <div class="d-flex flex-wrap gap-2 align-items-center">
    <div class="btn-group flex-wrap" role="group" aria-label="Période">
      <?php foreach($presets as $key=>$pr): ?><a class="btn btn-sm <?=$preset===$key?'btn-primary':'btn-outline-secondary'?>" href="?p=<?=h($key)?>"><?=h($pr[0])?></a><?php endforeach; ?>
    </div>
    <div class="d-flex gap-2 align-items-center ms-xl-auto">
      <input type="hidden" name="p" value="custom">
      <input type="date" name="date_from" class="form-control form-control-sm" value="<?=h($per['from'])?>" required aria-label="Du">
      <span class="text-muted">→</span>
      <input type="date" name="date_to" class="form-control form-control-sm" value="<?=h($per['to'])?>" required aria-label="Au">
      <button class="btn btn-sm btn-dark" type="submit"><i class="bi bi-funnel"></i> Appliquer</button>
    </div>
  </div>
</form>
<?=tw_warnings($j)?>
<?php if(!empty($j['ok'])): ?>

<div class="section-label">Situation à date</div>
<div class="row g-3 mb-3">
  <?php tw_kpi('Trésorerie',money($k['cash']??0),'bank2',count($j['banks']??[]).' compte(s) bancaire(s)','primary','#tab-bank'); ?>
  <?php tw_kpi('À encaisser',money($k['receivable']??0),'hourglass-split',($k['receivable_count']??0).' facture(s) ouverte(s)','info','invoices.php?status=open'); ?>
  <?php tw_kpi('En retard',money($k['overdue']??0),'exclamation-triangle',($k['overdue_count']??0).' facture(s) échue(s)',($k['overdue']??0)>0?'danger':'success','invoices.php?status=late&sort=due_asc'); ?>
  <?php tw_kpi('À payer fournisseurs',money($k['payable']??0),'truck','dont '.money($k['payable_due_7d']??0).' sous 7 j',($k['payable_overdue']??0)>0?'warning':'secondary','supplier-invoices.php?status=open&sort=due_asc'); ?>
  <?php tw_kpi('Position nette',money($k['net_position']??0),'scales','Trésorerie + créances − dettes',($k['net_position']??0)>=0?'success':'danger'); ?>
</div>

<div class="section-label">Activité de la période</div>
<div class="row g-3 mb-4">
  <?php $g=$k['growth_pct']??null; tw_kpi('CA facturé HT',money($k['invoiced_ht']??0),'receipt',($g===null?'N-1 : —':'<span class="'.($g>=0?'text-success':'text-danger').'">'.tw_pct($g,true).'</span> vs N-1 ('.money($k['previous_ht']??0).')'),'primary','invoices.php?date_from='.$per['from'].'&date_to='.$per['to']); ?>
  <?php tw_kpi('Encaissé',money($k['collected']??0),'cash-coin','Paiements clients reçus','success','#tab-receivables'); ?>
  <?php tw_kpi('Achats HT',money($k['purchases_ht']??0),'cart','Payé : '.money($k['supplier_paid']??0),'secondary','supplier-invoices.php?date_from='.$per['from'].'&date_to='.$per['to']); ?>
  <?php tw_kpi('Marge brute HT',money($k['gross_margin_ht']??0),'graph-up','Taux : '.tw_pct($k['margin_pct']??null),($k['gross_margin_ht']??0)>=0?'success':'danger'); ?>
  <?php tw_kpi('Délai d’encaissement',($k['dso_days']??null)!==null?h($k['dso_days']).' j':'—','stopwatch','Moyen constaté : '.(($k['avg_payment_days']??null)!==null?h($k['avg_payment_days']).' j':'—'),'info'); ?>
</div>

<?php if(($k['credit_notes_open']??0)>0): ?><div class="alert alert-info d-flex justify-content-between align-items-center"><span><i class="bi bi-receipt-cutoff"></i> Avoirs validés non imputés : <b><?=money($k['credit_notes_open'])?></b> — à rembourser ou à convertir en réduction dans Dolibarr.</span><a class="btn btn-sm btn-outline-dark" href="invoices.php?status=credit">Voir les avoirs</a></div><?php endif; ?>
<?php if(($k['draft_count']??0)>0): ?><div class="alert alert-secondary d-flex justify-content-between align-items-center"><span><i class="bi bi-pencil-square"></i> <b><?=h($k['draft_count'])?></b> facture(s) en brouillon pour <?=money($k['draft_amount']??0)?> — non comptées dans le CA tant qu’elles ne sont pas validées.</span><a class="btn btn-sm btn-outline-dark" href="invoices.php?status=draft">Voir les brouillons</a></div><?php endif; ?>

<ul class="nav nav-pills propal-tabs mb-3" role="tablist" id="finTabs">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tab-overview" type="button"><i class="bi bi-bar-chart"></i> Vue d’ensemble</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-receivables" type="button"><i class="bi bi-person-exclamation"></i> Créances & relances <span class="badge text-bg-danger"><?=count($j['overdue']??[])?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-suppliers" type="button"><i class="bi bi-truck"></i> Fournisseurs</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-vat" type="button"><i class="bi bi-percent"></i> TVA</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-bank" type="button"><i class="bi bi-bank"></i> Banques & encaissements</button></li>
</ul>

<div class="tab-content">
<!-- ============ VUE D'ENSEMBLE ============ -->
<div class="tab-pane fade show active" id="tab-overview">
  <div class="row g-3">
    <div class="col-xl-8"><div class="cardx p-4 h-100"><div class="section-title mb-3"><div><h4 class="mb-0">Facturé, encaissé, acheté</h4><small class="text-muted">Par mois — HT pour le facturé/acheté, TTC pour l’encaissé</small></div></div><div class="chart-box"><canvas id="chartMonthly" aria-label="Évolution mensuelle"></canvas></div></div></div>
    <div class="col-xl-4"><div class="cardx p-4 h-100"><h4>Encaissements attendus</h4><small class="text-muted d-block mb-3">Reste à payer des factures ouvertes, par échéance</small>
      <?php $maxF=max(array_merge([1],array_map(fn($x)=>abs($x['amount']),$j['forecast']??[]))); foreach($j['forecast']??[] as $f): $late=$f['month']==='retard'; ?>
        <div class="tw-bar-row mb-2"><span class="<?=$late?'text-danger fw-bold':''?>"><?=$late?'Échu':h(date('m.Y',strtotime($f['month'].'-01')))?></span><div class="progress flex-grow-1"><div class="progress-bar <?=$late?'bg-danger':''?>" style="width:<?=max(3,round(abs($f['amount'])/$maxF*100))?>%"></div></div><strong><?=money($f['amount'],'')?></strong></div>
      <?php endforeach; if(empty($j['forecast'])): ?><div class="empty-state">Aucune facture ouverte.</div><?php endif; ?>
    </div></div>
    <div class="col-xl-6"><div class="cardx p-4 h-100"><h4>Balance âgée clients</h4><?php aging_table($j['aging']['customers']??[],'invoices.php?status=late&sort=due_asc'); ?></div></div>
    <div class="col-xl-6"><div class="cardx p-4 h-100"><h4>Top débiteurs</h4>
      <table class="table table-sm align-middle mb-0"><thead><tr><th>Client</th><th class="text-end">Factures</th><th class="text-end">Échu</th><th class="text-end">Reste dû</th></tr></thead><tbody>
      <?php foreach($j['debtors']??[] as $d): ?><tr><td><a href="invoices.php?status=open&socid=<?=(int)$d['socid']?>"><?=h($d['thirdparty']?:'—')?></a></td><td class="text-end"><?=(int)$d['n']?></td><td class="text-end <?=$d['overdue']>0?'text-danger fw-semibold':''?>"><?=money($d['overdue'],'')?></td><td class="text-end fw-bold"><?=money($d['remaining'],'')?></td></tr><?php endforeach; ?>
      <?php if(empty($j['debtors'])): ?><tr><td colspan="4" class="text-center text-muted py-4">Aucune créance ouverte 🎉</td></tr><?php endif; ?>
      </tbody></table></div></div>
  </div>
</div>

<!-- ============ CRÉANCES ============ -->
<div class="tab-pane fade" id="tab-receivables">
  <div class="cardx p-0 overflow-hidden">
    <div class="section-toolbar p-3"><div><h4 class="mb-0">Factures échues à relancer</h4><small class="text-muted">Les plus anciennes en premier — encaisser ou préparer une relance en un clic</small></div>
      <div class="d-flex gap-2"><button class="btn btn-outline-secondary btn-sm" data-tw-export="#tblOverdue" data-tw-filename="factures-echues-<?=date('Ymd')?>.csv"><i class="bi bi-download"></i> CSV</button><a class="btn btn-primary btn-sm" href="invoices.php?status=late&sort=due_asc">Toutes les factures en retard</a></div></div>
    <div class="table-responsive"><table class="table table-hover table-modern mb-0" id="tblOverdue"><thead><tr><th>Facture</th><th>Client</th><th>Échéance</th><th class="text-end">Retard</th><th class="text-end">Reste dû</th><th class="no-export text-end">Actions</th></tr></thead><tbody>
    <?php foreach($j['overdue']??[] as $o): $sev=$o['days_late']>60?'danger':($o['days_late']>30?'warning':'secondary'); ?>
      <tr><td><a class="fw-bold" href="object.php?type=invoice&id=<?=(int)$o['id']?>"><?=h($o['ref'])?></a></td><td><?=h($o['thirdparty'])?><?php if(!empty($o['email'])): ?><div class="small text-muted"><?=h($o['email'])?></div><?php endif; ?></td>
        <td data-v="<?=h($o['due'])?>"><?=tw_date($o['due'])?></td><td class="text-end" data-v="<?=(int)$o['days_late']?>"><span class="badge text-bg-<?=$sev?>"><?=(int)$o['days_late']?> j</span></td><td class="text-end fw-bold" data-v="<?=h($o['remaining'])?>"><?=money($o['remaining'])?></td>
        <td class="text-end text-nowrap"><button class="btn btn-sm btn-success" data-tw-pay="<?=tw_json_attr(['id'=>(int)$o['id'],'ref'=>$o['ref'],'remaining'=>$o['remaining'],'thirdparty'=>$o['thirdparty']])?>"><i class="bi bi-cash-coin"></i> Encaisser</button>
          <button class="btn btn-sm btn-outline-warning" data-tw-action="prepare_reminder" data-tw-params="<?=tw_json_attr(['type'=>'invoice','id'=>(int)$o['id']])?>" data-tw-confirm="Créer une tâche de relance pour <?=h($o['ref'])?> dans l’agenda Dolibarr ?"><i class="bi bi-bell"></i> Relancer</button></td></tr>
    <?php endforeach; if(empty($j['overdue'])): ?><tr class="no-export"><td colspan="6" class="text-center text-muted py-5">Aucune facture en retard. 👏</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
</div>

<!-- ============ FOURNISSEURS ============ -->
<div class="tab-pane fade" id="tab-suppliers">
  <div class="row g-3">
    <div class="col-xl-5"><div class="cardx p-4 h-100"><h4>Balance âgée fournisseurs</h4><?php aging_table($j['aging']['suppliers']??[],'supplier-invoices.php?status=late&sort=due_asc'); ?></div></div>
    <div class="col-xl-7"><div class="cardx p-0 overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0">Prochains paiements fournisseurs</h4><a class="btn btn-sm btn-outline-primary" href="supplier-invoices.php?status=open&sort=due_asc">Tout voir</a></div>
      <div class="table-responsive"><table class="table table-sm table-modern mb-0"><thead><tr><th>Facture</th><th>Fournisseur</th><th>Échéance</th><th class="text-end">Reste à payer</th></tr></thead><tbody>
      <?php foreach($j['supplier_due']??[] as $s): $late=$s['due'] && $s['due']<date('Y-m-d'); ?><tr><td><a target="_blank" rel="noopener" href="<?=h($s['url'])?>"><?=h($s['ref'])?></a><div class="small text-muted"><?=h($s['ref_supplier']??'')?></div></td><td><?=h($s['thirdparty'])?></td><td class="<?=$late?'text-danger fw-semibold':''?>"><?=tw_date($s['due'])?></td><td class="text-end fw-bold"><?=money($s['remaining'])?></td></tr><?php endforeach; ?>
      <?php if(empty($j['supplier_due'])): ?><tr><td colspan="4" class="text-center text-muted py-4">Aucune facture fournisseur ouverte.</td></tr><?php endif; ?>
      </tbody></table></div></div></div>
  </div>
</div>

<!-- ============ TVA ============ -->
<div class="tab-pane fade" id="tab-vat">
  <?php $v=$j['vat']??[]; ?>
  <div class="row g-3 mb-3">
    <?php tw_kpi('TVA due (ventes)',money($v['collected_total']??0),'arrow-up-right','Sur factures clients validées','primary'); ?>
    <?php tw_kpi('Impôt préalable',money($v['deductible_total']??0),'arrow-down-left','Sur factures fournisseurs','secondary'); ?>
    <?php tw_kpi('Solde à payer à l’AFC',money($v['net_due']??0),'building-check',($v['net_due']??0)<0?'Crédit en votre faveur':'Estimation sur la période','warning'); ?>
  </div>
  <div class="alert alert-info small"><i class="bi bi-info-circle"></i> Calcul selon la <b>méthode des contre-prestations convenues</b> (date de facture). Pour un décompte trimestriel, choisissez « Trimestre précédent » ci-dessus. Contrôlez toujours avec le rapport TVA de Dolibarr avant dépôt.</div>
  <div class="row g-3">
    <?php foreach(['collected'=>'TVA sur chiffre d’affaires','deductible'=>'Impôt préalable (achats)'] as $key=>$title): ?>
    <div class="col-lg-6"><div class="cardx p-4 h-100"><div class="section-title mb-2"><h4 class="mb-0"><?=h($title)?></h4><button class="btn btn-sm btn-outline-secondary" data-tw-export="#tblVat<?=$key?>" data-tw-filename="tva-<?=$key?>-<?=h($per['from'])?>-<?=h($per['to'])?>.csv"><i class="bi bi-download"></i> CSV</button></div>
      <table class="table table-sm align-middle mb-0" id="tblVat<?=$key?>"><thead><tr><th>Taux</th><th class="text-end">Base HT</th><th class="text-end">TVA</th></tr></thead><tbody>
      <?php foreach($v[$key]??[] as $r): ?><tr><td data-v="<?=h($r['rate'])?>"><?=h(rtrim(rtrim(number_format($r['rate'],2,'.',''),'0'),'.'))?> %</td><td class="text-end" data-v="<?=h($r['base'])?>"><?=money($r['base'],'')?></td><td class="text-end fw-semibold" data-v="<?=h($r['vat'])?>"><?=money($r['vat'],'')?></td></tr><?php endforeach; ?>
      <?php if(empty($v[$key])): ?><tr class="no-export"><td colspan="3" class="text-center text-muted py-4">Aucune donnée sur la période.</td></tr><?php endif; ?>
      </tbody><tfoot><tr class="fw-bold"><td>Total</td><td class="text-end"><?=money(array_sum(array_column($v[$key]??[],'base')),'')?></td><td class="text-end"><?=money(array_sum(array_column($v[$key]??[],'vat')),'')?></td></tr></tfoot></table></div></div>
    <?php endforeach; ?>
  </div>
</div>

<!-- ============ BANQUES ============ -->
<div class="tab-pane fade" id="tab-bank">
  <div class="row g-3">
    <div class="col-xl-5"><div class="cardx p-4 h-100"><div class="section-title mb-2"><h4 class="mb-0">Comptes bancaires</h4><a class="btn btn-sm btn-primary" href="bank-import.php"><i class="bi bi-cloud-arrow-up"></i> Importer camt.054</a></div>
      <?php foreach($j['banks']??[] as $b): ?><div class="linked-doc"><div><strong><?=h($b['label'])?></strong><div class="small text-muted"><?=h($b['ref'])?><?php if($b['unreconciled']>0): ?> · <a class="text-warning-emphasis" href="reconciliation.php?account_id=<?=(int)$b['id']?>"><?=(int)$b['unreconciled']?> écriture(s) à rapprocher</a><?php else: ?> · <span class="text-success">tout est rapproché</span><?php endif; ?></div></div><div class="text-end text-nowrap"><strong class="<?=$b['balance']<0?'text-danger':''?>"><?=money($b['balance'],$b['currency']?:'CHF')?></strong> <a class="btn btn-sm btn-light ms-1" href="reconciliation.php?account_id=<?=(int)$b['id']?>" title="Rapprochement"><i class="bi bi-check2-square"></i></a><a class="btn btn-sm btn-light" target="_blank" rel="noopener" href="<?=h($b['url'])?>" title="Ouvrir dans Dolibarr"><i class="bi bi-box-arrow-up-right"></i></a></div></div><?php endforeach; ?>
      <?php if(empty($j['banks'])): ?><div class="empty-state">Aucun compte bancaire actif (module Banque Dolibarr).</div><?php endif; ?>
    </div></div>
    <div class="col-xl-7"><div class="cardx p-0 overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0">Derniers encaissements</h4><button class="btn btn-sm btn-outline-secondary" data-tw-export="#tblPayments" data-tw-filename="encaissements-<?=date('Ymd')?>.csv"><i class="bi bi-download"></i> CSV</button></div>
      <div class="table-responsive"><table class="table table-sm table-modern mb-0" id="tblPayments"><thead><tr><th>Date</th><th>Facture</th><th>Client</th><th>Mode</th><th class="text-end">Montant</th></tr></thead><tbody>
      <?php foreach($j['payments']??[] as $p): ?><tr><td data-v="<?=h(substr($p['datep'],0,10))?>"><?=tw_date($p['datep'])?></td><td><a href="object.php?type=invoice&id=<?=(int)$p['invoice_id']?>"><?=h($p['invoice_ref'])?></a></td><td><?=h($p['thirdparty'])?></td><td><?=h($p['mode']??'')?><?php if(!empty($p['num'])): ?><div class="small text-muted"><?=h($p['num'])?></div><?php endif; ?></td><td class="text-end fw-semibold text-success" data-v="<?=h($p['amount'])?>"><?=money($p['amount'])?></td></tr><?php endforeach; ?>
      <?php if(empty($j['payments'])): ?><tr class="no-export"><td colspan="5" class="text-center text-muted py-4">Aucun encaissement enregistré.</td></tr><?php endif; ?>
      </tbody></table></div></div></div>
  </div>
</div>
</div>

<?php endif;

function aging_table($rows,$link){
  if(!$rows){ echo '<div class="empty-state">Aucune donnée.</div>'; return; }
  $total=array_sum(array_column($rows,'amount')) ?: 1;
  $tones=['not_due'=>'success','d30'=>'info','d60'=>'warning','d90'=>'orange','d90p'=>'danger'];
  echo '<div class="aging-bar mb-3">'; foreach($rows as $r){ if($r['amount']<=0) continue; echo '<div class="seg seg-'.h($tones[$r['key']]??'secondary').'" style="width:'.max(2,round($r['amount']/$total*100,1)).'%" title="'.h($r['label'].' : '.money($r['amount'])).'"></div>'; } echo '</div>';
  echo '<table class="table table-sm align-middle mb-0"><tbody>';
  foreach($rows as $r) echo '<tr><td><span class="dot dot-'.h($tones[$r['key']]??'secondary').'"></span> '.h($r['label']).'</td><td class="text-end text-muted">'.(int)$r['count'].' fact.</td><td class="text-end fw-semibold">'.money($r['amount']).'</td><td class="text-end text-muted small">'.round($r['amount']/$total*100).' %</td></tr>';
  echo '</tbody><tfoot><tr class="fw-bold"><td>Total</td><td class="text-end">'.array_sum(array_column($rows,'count')).'</td><td class="text-end">'.money(array_sum(array_column($rows,'amount'))).'</td><td class="text-end"><a class="small" href="'.h($link).'">Détail →</a></td></tr></tfoot></table>';
}

$m=$j['monthly']??['months'=>[],'invoiced_ht'=>[],'collected'=>[],'purchases_ht'=>[]];
$labels=array_map(fn($x)=>date('m.y',strtotime($x.'-01')),$m['months']??[]);
layout_end("
document.addEventListener('DOMContentLoaded',()=>{
  // Onglet mémorisé dans l'URL (#tab-...)
  const tabBtn=h=>document.querySelector('#finTabs [data-bs-target=\"'+h+'\"]');
  if(location.hash && tabBtn(location.hash)) bootstrap.Tab.getOrCreateInstance(tabBtn(location.hash)).show();
  document.querySelectorAll('#finTabs [data-bs-toggle=pill]').forEach(b=>b.addEventListener('shown.bs.tab',e=>history.replaceState(null,'',e.target.dataset.bsTarget)));
  document.querySelectorAll('a.fin-kpi[href^=\"#tab-\"]').forEach(a=>a.addEventListener('click',e=>{e.preventDefault();const b=tabBtn(a.getAttribute('href'));b&&bootstrap.Tab.getOrCreateInstance(b).show();b&&b.scrollIntoView({behavior:'smooth',block:'center'});}));
  TW.chart('chartMonthly',{data:{labels:".json_encode($labels).",datasets:[
    {type:'bar',label:'Facturé HT',data:".json_encode($m['invoiced_ht']??[]).",backgroundColor:'#3156e8',borderRadius:6,order:2},
    {type:'bar',label:'Achats HT',data:".json_encode($m['purchases_ht']??[]).",backgroundColor:'#c7cede',borderRadius:6,order:3},
    {type:'line',label:'Encaissé TTC',data:".json_encode($m['collected']??[]).",borderColor:'#16a34a',backgroundColor:'#16a34a',tension:.3,pointRadius:3,order:1}]},
    options:{maintainAspectRatio:false,interaction:{mode:'index',intersect:false},plugins:{legend:{position:'bottom'},tooltip:{callbacks:{label:c=>c.dataset.label+' : '+TW.money(c.parsed.y)}}},scales:{y:{ticks:{callback:TW.moneyTick}}}}});
});");
