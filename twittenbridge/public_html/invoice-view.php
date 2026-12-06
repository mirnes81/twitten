<?php
/** Cockpit facture client — inclus par object.php (type=invoice). $id défini. */
$j=tw_bridge('invoice_cockpit',['id'=>$id]); $d=$j['doc']??[]; $lines=$j['lines']??[]; $can=$d['can']??[]; $set=$j['settings']??[];
layout_start('Facture '.($d['ref']??''),['active'=>'invoices.php','subtitle'=>'Cockpit facture — encaissement, statut, lignes et suivi']);
if(empty($j['ok'])){ echo tw_warnings($j); layout_end(); exit; }
$st=$d['status_info']??[]; $pct=$d['total_ttc']!=0?min(100,max(0,round(($d['total_ttc']-$d['remaining'])/$d['total_ttc']*100))):0;
$payData=['id'=>$id,'ref'=>$d['ref'],'remaining'=>$d['remaining'],'thirdparty'=>$d['thirdparty']??''];
$opt=fn($list,$cur)=>implode('',array_map(fn($x)=>'<option value="'.(int)$x['id'].'"'.((int)$cur===(int)$x['id']?' selected':'').'>'.h($x['label']).'</option>',$list));
$closePaid=array_map(fn($x)=>['value'=>$x['code'],'label'=>$x['label']],$set['close_codes_paid']??[]);
$closeCancel=array_map(fn($x)=>['value'=>$x['code'],'label'=>$x['label']],$set['close_codes_cancel']??[]);
?>
<div class="propal-commandbar cardx mb-3"><div class="d-flex flex-wrap gap-2 align-items-center justify-content-between p-3">
  <div class="d-flex align-items-center gap-3">
    <div class="doc-icon"><i class="bi bi-receipt"></i></div>
    <div><div class="small text-muted text-uppercase"><?=h($d['type_label']??'Facture')?> · <a href="invoices.php" class="text-muted">Factures</a></div><h2 class="mb-0"><?=h($d['ref'])?></h2></div>
    <?=tw_badge($st)?>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <?php if(!empty($can['pay'])): ?><button class="btn btn-success" data-tw-pay="<?=tw_json_attr($payData)?>"><i class="bi bi-cash-coin"></i> Encaisser</button><?php endif; ?>
    <?php if(!empty($can['validate'])): ?><button class="btn btn-primary" data-tw-action="invoice_status_action" data-tw-params="<?=tw_json_attr(['id'=>$id,'operation'=>'validate'])?>" data-tw-confirm="Valider cette facture ? Elle recevra un numéro définitif et ne sera plus modifiable." data-tw-reload><i class="bi bi-check2-circle"></i> Valider</button><?php endif; ?>
    <button class="btn btn-outline-primary" data-tw-action="generate_pdf" data-tw-params="<?=tw_json_attr(['type'=>'invoice','id'=>$id])?>"><i class="bi bi-filetype-pdf"></i> PDF</button>
    <div class="dropdown"><button class="btn btn-outline-dark dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i> Plus</button><ul class="dropdown-menu dropdown-menu-end shadow">
      <?php if(($st['code']??'')==='late'||($st['code']??'')==='open'): ?><li><button class="dropdown-item" data-tw-action="prepare_reminder" data-tw-params="<?=tw_json_attr(['type'=>'invoice','id'=>$id])?>" data-tw-confirm="Créer une tâche de relance dans l’agenda Dolibarr ?"><i class="bi bi-bell"></i> Préparer une relance</button></li><?php endif; ?>
      <?php if(!empty($can['set_paid'])): ?><li><button class="dropdown-item" data-tw-action="invoice_status_action" data-tw-params="<?=tw_json_attr(['id'=>$id,'operation'=>'set_paid'])?>" <?php if($d['remaining']>0.005): ?>data-tw-dialog="<?=tw_json_attr(['title'=>'Classer payée malgré un reste de '.money($d['remaining']),'message'=>'Le reste à payer sera considéré comme perdu ou accordé. Choisissez le motif comptable.','confirmText'=>'Classer payée','danger'=>true,'fields'=>[['name'=>'close_code','label'=>'Motif','type'=>'select','required'=>true,'options'=>$closePaid],['name'=>'close_note','label'=>'Commentaire','type'=>'textarea']]])?>"<?php else: ?>data-tw-confirm="Classer cette facture comme payée ?"<?php endif; ?> data-tw-reload><i class="bi bi-check2-all"></i> Classer payée</button></li><?php endif; ?>
      <?php if(!empty($can['set_unpaid'])): ?><li><button class="dropdown-item" data-tw-action="invoice_status_action" data-tw-params="<?=tw_json_attr(['id'=>$id,'operation'=>'set_unpaid'])?>" data-tw-confirm="Réouvrir cette facture (statut impayé) ?" data-tw-reload><i class="bi bi-arrow-counterclockwise"></i> Réouvrir (impayée)</button></li><?php endif; ?>
      <?php if(!empty($can['set_draft'])): ?><li><button class="dropdown-item" data-tw-action="invoice_status_action" data-tw-params="<?=tw_json_attr(['id'=>$id,'operation'=>'set_draft'])?>" data-tw-confirm="Repasser cette facture en brouillon pour la modifier ?" data-tw-reload><i class="bi bi-pencil-square"></i> Repasser en brouillon</button></li><?php endif; ?>
      <?php if(!empty($can['credit_note'])): ?><li><a class="dropdown-item" target="_blank" rel="noopener" href="<?=h($d['credit_note_url'])?>"><i class="bi bi-receipt-cutoff"></i> Créer un avoir (Dolibarr)</a></li><?php endif; ?>
      <?php if(!empty($can['cancel'])): ?><li><hr class="dropdown-divider"></li><li><button class="dropdown-item text-danger" data-tw-action="invoice_status_action" data-tw-params="<?=tw_json_attr(['id'=>$id,'operation'=>'cancel'])?>" data-tw-dialog="<?=tw_json_attr(['title'=>'Abandonner la facture '.$d['ref'],'message'=>'La facture restera numérotée mais sortira du chiffre d’affaires et des créances.','confirmText'=>'Abandonner','danger'=>true,'fields'=>[['name'=>'close_code','label'=>'Motif','type'=>'select','required'=>true,'options'=>$closeCancel],['name'=>'close_note','label'=>'Commentaire','type'=>'textarea']]])?>" data-tw-reload><i class="bi bi-x-octagon"></i> Abandonner</button></li><?php endif; ?>
      <li><hr class="dropdown-divider"></li>
      <li><a class="dropdown-item" target="_blank" rel="noopener" href="<?=h($d['dolibarr_url'])?>"><i class="bi bi-box-arrow-up-right"></i> Ouvrir dans Dolibarr</a></li>
    </ul></div>
  </div>
