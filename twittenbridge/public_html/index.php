<?php require_once __DIR__.'/app.php';
$d=tw_bridge('dashboard'); $data=$d['data']??[]; $c=$data['counts']??[];
$fin=tw_bridge('finance_overview',['scope'=>'summary']); $k=$fin['kpis']??[];
$late=tw_bridge('invoice_list',['status'=>'late','sort'=>'due_asc','limit'=>6]);
$prop=tw_bridge('propal_list',['status'=>'open','sort'=>'validity_asc','limit'=>6]);
layout_start('Bonjour Mirnes 👋',['subtitle'=>'Ce qui demande ton attention aujourd’hui — '.date('d.m.Y')]); ?>
<?php if(empty($d['ok'])): ?><?=tw_warnings($d)?><?php endif; ?>

<?php if(!empty($fin['ok'])): ?>
<div class="row g-3 mb-4">
  <div class="col-6 col-xl"><a href="finance.php#tab-bank" class="cardx fin-kpi tone-primary text-decoration-none"><div class="metric-label">Trésorerie</div><div class="metric-value"><?=money($k['cash']??0)?></div><div class="metric-sub">Soldes bancaires Dolibarr</div></a></div>
  <div class="col-6 col-xl"><a href="invoices.php?status=open&sort=due_asc" class="cardx fin-kpi tone-info text-decoration-none"><div class="metric-label">À encaisser</div><div class="metric-value"><?=money($k['receivable']??0)?></div><div class="metric-sub"><?=(int)($k['receivable_count']??0)?> facture(s) ouverte(s)</div></a></div>
  <div class="col-6 col-xl"><a href="invoices.php?status=late&sort=due_asc" class="cardx fin-kpi tone-<?=($k['overdue']??0)>0?'danger':'success'?> text-decoration-none"><div class="metric-label">En retard</div><div class="metric-value"><?=money($k['overdue']??0)?></div><div class="metric-sub"><?=(int)($k['overdue_count']??0)?> à relancer</div></a></div>
  <div class="col-6 col-xl"><a href="supplier-invoices.php?status=open&sort=due_asc" class="cardx fin-kpi tone-secondary text-decoration-none"><div class="metric-label">À payer</div><div class="metric-value"><?=money($k['payable']??0)?></div><div class="metric-sub">dont <?=money($k['payable_due_7d']??0)?> sous 7 j</div></a></div>
  <div class="col-12 col-xl"><a href="finance.php" class="cardx fin-kpi tone-<?=($k['net_position']??0)>=0?'success':'danger'?> text-decoration-none"><div class="metric-label">Position nette</div><div class="metric-value"><?=money($k['net_position']??0)?></div><div class="metric-sub">Ouvrir le cockpit finance →</div></a></div>
</div>
<?php elseif(!empty($d['ok'])): ?><div class="alert alert-warning small">Module finance indisponible : mettre à jour le dossier <code>custom/twittenbridge</code> côté Dolibarr (V11). <?=h($fin['error']??'')?></div><?php endif; ?>

<div class="row g-3 mb-4">
<?php foreach([['Clients','clients','people','clients.php'],['Devis','propals','file-earmark-text','propals.php'],['Factures','invoices','receipt','invoices.php'],['Commandes','orders','cart',''],['Projets','projects','building',''],['Produits','products','box','']] as $x): ?>
<div class="col-6 col-md-4 col-xl-2"><<?=$x[3]?'a href="'.h($x[3]).'"':'div'?> class="cardx kpi d-block text-decoration-none text-reset"><div class="d-flex justify-content-between"><div><div class="text-muted small"><?=h($x[0])?></div><div class="num"><?=h($c[$x[1]]??0)?></div></div><i class="bi bi-<?=h($x[2])?> fs-2 text-primary"></i></div></<?=$x[3]?'a':'div'?>></div>
<?php endforeach; ?>
</div>

<div class="row g-4">
  <div class="col-xl-6"><div class="cardx overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0"><i class="bi bi-exclamation-triangle text-danger"></i> Factures en retard</h4><a class="btn btn-sm btn-outline-danger" href="invoices.php?status=late&sort=due_asc">Tout voir</a></div>
    <table class="table table-modern mb-0"><tbody>
    <?php foreach($late['items']??[] as $p): ?><tr><td><a class="fw-bold" href="object.php?type=invoice&id=<?=(int)$p['id']?>"><?=h($p['ref'])?></a><div class="text-muted small"><?=h($p['thirdparty'])?></div></td><td class="text-danger small">+<?=(int)$p['days_late']?> j</td><td class="text-end fw-bold"><?=money($p['remaining'])?></td><td class="text-end"><button class="btn btn-sm btn-success" data-tw-pay="<?=tw_json_attr(['id'=>(int)$p['id'],'ref'=>$p['ref'],'remaining'=>$p['remaining'],'thirdparty'=>$p['thirdparty']])?>" title="Encaisser"><i class="bi bi-cash-coin"></i></button></td></tr><?php endforeach; ?>
    <?php if(empty($late['items'])): ?><tr><td class="text-center text-muted py-4">Aucune facture en retard 👏</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="col-xl-6"><div class="cardx overflow-hidden h-100"><div class="section-toolbar p-3"><h4 class="mb-0"><i class="bi bi-hourglass-split text-warning"></i> Devis en attente de réponse</h4><a class="btn btn-sm btn-outline-primary" href="propals.php?status=open">Tout voir</a></div>
    <table class="table table-modern mb-0"><tbody>
    <?php foreach($prop['items']??[] as $p): ?><tr><td><a class="fw-bold" href="object.php?type=propal&id=<?=(int)$p['id']?>"><?=h($p['ref'])?></a><div class="text-muted small"><?=h($p['thirdparty'])?></div></td><td class="small <?=!empty($p['expired'])?'text-warning-emphasis fw-semibold':'text-muted'?>">valid. <?=tw_date($p['validity'])?></td><td class="text-end fw-bold"><?=money($p['total_ttc'])?></td><td class="text-end"><button class="btn btn-sm btn-outline-warning" title="Préparer une relance" data-tw-action="prepare_reminder" data-tw-params="<?=tw_json_attr(['type'=>'propal','id'=>(int)$p['id']])?>" data-tw-confirm="Créer une tâche de relance pour <?=h($p['ref'])?> ?"><i class="bi bi-bell"></i></button></td></tr><?php endforeach; ?>
    <?php if(empty($prop['items'])): ?><tr><td class="text-center text-muted py-4">Aucun devis ouvert.</td></tr><?php endif; ?>
    </tbody></table></div></div>
</div>
<?php layout_end(); ?>
