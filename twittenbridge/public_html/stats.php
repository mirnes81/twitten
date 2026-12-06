<?php
require_once __DIR__.'/app.php';
$year=(int)tw_get('year',date('Y')); if($year<2000||$year>2100) $year=(int)date('Y');
$j=tw_bridge('stats_overview',['year'=>$year]);
$k=$j['kpis']??[]; $prev=$j['previous_year']??($year-1);
layout_start('Statistiques '.$year,['subtitle'=>'Ventes, clients, produits et conversion des devis — comparaison avec '.$prev,'charts'=>true]);
function tw_stat($label,$value,$sub='',$icon='bar-chart'){ echo '<div class="col-6 col-xl-3"><div class="cardx fin-kpi"><div class="d-flex justify-content-between"><div class="metric-label">'.h($label).'</div><i class="bi bi-'.h($icon).'"></i></div><div class="metric-value">'.$value.'</div><div class="metric-sub">'.$sub.'</div></div></div>'; }
$growth=$k['ytd_growth_pct']??null;
?>
<div class="cardx p-3 mb-3 d-flex flex-wrap gap-2 align-items-center">
  <span class="text-muted me-2"><i class="bi bi-calendar3"></i> Exercice</span>
  <?php foreach(($j['years']??[$year]) as $y): ?><a class="btn btn-sm <?=$y==$year?'btn-primary':'btn-outline-secondary'?>" href="?year=<?=(int)$y?>"><?=(int)$y?></a><?php endforeach; ?>
  <a class="btn btn-sm btn-outline-dark ms-auto" href="finance.php?p=custom&date_from=<?=$year?>-01-01&date_to=<?=$year?>-12-31"><i class="bi bi-bank"></i> Vue finance de l’exercice</a>