</div></div>
<?=tw_warnings($j)?>

<div class="row g-3 mb-3">
  <div class="col-xl-3 col-md-6"><div class="cardx metric-card"><div class="metric-label">Total TTC</div><div class="metric-value"><?=money($d['total_ttc'],$d['currency']??'CHF')?></div><div class="metric-sub">HT <?=money($d['total_ht'],'')?> · TVA <?=money($d['total_tva'],'')?></div></div></div>
  <div class="col-xl-3 col-md-6"><div class="cardx metric-card"><div class="metric-label">Reste à payer</div><div class="metric-value <?=$d['remaining']>0.005&&($st['code']??'')==='late'?'text-danger':''?>"><?=money($d['remaining'])?></div><div class="progress mt-2" style="height:8px" title="<?=$pct?> % encaissé"><div class="progress-bar bg-success" style="width:<?=$pct?>%"></div></div><div class="metric-sub">Payé <?=money($d['paid'],'')?><?=$d['credit_notes_used']?' · Avoirs '.money($d['credit_notes_used'],''):''?><?=$d['deposits_used']?' · Acomptes '.money($d['deposits_used'],''):''?></div></div></div>
  <div class="col-xl-3 col-md-6"><div class="cardx metric-card"><div class="metric-label">Échéance</div><div class="metric-value metric-text <?=!empty($d['days_late'])?'text-danger':''?>"><?=tw_date($d['date_due'])?></div><div class="metric-sub"><?=!empty($d['days_late'])?'<b class="text-danger">En retard de '.(int)$d['days_late'].' jour(s)</b>':'Facturée le '.tw_date($d['date_invoice'])?></div></div></div>
  <div class="col-xl-3 col-md-6"><div class="cardx metric-card"><div class="metric-label">Client</div><div class="metric-value metric-text"><?=h($d['thirdparty']??'—')?></div><div class="metric-sub"><?=h(trim(($d['email']??'').' '.($d['phone']??'')))?></div><a href="invoices.php?socid=<?=(int)($d['socid']??0)?>" class="metric-link">Toutes ses factures <i class="bi bi-arrow-right"></i></a></div></div>
