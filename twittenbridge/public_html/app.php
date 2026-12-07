<?php
/** Twitten — socle des pages connectées au Bridge Dolibarr (V12). */
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }

function tw_config(){
  $candidates=[dirname(__DIR__).'/software_data/twitten/config/config.php', dirname(__DIR__).'/private/twitten/config/config.php', __DIR__.'/.twitten_private/config/config.php'];
  foreach($candidates as $f){ if(is_file($f)){ $c=include $f; if(is_array($c)) return $c; } }
  return ['dolibarr_url'=>'https://crm.mv-3pro.ch','bridge_url'=>'https://crm.mv-3pro.ch/custom/twittenbridge/api/api.php','bridge_key'=>''];
}

function tw_bridge($action,$params=[],$post=false,$timeout=30){
  $cfg=tw_config(); $url=$cfg['bridge_url']??''; if(strpos($url,'api.php')===false) $url=rtrim($url,'/').'/api/api.php';
  $key=$cfg['bridge_key']??$cfg['api_key']??$cfg['key']??'';
  if($url==='' || $key==='') return ['ok'=>false,'error'=>'Bridge non configuré : renseignez bridge_url et bridge_key dans config.php.','code'=>'config'];
  if(!function_exists('curl_init')) return ['ok'=>false,'error'=>'Extension PHP cURL absente sur le serveur Twitten.','code'=>'curl'];
  unset($params['key']);
  $params=array_merge(['action'=>$action,'key'=>$key],$params);
  $ch=curl_init();
  if($post){ curl_setopt($ch,CURLOPT_URL,$url); curl_setopt($ch,CURLOPT_POST,1); curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($params)); }
  else { curl_setopt($ch,CURLOPT_URL,$url.'?'.http_build_query($params)); }
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>max(5,(int)$timeout),CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_HTTPHEADER=>['Accept: application/json']]);
  $raw=curl_exec($ch); $err=curl_error($ch); $errno=curl_errno($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  $json=json_decode((string)$raw,true);
  if(is_array($json)) return $json;
  // Réponse non JSON : on explique la cause probable au lieu d'un message technique.
  if($errno===28) $msg='Le Bridge Dolibarr n’a pas répondu à temps ('.(int)$timeout.' s). L’opération a peut-être abouti : rechargez avant de réessayer.';
  elseif($err) $msg='Bridge Dolibarr injoignable : '.$err;
  elseif($code===403) $msg='Clé API refusée par le Bridge (vérifiez bridge_key).';
  elseif($code===404) $msg='Bridge introuvable à l’adresse configurée (bridge_url) — module Twitten Bridge installé ?';
  elseif($code>=500) $msg='Erreur serveur côté Dolibarr (HTTP '.$code.'). Consultez le journal Dolibarr (dolibarr.log).';
  elseif(stripos((string)$raw,'<html')!==false) $msg='Le Bridge a renvoyé une page HTML (HTTP '.$code.') au lieu de données : mettez à jour le module Twitten Bridge (V12).';
  else $msg='Réponse du Bridge illisible (HTTP '.$code.').';
  error_log('[twitten] bridge '.$action.' : '.$msg.' | '.substr((string)$raw,0,300));
  return ['ok'=>false,'error'=>$msg,'code'=>'bridge_http_'.$code];
}

/* ------------------------------------------------------------ sécurité */
function tw_csrf_token(){ if(empty($_SESSION['tw_csrf'])) $_SESSION['tw_csrf']=bin2hex(random_bytes(32)); return $_SESSION['tw_csrf']; }
function tw_csrf_check($token){ return !empty($_SESSION['tw_csrf']) && is_string($token) && hash_equals($_SESSION['tw_csrf'],$token); }

/* ------------------------------------------------------------ formatage */
function h($v){ return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
/** Format suisse : 1'234.50 CHF */
function money($v,$cur='CHF'){ return number_format((float)$v,2,'.',"'").($cur?' '.$cur:''); }
function tw_date($d){ if(!$d) return '—'; $t=strtotime(substr((string)$d,0,10)); return $t?date('d.m.Y',$t):h($d); }
function tw_pct($v,$signed=false){ if($v===null||$v==='') return '—'; $v=(float)$v; return ($signed&&$v>0?'+':'').number_format($v,1,'.',"'").' %'; }
function tw_badge($info){ $info=$info?:['label'=>'—','class'=>'secondary']; return '<span class="badge rounded-pill text-bg-'.h($info['class']??'secondary').'">'.h($info['label']??'').'</span>'; }
function tw_json_attr($v){ return h(json_encode($v,JSON_UNESCAPED_UNICODE)); }
/** Construit une URL de la page courante en conservant les filtres. */
function tw_qs(array $override=[]){ $q=array_merge($_GET,$override); foreach($q as $k=>$v) if($v===''||$v===null) unset($q[$k]); return '?'.http_build_query($q); }
function tw_get($k,$default=''){ $v=$_GET[$k]??$default; return is_string($v)?trim($v):$default; }
function tw_date_get($k,$default=''){ $v=tw_get($k,$default); return preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)?$v:$default; }

