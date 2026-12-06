<?php
/** Fiche client 360 — inclus par object.php (type=client). $id défini. */
$j=tw_bridge('detail',['type'=>'client','id'=>$id]); $o=$j['object']??[];
layout_start('Client '.($o['nom']??''),['active'=>'clients.php','subtitle'=>'Fiche client — encours, factures, devis et suivi']);
if(empty($j['ok'])){ echo tw_warnings($j); layout_end(); exit; }
$inv=tw_bridge('invoice_list',['socid'=>$id,'status'=>'all','limit'=>10,'sort'=>'date_desc']);
$open=tw_bridge('invoice_list',['socid'=>$id,'status'=>'open','limit'=>50,'sort'=>'due_asc']);
$pro=tw_bridge('propal_list',['socid'=>$id,'status'=>'all','limit'=>8,'sort'=>'date_desc']);
$late=array_filter($open['items']??[],fn($x)=>($x['status_info']['code']??'')==='late');
$lateAmount=array_sum(array_column($late,'remaining'));
$cfg=tw_config(); $doli=rtrim($cfg['dolibarr_url']??'https://crm.mv-3pro.ch','/');
?>
<div class="propal-commandbar cardx mb-3"><div class="d-flex flex-wrap gap-2 align-items-center justify-content-between p-3">
  <div class="d-flex align-items-center gap-3"><div class="doc-icon"><i class="bi bi-person-vcard"></i></div><div><div class="small text-muted"><?=h($o['code_client']??'')?></div><h2 class="mb-0"><?=h($o['nom']??'')?></h2></div></div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-primary" target="_blank" rel="noopener" href="<?=h($doli.'/comm/propal/card.php?action=create&socid='.$id)?>"><i class="bi bi-file-earmark-plus"></i> Nouveau devis</a>
    <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?=h($doli.'/compta/facture/card.php?action=create&socid='.$id)?>"><i class="bi bi-receipt"></i> Nouvelle facture</a>
    <a class="btn btn-outline-dark" target="_blank" rel="noopener" href="<?=h($doli.'/societe/card.php?socid='.$id)?>"><i class="bi bi-box-arrow-up-right"></i> Dolibarr</a>
  </div>
</div></div>
<div class="row g-3 mb-3">
  <div class="col-md-3"><div class="cardx metric-card"><div class="metric-label">Encours</div><div class="metric-value"><?=money($open['totals']['remaining']??0)?></div><div class="metric-sub"><?=(int)($open['totals']['count']??0)?> facture(s) ouverte(s)</div></div></div>
  <div class="col-md-3"><div class="cardx metric-card"><div class="metric-label">Échu</div><div class="metric-value <?=$lateAmount>0?'text-danger':''?>"><?=money($lateAmount)?></div><div class="metric-sub"><?=count($late)?> en retard</div></div></div>
  <div class="col-md-3"><div class="cardx metric-card"><div class="metric-label">CA total facturé TTC</div><div class="metric-value"><?=money($inv['totals']['ttc']??0)?></div><div class="metric-sub"><?=(int)($inv['totals']['count']??0)?> facture(s)</div></div></div>
  <div class="col-md-3"><div class="cardx metric-card"><div class="metric-label">Contact</div><div class="metric-text fw-semibold"><?=h($o['email']??'—')?></div><div class="metric-sub"><?=h($o['phone']??'')?><br><?=h(trim(($o['address']??'').' '.($o['zip']??'').' '.($o['town']??'')))?></div></div></div>
</div>
<div class="row g-3">
  <div class="col-xl-7"><div class="cardx overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0">Factures</h4><a class="btn btn-sm btn-outline-primary" href="invoices.php?socid=<?=$id?>">Toutes</a></div>
    <table class="table table-sm table-modern mb-0"><tbody>
    <?php foreach($inv['items']??[] as $p): ?><tr><td><a class="fw-bold" href="object.php?type=invoice&id=<?=(int)$p['id']?>"><?=h($p['ref'])?></a><div class="small text-muted"><?=tw_date($p['datef'])?></div></td><td><?=tw_badge($p['status_info'])?></td><td class="text-end"><?=money($p['total_ttc'])?><?php if($p['remaining']>0): ?><div class="small text-danger">reste <?=money($p['remaining'],'')?></div><?php endif; ?></td><td class="text-end"><?php if($p['remaining']>0 && (int)$p['status']===1): ?><button class="btn btn-sm btn-success" data-tw-pay="<?=tw_json_attr(['id'=>(int)$p['id'],'ref'=>$p['ref'],'remaining'=>$p['remaining'],'thirdparty'=>$o['nom']??''])?>"><i class="bi bi-cash-coin"></i></button><?php endif; ?></td></tr><?php endforeach; ?>
    <?php if(empty($inv['items'])): ?><tr><td class="text-center text-muted py-4">Aucune facture.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="col-xl-5"><div class="cardx overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0">Devis</h4><a class="btn btn-sm btn-outline-primary" href="propals.php?socid=<?=$id?>">Tous</a></div>
    <table class="table table-sm table-modern mb-0"><tbody>
    <?php foreach($pro['items']??[] as $p): ?><tr><td><a class="fw-bold" href="object.php?type=propal&id=<?=(int)$p['id']?>"><?=h($p['ref'])?></a><div class="small text-muted"><?=tw_date($p['datep'])?></div></td><td><?=tw_badge($p['status_info'])?></td><td class="text-end"><?=money($p['total_ttc'])?></td></tr><?php endforeach; ?>
    <?php if(empty($pro['items'])): ?><tr><td class="text-center text-muted py-4">Aucun devis.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="col-12"><div class="cardx p-4"><div class="row g-3"><div class="col-lg-6"><h4>Ajouter une note</h4><textarea id="noteText" class="form-control mb-2" rows="3"></textarea><button class="btn btn-primary" onclick="saveNote('client',<?=$id?>)">Ajouter la note</button></div>
    <div class="col-lg-6"><h4>Planifier une tâche</h4><input id="taskLabel" class="form-control mb-2" value="Suivi client <?=h($o['nom']??'')?>"><div class="d-flex gap-2 mb-2"><input id="taskDate" type="date" class="form-control" min="<?=date('Y-m-d')?>" value="<?=date('Y-m-d',strtotime('+3 days'))?>"><input id="taskNote" class="form-control" placeholder="Détail"></div><button class="btn btn-success" onclick="createTask('client',<?=$id?>)">Créer la tâche</button></div></div></div></div>
</div>
<?php layout_end(); ?>