</div>

<ul class="nav nav-pills propal-tabs mb-3" id="invTabs">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tab-lines" type="button"><i class="bi bi-list-ul"></i> Lignes <span class="badge bg-light text-dark"><?=count($lines)?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-payments" type="button"><i class="bi bi-cash-stack"></i> Paiements <span class="badge bg-light text-dark"><?=count($j['payments']??[])?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-info" type="button"><i class="bi bi-sliders"></i> Informations</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-linked" type="button"><i class="bi bi-diagram-3"></i> Lié <span class="badge bg-light text-dark"><?=count($j['origin']??[])+count($j['other_open']??[])?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-files" type="button"><i class="bi bi-folder2-open"></i> Fichiers <span class="badge bg-light text-dark"><?=count($j['documents']??[])?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-activity" type="button"><i class="bi bi-clock-history"></i> Activité</button></li>
</ul>

<div class="tab-content">
<div class="tab-pane fade show active" id="tab-lines"><div class="cardx overflow-hidden">
  <div class="section-toolbar p-3"><div><h4 class="mb-1">Contenu de la facture</h4><div class="text-muted small"><?=!empty($can['edit_lines'])?'Brouillon : lignes modifiables.':'Facture validée : lignes verrouillées (repasser en brouillon pour modifier).'?></div></div><?php if(!empty($can['edit_lines'])): ?><button class="btn btn-primary" onclick="openLine()"><i class="bi bi-plus-lg"></i> Ajouter une ligne</button><?php endif; ?></div>
  <div class="table-responsive"><table class="table propal-lines mb-0"><thead><tr><th>Description</th><th class="text-end">Qté</th><th class="text-end">PU HT</th><th class="text-end">Remise</th><th class="text-end">TVA</th><th class="text-end">Total HT</th><?php if(!empty($can['edit_lines'])): ?><th class="actionscol"></th><?php endif; ?></tr></thead><tbody>
  <?php foreach($lines as $l): ?><tr>
    <td><?php if(!empty($l['product_ref'])): ?><div class="fw-semibold"><?=h($l['product_ref'])?></div><?php endif; ?><div><?=nl2br(h(strip_tags($l['description']?:($l['product_label']??''))))?></div></td>
    <td class="text-end"><?=h(rtrim(rtrim((string)$l['qty'],'0'),'.'))?></td><td class="text-end"><?=money($l['subprice'],'')?></td><td class="text-end"><?=(float)$l['remise_percent']?'<span class="text-success">-'.h((float)$l['remise_percent']).' %</span>':'—'?></td><td class="text-end"><?=h((float)$l['tva_tx'])?> %</td><td class="text-end fw-bold"><?=money($l['total_ht'],'')?></td>
    <?php if(!empty($can['edit_lines'])): ?><td><div class="dropdown"><button class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-label="Actions ligne"><i class="bi bi-three-dots-vertical"></i></button><ul class="dropdown-menu dropdown-menu-end"><li><button class="dropdown-item" onclick='openLine(<?=json_encode($l,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP|JSON_UNESCAPED_UNICODE)?>)'><i class="bi bi-pencil"></i> Modifier</button></li><li><button class="dropdown-item text-danger" data-tw-action="invoice_line_delete" data-tw-params="<?=tw_json_attr(['id'=>$id,'lineid'=>(int)$l['rowid']])?>" data-tw-confirm="Supprimer cette ligne ?" data-tw-danger data-tw-reload><i class="bi bi-trash3"></i> Supprimer</button></li></ul></div></td><?php endif; ?>
  </tr><?php endforeach; if(!$lines): ?><tr><td colspan="7" class="text-center text-muted py-5">Aucune ligne.</td></tr><?php endif; ?>
  </tbody><tfoot><tr><td colspan="5" class="text-end">Total HT</td><td class="text-end fw-bold"><?=money($d['total_ht'],'')?></td><?php if(!empty($can['edit_lines'])): ?><td></td><?php endif; ?></tr><tr><td colspan="5" class="text-end">TVA</td><td class="text-end"><?=money($d['total_tva'],'')?></td><?php if(!empty($can['edit_lines'])): ?><td></td><?php endif; ?></tr><tr class="grand-total"><td colspan="5" class="text-end">Total TTC</td><td class="text-end"><?=money($d['total_ttc'])?></td><?php if(!empty($can['edit_lines'])): ?><td></td><?php endif; ?></tr></tfoot></table></div>
