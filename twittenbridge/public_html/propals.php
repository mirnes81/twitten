<?php
require_once __DIR__.'/app.php';
$status=tw_get('status','all'); $q=tw_get('q'); $sort=tw_get('sort',$status==='expired'?'validity_asc':'date_desc');
$from=tw_date_get('date_from'); $to=tw_date_get('date_to'); $socid=(int)tw_get('socid',0);
$page=max(1,(int)tw_get('page',1)); $limit=in_array((int)tw_get('limit',50),[25,50,100,200],true)?(int)tw_get('limit',50):50;
$j=tw_bridge('propal_list',['status'=>$status,'q'=>$q,'sort'=>$sort,'date_from'=>$from,'date_to'=>$to,'socid'=>$socid?:'','page'=>$page,'limit'=>$limit]);
$items=$j['items']??[]; $t=$j['totals']??[]; $c=$j['counters']??[];
$cfg=tw_config(); $doli=rtrim($cfg['dolibarr_url']??'https://crm.mv-3pro.ch','/');
layout_start('Devis',['subtitle'=>'Pipeline commercial, relances et transformation en commande / facture']);
$tabs=['all'=>['Tous','all_n'],'draft'=>['Brouillons','draft'],'open'=>['Ouverts','open'],'expired'=>['Validité dépassée','expired'],'signed'=>['Signés à facturer','signed'],'refused'=>['Refusés','refused'],'billed'=>['Facturés','billed']];
$sorts=['date_desc'=>'Date ↓','date_asc'=>'Date ↑','validity_asc'=>'Fin de validité','amount_desc'=>'Montant ↓','client_asc'=>'Client A→Z','ref_desc'=>'Référence ↓'];
?>
<ul class="nav nav-pills propal-tabs mb-3">
<?php foreach($tabs as $key=>$tab): ?><li class="nav-item"><a class="nav-link <?=$status===$key?'active':''?>" href="<?=h(tw_qs(['status'=>$key,'page'=>1,'sort'=>'']))?>"><?=h($tab[0])?><?php if(isset($c[$tab[1]])): ?> <span class="badge <?=in_array($key,['expired','signed'],true)&&$c[$tab[1]]>0?'text-bg-warning':'bg-light text-dark'?>"><?=(int)$c[$tab[1]]?></span><?php endif; ?></a></li><?php endforeach; ?>
</ul>
<form class="cardx p-3 mb-3 filter-bar" method="get">
  <input type="hidden" name="status" value="<?=h($status)?>"><?php if($socid): ?><input type="hidden" name="socid" value="<?=$socid?>"><?php endif; ?>
  <div class="row g-2 align-items-end">
    <div class="col-lg-4"><label class="form-label small text-muted">Recherche</label><input name="q" value="<?=h($q)?>" class="form-control" placeholder="Référence, réf. client, client…"></div>
    <div class="col-6 col-lg-2"><label class="form-label small text-muted">Date du</label><input type="date" name="date_from" value="<?=h($from)?>" class="form-control"></div>
    <div class="col-6 col-lg-2"><label class="form-label small text-muted">au</label><input type="date" name="date_to" value="<?=h($to)?>" class="form-control"></div>
    <div class="col-8 col-lg-2"><label class="form-label small text-muted">Tri</label><select name="sort" class="form-select"><?php foreach($sorts as $sk=>$sl): ?><option value="<?=$sk?>" <?=$sort===$sk?'selected':''?>><?=h($sl)?></option><?php endforeach; ?></select></div>
    <div class="col-4 col-lg-1"><label class="form-label small text-muted">Par page</label><select name="limit" class="form-select"><?php foreach([25,50,100,200] as $l): ?><option <?=$limit===$l?'selected':''?>><?=$l?></option><?php endforeach; ?></select></div>
    <div class="col-lg-1 d-flex gap-1"><button class="btn btn-primary flex-fill"><i class="bi bi-funnel"></i></button><a class="btn btn-light" href="?status=<?=h($status)?>"><i class="bi bi-x-lg"></i></a></div>
  </div>
</form>
<?=tw_warnings($j)?>
<div class="totals-bar cardx mb-3">
  <div><small>Résultats</small><strong><?=(int)($t['count']??0)?></strong></div>
  <div><small>Total HT</small><strong><?=money($t['ht']??0)?></strong></div>
  <div><small>Total TTC</small><strong><?=money($t['ttc']??0)?></strong></div>
  <div class="ms-auto d-flex gap-2"><button class="btn btn-outline-secondary btn-sm" data-tw-export="#tblPropals" data-tw-filename="devis-<?=h($status)?>-<?=date('Ymd')?>.csv"><i class="bi bi-download"></i> Export CSV</button><a class="btn btn-outline-primary btn-sm" href="stats.php"><i class="bi bi-graph-up-arrow"></i> Statistiques</a></div>
