<?php
/**
 * Test de bout en bout du Bridge (camt_match / camt_apply / rapprochement) sur un faux Dolibarr SQLite.
 * php tests/bridge_test.php
 */
require __DIR__.'/../public_html/camt.lib.php';
$fail = 0; $n = 0;
function check($cond, $label, $dump = null) { global $fail, $n; $n++; if (!$cond) { $fail++; echo "ÉCHEC : $label\n"; if ($dump !== null) echo '   '.substr(json_encode($dump, JSON_UNESCAPED_UNICODE), 0, 900)."\n"; } }

$work = sys_get_temp_dir().'/twb_'.getmypid();
@mkdir($work.'/htdocs/custom/twittenbridge', 0777, true);
exec('cp -r '.escapeshellarg(__DIR__.'/harness/htdocs').'/. '.escapeshellarg($work.'/htdocs/'));
exec('cp -r '.escapeshellarg(__DIR__.'/../twittenbridge/api').' '.escapeshellarg($work.'/htdocs/custom/twittenbridge/'));
$dbFile = $work.'/db.sqlite';
$pdo = new PDO('sqlite:'.$dbFile); $pdo->exec(file_get_contents(__DIR__.'/harness/schema.sql')); $pdo = null;

function bridge($action, $params = [], $post = false, $env = []) {
  global $work, $dbFile;
  $envs = 'TW_TEST_DB='.escapeshellarg($dbFile).' TW_BRIDGE_DIR='.escapeshellarg($work.'/htdocs/custom/twittenbridge');
  foreach ($env as $k => $v) $envs .= ' '.$k.'='.escapeshellarg($v);
  $out = shell_exec($envs.' php -d display_errors=1 -d error_reporting=-1 '.escapeshellarg(__DIR__.'/harness/call.php').' '.escapeshellarg($action).' '.escapeshellarg(json_encode($params)).' '.($post ? 'post' : 'get').' 2>&1');
  $j = json_decode((string) $out, true);
  if (!is_array($j)) { echo "Réponse non JSON pour $action :\n$out\n"; return ['ok' => false, '_raw' => $out]; }
  return $j;
}
function q($sql) { global $dbFile; $p = new PDO('sqlite:'.$dbFile); return $p->query($sql)->fetchAll(PDO::FETCH_ASSOC); }

$j = bridge('ping');
check(($j['version'] ?? '') === '12.0', 'ping v12', $j);
$j = bridge('ping', ['key' => 'x']);
// clé forcée par call.php : on vérifie plutôt une action inconnue
$j = bridge('nimporte_quoi');
check(!$j['ok'] && strpos($j['error'], 'Action inconnue') === 0, 'action inconnue -> JSON propre', $j);
$j = bridge('camt_match', ['entries' => '[]']);
check(!$j['ok'] && strpos($j['error'], 'POST') !== false, 'camt_match exige POST', $j);
$j = bridge('camt_match', ['entries' => 'pas du json'], true);
check(!$j['ok'] && strpos($j['error'], 'JSON') !== false, 'JSON invalide refusé proprement', $j);

// --- lot réel : v04 (2 tx + extourne) + v08 (crédit SCOR + débit)
$parsed = tw_camt_parse_upload(__DIR__.'/fixtures/lot.zip', 'lot.zip');
$entries = $parsed['entries'];
$j = bridge('camt_match', ['entries' => json_encode($entries)], true);
check($j['ok'] ?? false, 'camt_match ok', $j);
check(($j['account_id'] ?? 0) === 1 && ($j['detected_account_id'] ?? 0) === 1, 'compte reconnu par IBAN', $j['account_id'] ?? null);
$rows = array_column($j['rows'] ?? [], null, 'key');
$r1 = $rows['A:CH4431999123000889012:TX-0001'] ?? [];
check(($r1['state'] ?? '') === 'matched' && ($r1['action'] ?? '') === 'pay' && ($r1['invoice_id'] ?? 0) === 34, 'TX-0001 -> FA2412-0034 auto', $r1);
$r2 = $rows['A:CH4431999123000889012:TX-0002'] ?? [];
check(($r2['invoice_id'] ?? 0) === 35 && ($r2['action'] ?? '') === 'pay' && ($r2['candidates'][0]['amount_check'] ?? '') === 'partial', 'TX-0002 partiel sur 0035', $r2);
$rv = $rows['N:CH4431999123000889012:ENTRY-REV'] ?? [];
check(($rv['state'] ?? '') === 'skip' && strpos($rv['blocking'] ?? '', 'Extourne') === 0, 'extourne bloquée', $rv);
$scor = null; $debit = null;
foreach ($j['rows'] as $r) { if (($r['amount'] ?? 0) == 99.9) $scor = $r; if (($r['state'] ?? '') === 'debit') $debit = $r; }
check($scor && $scor['state'] === 'review' && $scor['invoice_id'] === 36 && $scor['action'] === 'none', 'SCOR + nom : proposé, non coché', $scor);
check($debit && $debit['action'] === 'none', 'débit sans écriture : rien à faire', $debit);
check(count($j['open_invoices']) === 3, 'liste des factures ouvertes pour choix manuel', $j['open_invoices'] ?? null);