</div></div>

<div class="tab-pane fade" id="tab-payments"><div class="cardx overflow-hidden">
  <div class="section-toolbar p-3"><h4 class="mb-0">Règlements reçus</h4><?php if(!empty($can['pay'])): ?><button class="btn btn-success" data-tw-pay="<?=tw_json_attr($payData)?>"><i class="bi bi-plus-lg"></i> Enregistrer un paiement</button><?php endif; ?></div>
  <div class="table-responsive"><table class="table table-modern mb-0"><thead><tr><th>Date</th><th>Référence</th><th>Mode</th><th>Compte</th><th class="text-end">Montant</th></tr></thead><tbody>
  <?php foreach($j['payments']??[] as $p): ?><tr><td><?=tw_date($p['datep'])?></td><td><a target="_blank" rel="noopener" href="<?=h($p['url'])?>"><?=h($p['ref'])?></a><?php if(!empty($p['num'])): ?><div class="small text-muted"><?=h($p['num'])?></div><?php endif; ?></td><td><?=h($p['mode']??'—')?></td><td><?=h($p['bank']??'—')?></td><td class="text-end fw-bold text-success"><?=money($p['amount'])?></td></tr><?php endforeach; ?>
  <?php if(empty($j['payments'])): ?><tr><td colspan="5" class="text-center text-muted py-5">Aucun paiement enregistré.</td></tr><?php endif; ?>
  </tbody></table></div>
</div></div>

<div class="tab-pane fade" id="tab-info"><form id="invHeader" class="cardx p-4" novalidate>
  <div class="section-title mb-3"><h4 class="mb-0">Informations et conditions</h4><button class="btn btn-primary" type="submit"><i class="bi bi-check2"></i> Enregistrer</button></div>
  <div class="row g-3">
    <div class="col-md-4"><label class="form-label">Référence client</label><input class="form-control" name="ref_client" maxlength="255" value="<?=h($d['ref_client']??'')?>"></div>
    <div class="col-md-4"><label class="form-label">Date de facture</label><input type="date" class="form-control" name="date_invoice" value="<?=h($d['date_invoice']??'')?>" <?=empty($can['edit_lines'])?'disabled title="Modifiable uniquement en brouillon"':'required'?>></div>
    <div class="col-md-4"><label class="form-label">Échéance de paiement</label><input type="date" class="form-control" name="date_due" value="<?=h($d['date_due']??'')?>"><div class="invalid-feedback">L’échéance doit être postérieure à la date de facture.</div></div>
    <div class="col-md-6"><label class="form-label">Conditions de règlement</label><select class="form-select" name="fk_payment_term"><option value="">—</option><?=$opt($set['payment_terms']??[],$d['fk_payment_term']??0)?></select></div>
    <div class="col-md-6"><label class="form-label">Mode de règlement</label><select class="form-select" name="fk_payment_mode"><option value="">—</option><?=$opt($set['payment_modes']??[],$d['fk_payment_mode']??0)?></select></div>
    <div class="col-md-6"><label class="form-label">Note publique <small class="text-muted">(imprimée sur la facture)</small></label><textarea class="form-control" rows="5" name="note_public"><?=h($d['note_public']??'')?></textarea></div>
    <div class="col-md-6"><label class="form-label">Note privée</label><textarea class="form-control" rows="5" name="note_private"><?=h($d['note_private']??'')?></textarea></div>
  </div>
