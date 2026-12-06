<?php
/** Liste de factures (clients ou fournisseurs) — inclure après avoir défini $TW_SUPPLIER. */
require_once __DIR__.'/app.php';
$supplier=!empty($TW_SUPPLIER);
$status=tw_get('status','all'); $q=tw_get('q'); $sort=tw_get('sort',in_array($status,['open','late','due_soon'],true)?'due_asc':'date_desc');
$from=tw_date_get('date_from'); $to=tw_date_get('date_to'); $socid=(int)tw_get('socid',0);
$page=max(1,(int)tw_get('page',1)); $limit=in_array((int)tw_get('limit',50),[25,50,100,200],true)?(int)tw_get('limit',50):50;
$j=tw_bridge($supplier?'supplier_invoice_list':'invoice_list',['status'=>$status,'q'=>$q,'sort'=>$sort,'date_from'=>$from,'date_to'=>$to,'socid'=>$socid?:'','page'=>$page,'limit'=>$limit]);
$items=$j['items']??[]; $t=$j['totals']??[]; $c=$j['counters']??[];
layout_start($supplier?'Factures fournisseurs':'Factures clients',['subtitle'=>$supplier?'Dettes fournisseurs, échéances et paiements':'Suivi de facturation, encaissements et relances']);
$tabs=['all'=>['Toutes','all_n'],'draft'=>['Brouillons','draft'],'open'=>['À encaisser','open'],'late'=>['En retard','late'],'due_soon'=>['Échéance < 15 j',null],'paid'=>['Payées','paid'],'abandoned'=>['Abandonnées','abandoned']];
if(!$supplier) $tabs['credit']=['Avoirs',null];
if($supplier){ $tabs['open'][0]='À payer'; }
$sorts=['date_desc'=>'Date ↓','date_asc'=>'Date ↑','due_asc'=>'Échéance la plus proche','remaining_desc'=>'Reste dû ↓','amount_desc'=>'Montant ↓','client_asc'=>($supplier?'Fournisseur':'Client').' A→Z','ref_desc'=>'Référence ↓'];
?>
<ul class="nav nav-pills propal-tabs mb-3">
<?php foreach($tabs as $key=>$tab): ?><li class="nav-item"><a class="nav-link <?=$status===$key?'active':''?>" href="<?=h(tw_qs(['status'=>$key,'page'=>1,'sort'=>'']))?>"><?=h($tab[0])?><?php if($tab[1] && isset($c[$tab[1]])): ?> <span class="badge <?=$key==='late'&&$c[$tab[1]]>0?'text-bg-danger':'bg-light text-dark'?>"><?=(int)$c[$tab[1]]?></span><?php endif; ?></a></li><?php endforeach; ?>
</ul>

<form class="cardx p-3 mb-3 filter-bar" method="get">
  <input type="hidden" name="status" value="<?=h($status)?>"><?php if($socid): ?><input type="hidden" name="socid" value="<?=$socid?>"><?php endif; ?>
  <div class="row g-2 align-items-end">
    <div class="col-lg-4"><label class="form-label small text-muted">Recherche</label><input name="q" value="<?=h($q)?>" class="form-control" placeholder="Référence, <?=$supplier?'réf. fournisseur, fournisseur':'réf. client, client'?>…"></div>
    <div class="col-6 col-lg-2"><label class="form-label small text-muted">Date du</label><input type="date" name="date_from" value="<?=h($from)?>" class="form-control"></div>
    <div class="col-6 col-lg-2"><label class="form-label small text-muted">au</label><input type="date" name="date_to" value="<?=h($to)?>" class="form-control"></div>
    <div class="col-8 col-lg-2"><label class="form-label small text-muted">Tri</label><select name="sort" class="form-select"><?php foreach($sorts as $sk=>$sl): ?><option value="<?=$sk?>" <?=$sort===$sk?'selected':''?>><?=h($sl)?></option><?php endforeach; ?></select></div>
    <div class="col-4 col-lg-1"><label class="form-label small text-muted">Par page</label><select name="limit" class="form-select"><?php foreach([25,50,100,200] as $l): ?><option <?=$limit===$l?'selected':''?>><?=$l?></option><?php endforeach; ?></select></div>
    <div class="col-lg-1 d-flex gap-1"><button class="btn btn-primary flex-fill" title="Filtrer"><i class="bi bi-funnel"></i></button><a class="btn btn-light" href="?status=<?=h($status)?>" title="Réinitialiser"><i class="bi bi-x-lg"></i></a></div>
  </div>
  <?php if($socid): ?><div class="mt-2 small"><span class="badge text-bg-primary">Filtré sur un tiers</span> <a href="<?=h(tw_qs(['socid'=>'','page'=>1]))?>">retirer le filtre</a></div><?php endif; ?>
</form>
<?=tw_warnings($j)?>

