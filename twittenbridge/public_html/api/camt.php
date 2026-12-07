<?php
/**
 * Application d'un import camt.054 (étape 3).
 * Les montants, dates, références viennent UNIQUEMENT de la session (fichier lu côté serveur) :
 * le navigateur ne transmet que les décisions (clé, action, facture, écriture bancaire).
 */
require_once __DIR__.'/../app.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function tw_camt_out(array $a, int $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') tw_camt_out(['ok' => false, 'error' => 'Méthode POST obligatoire'], 405);
if (!tw_csrf_check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? ''))) tw_camt_out(['ok' => false, 'error' => 'Session expirée ou jeton de sécurité invalide : rechargez la page.'], 419);

$importId = (string) ($_POST['import'] ?? '');
if (!preg_match('/^[a-f0-9]{16}$/', $importId) || empty($_SESSION['tw_camt'][$importId])) tw_camt_out(['ok' => false, 'error' => 'Import expiré : téléversez à nouveau le fichier (les lignes déjà traitées seront reconnues).'], 410);
$imp = $_SESSION['tw_camt'][$importId];

$decisions = json_decode((string) ($_POST['decisions'] ?? ''), true);
if (!is_array($decisions)) tw_camt_out(['ok' => false, 'error' => 'Décisions illisibles'], 400);
if (!$decisions) tw_camt_out(['ok' => false, 'error' => 'Aucune ligne sélectionnée'], 422);
$accountId = (int) ($_POST['account_id'] ?? 0); if (!$accountId) tw_camt_out(['ok' => false, 'error' => 'Compte bancaire obligatoire', 'field' => 'account_id'], 422);
$modeId = (int) ($_POST['mode_id'] ?? 0); if (!$modeId) tw_camt_out(['ok' => false, 'error' => 'Mode de règlement obligatoire', 'field' => 'mode_id'], 422);
$releve = trim((string) ($_POST['releve'] ?? ''));
if ($releve !== '' && !preg_match('/^[A-Za-z0-9._\-\/ ]{1,50}$/', $releve)) tw_camt_out(['ok' => false, 'error' => 'N° de relevé invalide', 'field' => 'releve'], 422);

$byKey = [];
foreach ($imp['parsed']['entries'] as $e) $byKey[$e['key']] = $e;
$payload = []; $seen = [];
foreach ($decisions as $d) {
  if (!is_array($d)) continue;
  $key = (string) ($d['key'] ?? ''); $act = (string) ($d['action'] ?? '');
  if (!isset($byKey[$key])) tw_camt_out(['ok' => false, 'error' => 'Ligne inconnue dans cet import : rechargez la page.'], 422);
  if (!in_array($act, ['pay', 'reconcile', 'ignore'], true)) continue;
  if (isset($seen[$key])) continue; $seen[$key] = true;
  if ($act === 'pay' && (int) ($d['invoice_id'] ?? 0) <= 0) tw_camt_out(['ok' => false, 'error' => 'Ligne '.$byKey[$key]['line'].' : facture à encaisser manquante'], 422);
  if ($act === 'reconcile' && (int) ($d['bank_line_id'] ?? 0) <= 0) tw_camt_out(['ok' => false, 'error' => 'Ligne '.$byKey[$key]['line'].' : écriture à rapprocher manquante'], 422);
  $payload[] = $byKey[$key] + ['action' => $act, 'invoice_id' => (int) ($d['invoice_id'] ?? 0), 'bank_line_id' => (int) ($d['bank_line_id'] ?? 0)];
}
if (!$payload) tw_camt_out(['ok' => false, 'error' => 'Aucune ligne à traiter'], 422);

// Session libérée pendant l'appel (long) au Bridge pour ne pas bloquer les autres onglets
session_write_close();
$j = tw_bridge('camt_apply', ['entries' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'account_id' => $accountId, 'mode_id' => $modeId, 'reconcile' => (int) ($_POST['reconcile'] ?? 0) === 1 ? 1 : 0, 'releve' => $releve], true, 120);
@session_start();
if (!empty($j['results'])) {
  $prev = $_SESSION['tw_camt'][$importId]['results']['results'] ?? [];
  $merged = array_column($prev, null, 'key');
  foreach ($j['results'] as $r) $merged[$r['key']] = $r;
  $_SESSION['tw_camt'][$importId]['results'] = ['time' => time(), 'results' => array_values($merged), 'summary' => $j['summary'] ?? []];
}
if (empty($j['ok']) && empty($j['results']) && empty($j['error'])) $j['error'] = 'Le Bridge n’a pas confirmé l’opération : rechargez la page pour voir l’état réel avant de réessayer.';
tw_camt_out($j);