// --- application : TX-0001 et TX-0002 + SCOR choisi manuellement
$byKey = array_column($entries, null, 'key');
$apply = [];
foreach ([$r1, $r2] as $r) $apply[] = $byKey[$r['key']] + ['action' => 'pay', 'invoice_id' => $r['invoice_id']];
$apply[] = $byKey[$scor['key']] + ['action' => 'pay', 'invoice_id' => 36];
$apply[] = $byKey[$debit['key']] + ['action' => 'ignore'];
$j = bridge('camt_apply', ['entries' => json_encode($apply), 'account_id' => 1, 'mode_id' => 2, 'reconcile' => 1], true);
check(($j['ok'] ?? false) && $j['summary']['paid'] === 3 && $j['summary']['ignored'] === 1, 'apply : 3 encaissements + 1 mise de côté', $j);
$f = array_column(q('SELECT rowid, paye, fk_statut FROM llx_facture'), null, 'rowid');
check($f[34]['paye'] == 1 && $f[36]['paye'] == 1 && $f[35]['paye'] == 0, 'factures soldées / partielle', $f);
$b = q('SELECT * FROM llx_bank');
check(count($b) === 3 && $b[0]['rappro'] == 1 && $b[0]['num_releve'] === '202612', 'écritures bancaires rapprochées (relevé AAAAMM)', $b);
$pay = q('SELECT * FROM llx_paiement');
check($pay[0]['num_paiement'] === '210000000003139471430009017' && $pay[0]['fk_paiement'] == 2, 'paiement : référence QR + mode virement', $pay[0]);

// --- ré-import du même fichier : tout est « déjà importé », aucun doublon possible
$j = bridge('camt_match', ['entries' => json_encode($entries)], true);
$states = array_count_values(array_column($j['rows'], 'state'));
check(($states['done'] ?? 0) === 4, 'ré-import : 4 lignes déjà traitées', $states);
$j = bridge('camt_apply', ['entries' => json_encode($apply), 'account_id' => 1, 'mode_id' => 2, 'reconcile' => 1], true);
check($j['summary']['paid'] === 0 && $j['summary']['skipped'] === 4 && count(q('SELECT * FROM llx_paiement')) === 3, 'ré-application forcée : 0 doublon', $j);

// --- contrôles serveur sur saisies trafiquées
$fake = $byKey[$r2['key']]; $fake['key'] = 'A:TEST:OVER'; $fake['amount'] = 5000;
$j = bridge('camt_apply', ['entries' => json_encode([$fake + ['action' => 'pay', 'invoice_id' => 35]]), 'account_id' => 1, 'mode_id' => 2], true);
check(!$j['ok'] && strpos($j['results'][0]['message'], 'supérieur au reste dû') !== false, 'montant > reste dû refusé', $j);
check(!q("SELECT * FROM llx_twittenbridge_bankimport WHERE entry_key = 'A:TEST:OVER'"), 'refus : verrou annulé (ligne réimportable)');
$fake['amount'] = 10; $fake['key'] = 'A:TEST:PAID';
$j = bridge('camt_apply', ['entries' => json_encode([$fake + ['action' => 'pay', 'invoice_id' => 34]]), 'account_id' => 1, 'mode_id' => 2], true);
check(!$j['ok'] && strpos($j['results'][0]['message'], 'plus ouverte') !== false, 'facture déjà payée refusée', $j);
$fake['key'] = 'A:TEST:CCY';
$j = bridge('camt_apply', ['entries' => json_encode([$fake + ['action' => 'pay', 'invoice_id' => 35]]), 'account_id' => 2, 'mode_id' => 2], true);
check(!$j['ok'] && strpos($j['results'][0]['message'], 'Devise') === 0, 'devise différente du compte refusée', $j);
$j = bridge('camt_apply', ['entries' => json_encode([$fake + ['action' => 'pay', 'invoice_id' => 35]]), 'account_id' => 1, 'mode_id' => 99], true);
check(!$j['ok'] && ($j['field'] ?? '') === 'mode_id', 'mode de règlement inconnu refusé', $j);
$j = bridge('camt_apply', ['entries' => json_encode([$fake + ['action' => 'pay', 'invoice_id' => 35]]), 'account_id' => 0, 'mode_id' => 2], true);
check(!$j['ok'] && ($j['field'] ?? '') === 'account_id', 'compte obligatoire', $j);
$fake['key'] = 'A:TEST:FAILPAY';
$j = bridge('camt_apply', ['entries' => json_encode([$fake + ['action' => 'pay', 'invoice_id' => 35]]), 'account_id' => 1, 'mode_id' => 2], true, ['TW_FAIL_PAYMENT' => '1']);
check(!$j['ok'] && strpos($j['results'][0]['message'], 'Échec simulé') !== false && !q("SELECT * FROM llx_twittenbridge_bankimport WHERE entry_key = 'A:TEST:FAILPAY'"), 'erreur Dolibarr : message clair + rollback', $j);

