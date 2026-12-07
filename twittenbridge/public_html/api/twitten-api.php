<?php
/**
 * Proxy navigateur -> Bridge Dolibarr (V12).
 * - Seules les actions listées ici passent (la clé API reste côté serveur).
 * - Les écritures exigent POST + jeton CSRF de session (en-tête X-CSRF-Token).
 */
require_once __DIR__.'/../app.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const TW_READ_ACTIONS = ['ping','dashboard','list','detail','search','propal_cockpit','propal_detail','invoice_detail',
  'finance_overview','finance_settings','stats_overview','invoice_list','supplier_invoice_list','propal_list','invoice_cockpit','bank_unreconciled'];
const TW_WRITE_ACTIONS = ['add_note','create_task','prepare_reminder','generate_pdf',
  'propal_line_add','propal_line_update','propal_line_delete','propal_line_move','propal_line_duplicate',
  'propal_update_header','propal_update_extrafields','propal_status_action',
  'invoice_line_add','invoice_line_update','invoice_line_delete',
  'invoice_payment_add','invoice_status_action','invoice_update_header','bank_reconcile','bank_unreconcile'];

function tw_api_out(array $a, int $code=200){ http_response_code($code); echo json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }

$action=(string)($_GET['action']??$_POST['action']??'dashboard');
if(!preg_match('/^[a-z0-9_]{1,40}$/',$action)) tw_api_out(['ok'=>false,'error'=>'Action invalide'],400);
$post=($_SERVER['REQUEST_METHOD']??'GET')==='POST';
$isWrite=in_array($action,TW_WRITE_ACTIONS,true);

if(!$isWrite && !in_array($action,TW_READ_ACTIONS,true)) tw_api_out(['ok'=>false,'error'=>'Action non autorisée : '.$action],400);
if($isWrite){
  if(!$post) tw_api_out(['ok'=>false,'error'=>'Méthode POST obligatoire'],405);
  $token=$_SERVER['HTTP_X_CSRF_TOKEN']??($_POST['_csrf']??'');
  if(!tw_csrf_check($token)) tw_api_out(['ok'=>false,'error'=>'Session expirée ou jeton de sécurité invalide : recharge la page.'],419);
}

$params=$post?$_POST:$_GET;
unset($params['action'],$params['key'],$params['_csrf']);
$res=tw_bridge($action,$params,$post);
tw_api_out($res);