</div>
<div class="cardx overflow-hidden"><div class="table-responsive"><table class="table table-hover table-modern mb-0" id="tblPropals">
<thead><tr><th>Référence</th><th>Client</th><th>Date</th><th>Validité</th><th class="text-end">HT</th><th class="text-end">TTC</th><th>Statut</th><th class="no-export text-end">Actions</th></tr></thead><tbody>
<?php foreach($items as $p): $st=(int)$p['status']; ?>
<tr>
  <td><a class="fw-bold" href="object.php?type=propal&id=<?=(int)$p['id']?>"><?=h($p['ref'])?></a><?php if(!empty($p['ref_ext'])): ?><div class="small text-muted"><?=h($p['ref_ext'])?></div><?php endif; ?></td>
  <td><?php if(!empty($p['socid'])): ?><a class="text-reset" href="<?=h(tw_qs(['socid'=>(int)$p['socid'],'page'=>1]))?>"><?=h($p['thirdparty'])?></a><?php else: ?>—<?php endif; ?></td>
  <td data-v="<?=h($p['datep'])?>"><?=tw_date($p['datep'])?></td>
  <td data-v="<?=h($p['validity'])?>" class="<?=!empty($p['expired'])?'text-warning-emphasis fw-semibold':''?>"><?=tw_date($p['validity'])?></td>
  <td class="text-end" data-v="<?=h($p['total_ht'])?>"><?=money($p['total_ht'])?></td>
  <td class="text-end fw-bold" data-v="<?=h($p['total_ttc'])?>"><?=money($p['total_ttc'])?></td>
  <td data-v="<?=h($p['status_info']['label']??'')?>"><?=tw_badge($p['status_info']??null)?></td>
  <td class="text-end text-nowrap">
    <?php if($st===0): ?><button class="btn btn-sm btn-outline-primary" title="Valider" data-tw-action="propal_status_action" data-tw-params="<?=tw_json_attr(['id'=>(int)$p['id'],'operation'=>'validate'])?>" data-tw-confirm="Valider le devis <?=h($p['ref'])?> ?" data-tw-reload><i class="bi bi-check2-circle"></i></button><?php endif; ?>
    <?php if($st===1): ?><button class="btn btn-sm btn-outline-warning" title="Préparer une relance" data-tw-action="prepare_reminder" data-tw-params="<?=tw_json_attr(['type'=>'propal','id'=>(int)$p['id']])?>" data-tw-confirm="Créer une tâche de relance pour <?=h($p['ref'])?> ?"><i class="bi bi-bell"></i></button><?php endif; ?>
    <?php if($st===2): ?><a class="btn btn-sm btn-success" title="Créer la facture dans Dolibarr" target="_blank" rel="noopener" href="<?=h($doli.'/compta/facture/card.php?action=create&origin=propal&originid='.(int)$p['id'].'&socid='.(int)$p['socid'])?>"><i class="bi bi-receipt"></i></a><a class="btn btn-sm btn-outline-success" title="Créer la commande dans Dolibarr" target="_blank" rel="noopener" href="<?=h($doli.'/commande/card.php?action=create&origin=propal&originid='.(int)$p['id'].'&socid='.(int)$p['socid'])?>"><i class="bi bi-cart-check"></i></a><?php endif; ?>
    <?php if($st>0): ?><button class="btn btn-sm btn-outline-secondary" title="Générer le PDF" data-tw-action="generate_pdf" data-tw-params="<?=tw_json_attr(['type'=>'propal','id'=>(int)$p['id']])?>"><i class="bi bi-filetype-pdf"></i></button><?php endif; ?>
    <a class="btn btn-sm btn-primary" href="object.php?type=propal&id=<?=(int)$p['id']?>" title="Ouvrir le cockpit"><i class="bi bi-arrow-right"></i></a>
  </td>
</tr>
<?php endforeach; if(!$items): ?><tr class="no-export"><td colspan="8" class="text-center text-muted py-5"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Aucun devis pour ces filtres.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?=tw_pagination($page,$limit,(int)($t['count']??0))?>
<?php layout_end(); ?>
