<?php require_once __DIR__.'/app.php'; header('Content-Type:text/plain; charset=utf-8');
// Diagnostic : chaque action du Bridge utilisée par Twitten, avec statut et extrait de réponse.
$tests=['ping'=>[],'dashboard'=>[],'list'=>['type'=>'propals','limit'=>3],'search'=>['q'=>'AZ'],
  'finance_settings'=>[],'finance_overview'=>['scope'=>'summary'],'invoice_list'=>['status'=>'late','limit'=>2],
  'supplier_invoice_list'=>['status'=>'open','limit'=>2],'propal_list'=>['status'=>'open','limit'=>2],'stats_overview'=>['year'=>date('Y')]];
$fail=0;
foreach($tests as $a=>$p){ $t=microtime(true); $r=tw_bridge($a,$p); $ms=round((microtime(true)-$t)*1000);
  $ok=!empty($r['ok']); if(!$ok) $fail++;
  echo ($ok?'[OK]  ':'[ERR] ').str_pad($a,24).str_pad($ms.' ms',9).($ok?'':($r['error']??''))."\n";
  if(!empty($r['warnings'])) echo "      avertissements : ".implode(' | ',$r['warnings'])."\n";
}
echo "\n".($fail?"$fail action(s) en erreur. Si finance_* échoue : copier le dossier twittenbridge V11 dans htdocs/custom/ de Dolibarr.\n":"Tout est opérationnel.\n");
if(isset($_GET['verbose'])) foreach(['ping'=>[],'finance_overview'=>['scope'=>'summary']] as $a=>$p){ echo "\n=== $a ===\n".json_encode(tw_bridge($a,$p),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n"; }