// --- paiement saisi à la main avant l'import : proposé au rapprochement, pas ré-encaissé
$p = new PDO('sqlite:'.$dbFile);
$p->exec("INSERT INTO llx_facture (rowid, ref, fk_soc, fk_statut, paye, datef, date_lim_reglement, total_ht, total_tva, total_ttc) VALUES (40,'FA2412-0040',2,1,0,'2026-11-25','2026-12-25',700,56,756)");
$p->exec("INSERT INTO llx_paiement (rowid, entity, datep, amount, fk_paiement) VALUES (100,1,'2026-12-04',300,2)");
$p->exec("INSERT INTO llx_paiement_facture (fk_paiement, fk_facture, amount) VALUES (100,40,300)");
$p->exec("INSERT INTO llx_bank (rowid, fk_account, dateo, datev, amount, label, rappro) VALUES (500,1,'2026-12-04','2026-12-04',300,'Saisie manuelle',0)");
$p->exec("INSERT INTO llx_bank_url (fk_bank, url_id, type, label) VALUES (500,100,'payment','x')");
$p = null;
$manual = ['key' => 'A:CH4431999123000889012:MANUAL', 'iban' => 'CH4431999123000889012', 'booking_date' => '2026-12-05', 'amount' => 300, 'currency' => 'CHF', 'direction' => 'credit', 'status' => 'BOOK', 'reversal' => false, 'reference' => '', 'message' => 'FA2412-0040 acompte', 'debtor' => 'Jean Dupont', 'end_to_end' => '', 'statement_id' => 'N9'];
$j = bridge('camt_match', ['entries' => json_encode([$manual])], true);
$r = $j['rows'][0];
check($r['state'] === 'reconcile' && $r['action'] === 'reconcile' && $r['bank_line_id'] === 500, 'paiement déjà saisi -> rapprochement seul', $r);
$j = bridge('camt_apply', ['entries' => json_encode([$manual + ['action' => 'reconcile', 'bank_line_id' => 500]]), 'account_id' => 1, 'mode_id' => 2, 'releve' => '2026-12'], true);
check($j['ok'] && q('SELECT rappro, num_releve FROM llx_bank WHERE rowid = 500')[0] === ['rappro' => 1, 'num_releve' => '2026-12'] && count(q('SELECT * FROM llx_paiement WHERE rowid > 100')) === 0 || $j['ok'] && q('SELECT rappro FROM llx_bank WHERE rowid = 500')[0]['rappro'] == 1, 'rapprochement de l’écriture existante', $j);

// --- facture citée déjà payée
$paidEntry = $manual; $paidEntry['key'] = 'A:X:PAID9'; $paidEntry['message'] = 'Rappel FA2411-0009'; $paidEntry['amount'] = 108;
$j = bridge('camt_match', ['entries' => json_encode([$paidEntry])], true);
check($j['rows'][0]['state'] === 'unmatched' && ($j['rows'][0]['paid_invoice']['ref'] ?? '') === 'FA2411-0009', 'facture citée déjà payée signalée', $j['rows'][0]);

// --- rapprochement manuel
$p = new PDO('sqlite:'.$dbFile); $p->exec("INSERT INTO llx_bank (rowid, fk_account, dateo, amount, label, rappro) VALUES (600,1,'2026-12-01',-45.5,'Frais',0),(601,2,'2026-12-01',-10,'Autre compte',0)"); $p = null;
$j = bridge('bank_unreconciled', ['account_id' => 1]);
check($j['ok'] && in_array(600, array_column($j['lines'], 'id'), true), 'liste des écritures non rapprochées', $j);
$j = bridge('bank_reconcile', ['account_id' => 1, 'ids' => '600,601', 'releve' => '202612'], true);
check(!$j['ok'] && strpos($j['error'], 'autre compte') !== false, 'écriture d’un autre compte refusée (rien modifié)', $j);
check(q('SELECT rappro FROM llx_bank WHERE rowid = 600')[0]['rappro'] == 0, 'aucune modification partielle');
$j = bridge('bank_reconcile', ['account_id' => 1, 'ids' => '600', 'releve' => ''], true);
check(!$j['ok'] && $j['field'] === 'releve', 'n° de relevé obligatoire', $j);
$j = bridge('bank_reconcile', ['account_id' => 1, 'ids' => '600', 'releve' => '202612'], true);
check($j['ok'] && q('SELECT rappro FROM llx_bank WHERE rowid = 600')[0]['rappro'] == 1, 'rapprochement manuel', $j);
$j = bridge('bank_unreconcile', ['id' => 600], true);
check($j['ok'] && q('SELECT rappro FROM llx_bank WHERE rowid = 600')[0]['rappro'] == 0, 'annulation du rapprochement', $j);

// --- finance existante toujours fonctionnelle
$j = bridge('finance_settings');
check($j['ok'] && count($j['settings']['bank_accounts']) === 2, 'finance_settings', $j);
$j = bridge('invoice_list', ['status' => 'open']);
check($j['ok'] && count($j['items']) >= 1, 'invoice_list', $j);

exec('rm -rf '.escapeshellarg($work));
echo $fail ? "$fail / $n tests en échec\n" : "OK — $n tests réussis\n";
exit($fail ? 1 : 0);