</div>
<?=tw_warnings($j)?>
<?php if(!empty($j['ok'])): ?>
<div class="row g-3 mb-3">
  <?php tw_stat('CA HT '.$year,money($k['revenue_ht']??0),'N-1 complet : '.money($k['revenue_prev_ht']??0),'currency-exchange'); ?>
  <?php tw_stat('Cumul à date',money($k['ytd']??0),($growth===null?'—':'<span class="'.($growth>=0?'text-success':'text-danger').'">'.tw_pct($growth,true).'</span>').' vs '.money($k['ytd_prev']??0).' en '.$prev,'calendar-check'); ?>
  <?php tw_stat('Panier moyen HT',money($k['avg_invoice_ht']??0),($k['invoice_count']??0).' factures émises','basket'); ?>
  <?php tw_stat('Clients actifs',h($k['active_customers']??0),'CA moyen : '.money($k['revenue_per_customer']??0).' · '.h($k['new_customers']??0).' nouveaux','people'); ?>
  <?php tw_stat('Taux de signature',tw_pct($k['conversion_pct']??null),'Signés / (signés + refusés)','hand-thumbs-up'); ?>
  <?php tw_stat('Taux de transformation',tw_pct($k['win_rate_sent_pct']??null),'Signés / devis envoyés','funnel'); ?>
  <?php tw_stat('Pipeline ouvert',money($k['pipeline_open_ht']??0),'Devis validés en attente (HT)','hourglass'); ?>
  <?php tw_stat('Dépendance 1er client',tw_pct($k['top_client_share_pct']??null),(($k['top_client_share_pct']??0)>30?'<span class="text-danger">Concentration élevée</span>':'Part du CA'),'pie-chart'); ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-8"><div class="cardx p-4 h-100"><h4>Chiffre d’affaires mensuel HT</h4><small class="text-muted"><?=$year?> comparé à <?=$prev?></small><div class="chart-box mt-3"><canvas id="chartRevenue"></canvas></div></div></div>
  <div class="col-xl-4"><div class="cardx p-4 h-100"><h4>Entonnoir devis <?=$year?></h4>
    <?php $fmax=max(array_merge([1],array_column($j['funnel']??[],'amount'))); $colors=[0=>'secondary',1=>'primary',2=>'success',3=>'danger',4=>'info']; foreach($j['funnel']??[] as $f): ?>
      <a class="d-block text-decoration-none text-reset mb-3" href="propals.php?status=<?=['draft','open','signed','refused','billed'][$f['status']]?>&date_from=<?=$year?>-01-01&date_to=<?=$year?>-12-31"><div class="d-flex justify-content-between small"><span><span class="dot dot-<?=$colors[$f['status']]?>"></span> <?=h($f['label'])?> <span class="text-muted">(<?=(int)$f['count']?>)</span></span><strong><?=money($f['amount'])?></strong></div><div class="progress mt-1" style="height:8px"><div class="progress-bar bg-<?=$colors[$f['status']]?>" style="width:<?=max(2,round($f['amount']/$fmax*100))?>%"></div></div></a>
    <?php endforeach; ?>
    <div class="chart-box-sm mt-3"><canvas id="chartPropals"></canvas></div>
  </div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-7"><div class="cardx p-0 overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0">Top clients <?=$year?></h4><button class="btn btn-sm btn-outline-secondary" data-tw-export="#tblClients" data-tw-filename="top-clients-<?=$year?>.csv"><i class="bi bi-download"></i> CSV</button></div>
    <div class="table-responsive"><table class="table table-sm table-modern mb-0" id="tblClients"><thead><tr><th>#</th><th>Client</th><th class="text-end">Factures</th><th class="text-end">CA HT <?=$year?></th><th class="text-end">CA HT <?=$prev?></th><th class="text-end">Évol.</th><th class="text-end">Part</th></tr></thead><tbody>
    <?php $tot=max(1,(float)($k['revenue_ht']??0)); foreach($j['top_clients']??[] as $i=>$c): $ev=$c['prev_amount']!=0?($c['amount']-$c['prev_amount'])/abs($c['prev_amount'])*100:null; ?>
      <tr><td class="text-muted"><?=$i+1?></td><td><a href="object.php?type=client&id=<?=(int)$c['socid']?>"><?=h($c['thirdparty']?:'—')?></a></td><td class="text-end"><?=(int)$c['n']?></td><td class="text-end fw-bold" data-v="<?=h($c['amount'])?>"><?=money($c['amount'],'')?></td><td class="text-end text-muted" data-v="<?=h($c['prev_amount'])?>"><?=money($c['prev_amount'],'')?></td><td class="text-end <?=$ev===null?'':($ev>=0?'text-success':'text-danger')?>"><?=$ev===null?'<span class="badge text-bg-info">Nouveau</span>':tw_pct($ev,true)?></td><td class="text-end"><?=round($c['amount']/$tot*100,1)?> %</td></tr>
    <?php endforeach; if(empty($j['top_clients'])): ?><tr class="no-export"><td colspan="7" class="text-center text-muted py-4">Aucune facture sur l’exercice.</td></tr><?php endif; ?>
    </tbody></table></div></div></div>
  <div class="col-xl-5"><div class="cardx p-0 overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0">Top produits & services</h4><button class="btn btn-sm btn-outline-secondary" data-tw-export="#tblProducts" data-tw-filename="top-produits-<?=$year?>.csv"><i class="bi bi-download"></i> CSV</button></div>
    <div class="px-3 pb-2 small text-muted">Produits <?=money($j['mix']['products']??0)?> · Services <?=money($j['mix']['services']??0)?></div>
    <div class="table-responsive"><table class="table table-sm table-modern mb-0" id="tblProducts"><thead><tr><th>Article</th><th class="text-end">Qté</th><th class="text-end">CA HT</th></tr></thead><tbody>
    <?php foreach($j['top_products']??[] as $p): ?><tr><td><div class="fw-semibold"><?=h($p['ref']?:'')?></div><div class="small text-muted text-truncate" style="max-width:280px"><?=h($p['label'])?></div></td><td class="text-end" data-v="<?=h($p['qty'])?>"><?=h(rtrim(rtrim(number_format($p['qty'],2,'.',"'"),'0'),'.'))?></td><td class="text-end fw-bold" data-v="<?=h($p['amount'])?>"><?=money($p['amount'],'')?></td></tr><?php endforeach; ?>
    <?php if(empty($j['top_products'])): ?><tr class="no-export"><td colspan="3" class="text-center text-muted py-4">Aucune donnée.</td></tr><?php endif; ?>
    </tbody></table></div></div></div>