</form></div>

<div class="tab-pane fade" id="tab-linked"><div class="row g-3">
  <div class="col-lg-6"><div class="cardx p-4 h-100"><h4><i class="bi bi-diagram-2"></i> Origine</h4>
    <?php foreach($j['origin']??[] as $o): ?><a class="linked-doc" href="<?=h($o['url'])?>"><div><strong><?=h($o['ref'])?></strong><div class="small text-muted"><?=h($o['kind'])?></div></div><strong><?=money($o['total_ttc'])?></strong></a><?php endforeach; ?>
    <?php if(empty($j['origin'])): ?><div class="empty-state">Facture créée directement (pas de devis/commande lié).</div><?php endif; ?></div></div>
  <div class="col-lg-6"><div class="cardx p-4 h-100"><h4><i class="bi bi-person-exclamation"></i> Autres factures ouvertes du client</h4>
    <?php $sum=0; foreach($j['other_open']??[] as $o): $sum+=$o['remaining']; ?><a class="linked-doc" href="object.php?type=invoice&id=<?=(int)$o['id']?>"><div><strong><?=h($o['ref'])?></strong><div class="small"><?=tw_badge($o['status_info'])?> <span class="text-muted">éch. <?=tw_date($o['due'])?></span></div></div><strong><?=money($o['remaining'])?></strong></a><?php endforeach; ?>
    <?php if(empty($j['other_open'])): ?><div class="empty-state">Aucune autre facture ouverte.</div><?php else: ?><div class="text-end mt-2 fw-bold">Encours total client : <?=money($sum+$d['remaining'])?></div><?php endif; ?></div></div>
</div></div>

<div class="tab-pane fade" id="tab-files"><div class="cardx p-4"><div class="section-title"><h4>Documents</h4><button class="btn btn-primary" data-tw-action="generate_pdf" data-tw-params="<?=tw_json_attr(['type'=>'invoice','id'=>$id])?>" data-tw-reload><i class="bi bi-filetype-pdf"></i> Régénérer le PDF</button></div>
  <div class="document-grid mt-3"><?php foreach($j['documents']??[] as $f): ?><a target="_blank" rel="noopener" class="document-card" href="<?=h($f['url'])?>"><i class="bi bi-file-earmark-pdf"></i><div><strong><?=h($f['name'])?></strong><div class="small text-muted"><?=number_format(((int)$f['size'])/1024,1)?> Ko · <?=h(substr($f['modified'],0,16))?></div></div><i class="bi bi-download ms-auto"></i></a><?php endforeach; ?>
  <?php if(empty($j['documents'])): ?><div class="empty-state w-100">Aucun document généré.</div><?php endif; ?></div></div></div>

<div class="tab-pane fade" id="tab-activity"><div class="row g-3"><div class="col-lg-8"><div class="cardx p-4"><h4>Historique</h4><div class="timeline">
  <?php foreach($j['events']??[] as $e): ?><div class="timeline-item"><div class="timeline-dot"></div><div><strong><?=h($e['label']??'Action')?></strong><div class="small text-muted"><?=h($e['datec']??$e['datep']??'')?></div><?php if(!empty($e['note_private'])||!empty($e['note_public'])): ?><div class="mt-1"><?=h($e['note_private']?:$e['note_public'])?></div><?php endif; ?></div></div><?php endforeach; ?>
  <?php if(empty($j['events'])): ?><div class="empty-state">Aucune activité liée.</div><?php endif; ?></div></div></div>
  <div class="col-lg-4"><div class="cardx p-4"><h4>Note / tâche</h4>
    <label class="form-label" for="noteText">Note</label><textarea id="noteText" class="form-control mb-2" rows="4"></textarea><div class="invalid-feedback mb-2">Saisis une note.</div>
    <button class="btn btn-primary w-100 mb-4" onclick="saveNote('invoice',<?=$id?>)">Ajouter la note</button>
    <label class="form-label" for="taskLabel">Tâche</label><input id="taskLabel" class="form-control mb-2" value="Relancer <?=h($d['ref'])?> — <?=h($d['thirdparty']??'')?>"><input id="taskDate" type="date" class="form-control mb-2" min="<?=date('Y-m-d')?>" value="<?=date('Y-m-d',strtotime('+3 days'))?>"><textarea id="taskNote" class="form-control mb-2" rows="3" placeholder="Détail">Reste dû : <?=money($d['remaining'])?></textarea>
    <button class="btn btn-success w-100" onclick="createTask('invoice',<?=$id?>)">Créer la tâche</button>
  </div></div></div></div>