/** Périodes rapides partagées par Finance / listes. */
function tw_period_presets(){
  $y=(int)date('Y'); $m=(int)date('n'); $q=(int)ceil($m/3); $qs=sprintf('%04d-%02d-01',$y,($q-1)*3+1);
  $pq=$q===1?[$y-1,4]:[$y,$q-1]; $pqs=sprintf('%04d-%02d-01',$pq[0],($pq[1]-1)*3+1);
  return [
    'month'=>['Ce mois',date('Y-m-01'),date('Y-m-d')],
    'last_month'=>['Mois précédent',date('Y-m-01',strtotime('first day of last month')),date('Y-m-t',strtotime('last day of last month'))],
    'quarter'=>['Trimestre en cours',$qs,date('Y-m-d')],
    'last_quarter'=>['Trimestre précédent',$pqs,date('Y-m-t',strtotime($pqs.' +2 months'))],
    'year'=>['Année en cours',$y.'-01-01',date('Y-m-d')],
    'last_year'=>['Année '.($y-1),($y-1).'-01-01',($y-1).'-12-31'],
    '12m'=>['12 derniers mois',date('Y-m-01',strtotime('-11 months')),date('Y-m-d')],
  ];
}

function tw_pagination($page,$limit,$total){
  $pages=max(1,(int)ceil($total/$limit)); if($pages<=1) return '';
  $out='<nav class="d-flex justify-content-between align-items-center mt-3"><small class="text-muted">Page '.$page.' / '.$pages.' · '.$total.' éléments</small><ul class="pagination pagination-sm mb-0">';
  $out.='<li class="page-item'.($page<=1?' disabled':'').'"><a class="page-link" href="'.h(tw_qs(['page'=>$page-1])).'">‹</a></li>';
  for($i=max(1,$page-2);$i<=min($pages,$page+2);$i++) $out.='<li class="page-item'.($i===$page?' active':'').'"><a class="page-link" href="'.h(tw_qs(['page'=>$i])).'">'.$i.'</a></li>';
  $out.='<li class="page-item'.($page>=$pages?' disabled':'').'"><a class="page-link" href="'.h(tw_qs(['page'=>$page+1])).'">›</a></li></ul></nav>';
  return $out;
}

function tw_warnings($j){
  if(empty($j['ok'])) return '<div class="alert alert-danger d-flex gap-2 align-items-start"><i class="bi bi-exclamation-octagon fs-5"></i><div><b>Le Bridge Dolibarr a renvoyé une erreur.</b><div>'.h($j['error']??'Erreur inconnue').'</div><a href="bridge-test.php" class="small">Lancer le test du Bridge</a></div></div>';
  if(!empty($j['warnings'])) return '<div class="alert alert-warning small"><i class="bi bi-info-circle"></i> Données partielles : '.h(implode(' · ',array_slice($j['warnings'],0,3))).'</div>';
  return '';
}

/* ------------------------------------------------------------ layout */
function tw_nav(){
  return [
    'Pilotage'=>[['index.php','speedometer2','Tableau de bord'],['finance.php','bank','Finance & trésorerie'],['stats.php','graph-up-arrow','Statistiques']],
    'Banque'=>[['bank-import.php','cloud-arrow-up','Import camt.054'],['reconciliation.php','check2-square','Rapprochement bancaire']],
    'Ventes'=>[['propals.php','file-earmark-text','Devis'],['invoices.php','receipt','Factures clients'],['clients.php','people','Clients']],
    'Achats'=>[['supplier-invoices.php','truck','Factures fournisseurs']],
    'Outils'=>[['smart-actions.php','lightning-charge','Actions intelligentes'],['ai-center.php','stars','Centre IA'],['automation-center.php','robot','Autonomie'],['bridge-test.php','plug','Test Bridge']],
  ];
}

function layout_start($title='Twitten',$opts=[]){
  $current=basename($_SERVER['SCRIPT_NAME']??'');
  $active=$opts['active']??$current;
  $subtitle=$opts['subtitle']??'Interface moderne connectée à Dolibarr';
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h(strip_tags($title))?> · Twitten</title>
<meta name="tw-csrf" content="<?=h(tw_csrf_token())?>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet"><link href="assets/twitten.css?v=12" rel="stylesheet">
<?php if(!empty($opts['charts'])): ?><script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.js"></script><?php endif; ?>
</head><body><div id="toastZone" class="position-fixed top-0 end-0 p-3" style="z-index:2000"></div><div class="tw-layout"><aside class="tw-side" aria-label="Navigation"><div class="brand"><i class="bi bi-gem"></i> Twitten</div><nav>
<?php foreach(tw_nav() as $section=>$items): ?><div class="tw-nav-section"><?=h($section)?></div><?php foreach($items as $it): ?><a href="<?=h($it[0])?>" class="<?=$active===$it[0]?'active':''?>"<?=$active===$it[0]?' aria-current="page"':''?>><i class="bi bi-<?=h($it[1])?>"></i> <?=h($it[2])?></a><?php endforeach; endforeach; ?>
</nav></aside><div class="tw-backdrop" onclick="document.body.classList.remove('nav-open')"></div><main class="tw-main"><div class="tw-top"><div class="d-flex align-items-center gap-3"><button id="twNavToggle" class="btn btn-light d-lg-none" aria-label="Menu"><i class="bi bi-list fs-4"></i></button><div><h1><?=h($title)?></h1><p class="text-muted mb-0"><?=h($subtitle)?></p></div></div><div class="position-relative tw-search-wrap"><input id="globalSearch" class="form-control form-control-lg search" placeholder="Rechercher client, facture, devis… ( / )" autocomplete="off" aria-label="Recherche globale"><div id="searchBox" class="searchbox d-none"></div></div></div>
<?php }

/** $js : script de page exécuté après Bootstrap + twitten.js (TW disponible). */
function layout_end($js=''){ ?><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/twitten.js?v=12"></script><?php if($js): ?><script><?=$js?></script><?php endif; ?></main></div></body></html><?php }