<div class="totals-bar cardx mb-3">
  <div><small>Résultats</small><strong><?=(int)($t['count']??0)?></strong></div>
  <div><small>Total HT</small><strong><?=money($t['ht']??0)?></strong></div>
  <div><small>Total TTC</small><strong><?=money($t['ttc']??0)?></strong></div>
  <div><small><?=$supplier?'Reste à payer':'Reste à encaisser'?></small><strong class="<?=($t['remaining']??0)>0?'text-danger':''?>"><?=money($t['remaining']??0)?></strong></div>
  <div class="ms-auto d-flex gap-2"><button class="btn btn-outline-secondary btn-sm" data-tw-export="#tblInvoices" data-tw-filename="<?=$supplier?'factures-fournisseurs':'factures'?>-<?=h($status)?>-<?=date('Ymd')?>.csv"><i class="bi bi-download"></i> Export CSV</button>
  <?php if(!$supplier): ?><a class="btn btn-outline-primary btn-sm" href="finance.php#tab-receivables"><i class="bi bi-bank"></i> Cockpit finance</a><?php endif; ?></div>
</div>

<div class="cardx overflow-hidden"><div class="table-responsive"><table class="table table-hover table-modern mb-0" id="tblInvoices">
<thead><tr><th>Référence</th><th><?=$supplier?'Fournisseur':'Client'?></th><th>Date</th><th>Échéance</th><th class="text-end">TTC</th><th class="text-end">Reste dû</th><th>Statut</th><th class="no-export text-end">Actions</th></tr></thead><tbody>
<?php foreach($items as $p): $st=$p['status_info']??[]; ?>
<tr>
  <td><?php if($supplier): ?><a class="fw-bold" target="_blank" rel="noopener" href="<?=h($p['dolibarr_url'])?>"><?=h($p['ref'])?></a><?php else: ?><a class="fw-bold" href="object.php?type=invoice&id=<?=(int)$p['id']?>"><?=h($p['ref'])?></a><?php endif; ?>
    <?php if((int)$p['type']!==0): ?> <span class="badge text-bg-light border"><?=h($p['type_label'])?></span><?php endif; ?>
    <?php if(!empty($p['ref_ext'])): ?><div class="small text-muted"><?=h($p['ref_ext'])?></div><?php endif; ?></td>
  <td><?php if(!empty($p['socid'])): ?><a class="text-reset" href="<?=h(tw_qs(['socid'=>(int)$p['socid'],'page'=>1]))?>" title="Toutes les factures de ce tiers"><?=h($p['thirdparty'])?></a><?php else: ?>—<?php endif; ?></td>
  <td data-v="<?=h($p['datef'])?>"><?=tw_date($p['datef'])?></td>
  <td data-v="<?=h($p['due'])?>" class="<?=($st['code']??'')==='late'?'text-danger fw-semibold':''?>"><?=tw_date($p['due'])?><?php if(!empty($p['days_late'])): ?><div class="small">+<?=(int)$p['days_late']?> j</div><?php endif; ?></td>
  <td class="text-end" data-v="<?=h($p['total_ttc'])?>"><?=money($p['total_ttc'])?></td>
  <td class="text-end fw-bold" data-v="<?=h($p['remaining'])?>"><?=$p['remaining']>0?money($p['remaining']):'<span class="text-muted fw-normal">—</span>'?></td>
  <td data-v="<?=h($st['label']??'')?>"><?=tw_badge($st)?></td>
  <td class="text-end text-nowrap">
    <?php if(!$supplier && $p['remaining']>0 && (int)$p['status']===1): ?><button class="btn btn-sm btn-success" title="Encaisser" data-tw-pay="<?=tw_json_attr(['id'=>(int)$p['id'],'ref'=>$p['ref'],'remaining'=>$p['remaining'],'thirdparty'=>$p['thirdparty']])?>"><i class="bi bi-cash-coin"></i></button><?php endif; ?>
    <?php if(!$supplier && (int)$p['status']===0): ?><button class="btn btn-sm btn-outline-primary" title="Valider" data-tw-action="invoice_status_action" data-tw-params="<?=tw_json_attr(['id'=>(int)$p['id'],'operation'=>'validate'])?>" data-tw-confirm="Valider le brouillon <?=h($p['ref'])?> ? Un numéro définitif sera attribué." data-tw-reload><i class="bi bi-check2-circle"></i></button><?php endif; ?>
    <?php if(!$supplier && (int)$p['status']>0): ?><button class="btn btn-sm btn-outline-secondary" title="Générer le PDF" data-tw-action="generate_pdf" data-tw-params="<?=tw_json_attr(['type'=>'invoice','id'=>(int)$p['id']])?>"><i class="bi bi-filetype-pdf"></i></button><?php endif; ?>
    <?php if(!$supplier): ?><a class="btn btn-sm btn-primary" href="object.php?type=invoice&id=<?=(int)$p['id']?>" title="Ouvrir la fiche"><i class="bi bi-arrow-right"></i></a><?php else: ?><a class="btn btn-sm btn-outline-dark" target="_blank" rel="noopener" href="<?=h($p['dolibarr_url'])?>" title="Ouvrir dans Dolibarr"><i class="bi bi-box-arrow-up-right"></i></a><?php endif; ?>
  </td>
</tr>
<?php endforeach; if(!$items): ?><tr class="no-export"><td colspan="8" class="text-center text-muted py-5"><i class="bi bi-inbox fs-2 d-block mb-2"></i>Aucune facture pour ces filtres.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?=tw_pagination($page,$limit,(int)($t['count']??0))?>
<?php layout_end(); ?>