</div>

<?php if(!empty($can['edit_lines'])): ?>
<div class="modal fade" id="lineModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-centered"><form class="modal-content" id="lineForm" novalidate>
  <div class="modal-header"><h5 class="modal-title" id="lineTitle">Ligne</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><input type="hidden" name="lineid">
    <div class="mb-3"><label class="form-label">Description <span class="text-danger">*</span></label><textarea name="description" class="form-control" rows="4" required></textarea></div>
    <div class="row g-3">
      <div class="col-md-3"><label class="form-label">Quantité</label><input name="qty" type="number" step="0.001" min="0.001" class="form-control" required></div>
      <div class="col-md-3"><label class="form-label">PU HT</label><input name="subprice" type="number" step="0.01" class="form-control" required></div>
      <div class="col-md-3"><label class="form-label">TVA %</label><select name="tva_tx" class="form-select"><option>8.1</option><option>2.6</option><option>3.8</option><option>0</option></select></div>
      <div class="col-md-3"><label class="form-label">Remise %</label><input name="remise_percent" type="number" step="0.01" min="0" max="100" class="form-control"></div>
    </div>
    <div class="line-preview mt-3 text-end text-muted"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Annuler</button><button class="btn btn-primary" type="submit">Enregistrer</button></div>
</form></div></div>
<?php endif;
layout_end("
const INV_ID=".$id.";
TW.bindForm('#invHeader','invoice_update_header',{extra:{id:INV_ID},reload:true,validate:f=>{const a=f.date_invoice.value,b=f.date_due.value;if(a&&b&&b<a){f.date_due.classList.add('is-invalid');return 'L’échéance doit être postérieure à la date de facture.';}}});
const lf=document.getElementById('lineForm');
if(lf){
  const lm=new bootstrap.Modal('#lineModal');
  const prev=()=>{const q=+lf.qty.value||0,p=+lf.subprice.value||0,r=+lf.remise_percent.value||0,t=+lf.tva_tx.value||0;const ht=q*p*(1-r/100);lf.querySelector('.line-preview').innerHTML='Total HT <b>'+TW.money(ht)+'</b> · TTC '+TW.money(ht*(1+t/100));};
  lf.addEventListener('input',prev);
  window.openLine=(l)=>{lf.reset();lf.classList.remove('was-validated');document.getElementById('lineTitle').textContent=l?'Modifier la ligne':'Ajouter une ligne';
    lf.lineid.value=l?l.rowid:'';lf.description.value=l?(l.description||l.product_label||''):'';lf.qty.value=l?(+l.qty):1;lf.subprice.value=l?(+l.subprice):'';
    const t=l?String(+l.tva_tx):'8.1';if(![...lf.tva_tx.options].some(o=>o.value===t))lf.tva_tx.add(new Option(t,t));lf.tva_tx.value=t;lf.remise_percent.value=l?(+l.remise_percent||0):0;prev();lm.show();};
  lf.addEventListener('submit',async e=>{e.preventDefault();if(!lf.checkValidity()){lf.classList.add('was-validated');return;}
    const d=Object.fromEntries(new FormData(lf));d.id=INV_ID;const j=await TW.busy(e.submitter,()=>TW.api(d.lineid?'invoice_line_update':'invoice_line_add',d,true));
    TW.toast(j.message||j.error,!!j.ok);if(j.ok){lm.hide();setTimeout(()=>location.reload(),500);}});
}
const tb=h=>document.querySelector('#invTabs [data-bs-target=\"'+h+'\"]');
if(location.hash&&tb(location.hash))bootstrap.Tab.getOrCreateInstance(tb(location.hash)).show();
document.querySelectorAll('#invTabs [data-bs-toggle=pill]').forEach(b=>b.addEventListener('shown.bs.tab',e=>history.replaceState(null,'',e.target.dataset.bsTarget)));
");