</div>

<div class="cardx p-4"><div class="section-title mb-2"><h4 class="mb-0">Données mensuelles</h4><button class="btn btn-sm btn-outline-secondary" data-tw-export="#tblMonthly" data-tw-filename="stats-mensuelles-<?=$year?>.csv"><i class="bi bi-download"></i> CSV</button></div>
<div class="table-responsive"><table class="table table-sm text-end mb-0" id="tblMonthly"><thead><tr><th class="text-start">Mois</th><th>CA HT <?=$year?></th><th>CA HT <?=$prev?></th><th>Écart</th><th>Factures</th><th>Devis créés</th><th>Devis signés</th><th>Nouveaux clients</th></tr></thead><tbody>
<?php $mn=['Janv.','Févr.','Mars','Avr.','Mai','Juin','Juil.','Août','Sept.','Oct.','Nov.','Déc.']; $cur=$j['monthly']['current']??[]; $old=$j['monthly']['previous']??[];
for($i=0;$i<12;$i++): $a=$cur['amounts'][$i]??0; $b=$old['amounts'][$i]??0; ?>
<tr><td class="text-start"><?=$mn[$i]?></td><td data-v="<?=h($a)?>" class="fw-semibold"><?=money($a,'')?></td><td data-v="<?=h($b)?>" class="text-muted"><?=money($b,'')?></td><td data-v="<?=h($a-$b)?>" class="<?=$a-$b>=0?'text-success':'text-danger'?>"><?=($a-$b>0?'+':'').money($a-$b,'')?></td><td><?=(int)($cur['counts'][$i]??0)?></td><td><?=(int)($j['propal_monthly']['created'][$i]??0)?></td><td><?=(int)($j['propal_monthly']['won'][$i]??0)?></td><td><?=(int)($j['new_customers_monthly'][$i]??0)?></td></tr>
<?php endfor; ?>
</tbody></table></div></div>
<?php endif;
layout_end("
const months=['Jan','Fév','Mar','Avr','Mai','Juin','Juil','Août','Sep','Oct','Nov','Déc'];
TW.chart('chartRevenue',{type:'bar',data:{labels:months,datasets:[
  {label:'".$year."',data:".json_encode($j['monthly']['current']['amounts']??[]).",backgroundColor:'#3156e8',borderRadius:6},
  {label:'".$prev."',data:".json_encode($j['monthly']['previous']['amounts']??[]).",backgroundColor:'#c7d2fe',borderRadius:6}]},
  options:{maintainAspectRatio:false,plugins:{legend:{position:'bottom'},tooltip:{callbacks:{label:c=>c.dataset.label+' : '+TW.money(c.parsed.y)}}},scales:{y:{ticks:{callback:TW.moneyTick}}}}});
TW.chart('chartPropals',{type:'line',data:{labels:months,datasets:[
  {label:'Créés',data:".json_encode($j['propal_monthly']['created']??[]).",borderColor:'#3156e8',tension:.3},
  {label:'Signés',data:".json_encode($j['propal_monthly']['won']??[]).",borderColor:'#16a34a',tension:.3}]},
  options:{maintainAspectRatio:false,plugins:{legend:{position:'bottom',labels:{boxWidth:10}}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});
");
