<?php
/** Tests du moteur de correspondance : php tests/match_test.php */
require __DIR__.'/../twittenbridge/api/match.lib.php';
$fail = 0; $n = 0;
function check($cond, $label) { global $fail, $n; $n++; if (!$cond) { $fail++; echo "ÉCHEC : $label\n"; } }
$inv = [
  ['id' => 34, 'ref' => 'FA2412-0034', 'ref_client' => 'CH-778', 'socid' => 1, 'thirdparty' => 'Müller Bau AG', 'remaining' => 1080.00],
  ['id' => 35, 'ref' => 'FA2412-0035', 'ref_client' => '', 'socid' => 2, 'thirdparty' => 'Dupont Jean', 'remaining' => 600.00],
  ['id' => 36, 'ref' => 'FA2412-0036', 'ref_client' => '', 'socid' => 3, 'thirdparty' => 'Garage du Lac SA', 'remaining' => 99.90],
  ['id' => 37, 'ref' => 'FA2412-0037', 'ref_client' => '', 'socid' => 4, 'thirdparty' => 'Alpha Sàrl', 'remaining' => 500.00],
  ['id' => 38, 'ref' => 'FA2412-0038', 'ref_client' => '', 'socid' => 5, 'thirdparty' => 'Beta GmbH', 'remaining' => 500.00],
  ['id' => 340, 'ref' => 'FA2412-00340', 'ref_client' => '', 'socid' => 6, 'thirdparty' => 'Zeta', 'remaining' => 10.00],
];
$idx = twm_build_index($inv);

$c = twm_candidates(['amount' => 1080.00, 'reference' => '', 'message' => 'Facture FA2412-0034', 'debtor' => 'Müller Bau AG'], $idx);
check($c[0]['invoice_id'] === 34 && $c[0]['score'] === 100 && $c[0]['auto'], 'référence citée + montant exact -> auto 100');
check(!in_array(340, array_column($c, 'invoice_id'), true), 'FA2412-0034 ne matche pas FA2412-00340');

$c = twm_candidates(['amount' => 460.50, 'message' => 'fa 2412 0035 merci', 'debtor' => 'Jean Dupont'], $idx);
check($c[0]['invoice_id'] === 35 && $c[0]['amount_check'] === 'partial' && $c[0]['auto'], 'séparateurs tolérés, paiement partiel auto (85)');

$c = twm_candidates(['amount' => 99.90, 'reference' => 'RF18539007547034', 'debtor' => 'Garage du Lac'], $idx);
check($c[0]['invoice_id'] === 36 && $c[0]['score'] === 75 && !$c[0]['auto'], 'nom + montant : proposé mais pas coché');

$c = twm_candidates(['amount' => 500.00, 'message' => 'paiement', 'debtor' => 'Inconnu'], $idx);
check(count($c) === 2 && $c[0]['score'] === 30 && !$c[0]['auto'], 'montant ambigu : 2 propositions, aucune cochée');

$c = twm_candidates(['amount' => 1500.00, 'message' => 'FA2412-0034'], $idx);
check($c[0]['amount_check'] === 'over' && !$c[0]['auto'], 'trop-perçu jamais automatique');

// QRR fabriquée dont le corps (sans la clé finale) se termine par 24120034
$c = twm_candidates(['amount' => 1080.00, 'reference' => '00000000000000000241200349', 'debtor' => ''], $idx);
check($c && $c[0]['invoice_id'] === 34 && $c[0]['score'] === 97 && $c[0]['auto'], 'QRR finissant par les chiffres de la facture');

$c = twm_candidates(['amount' => 1080.00, 'message' => 'Votre ref CH-778'], $idx);
check($c[0]['invoice_id'] === 34 && $c[0]['score'] === 88 && $c[0]['auto'], 'ref client + montant exact');

$c = twm_candidates(['amount' => 12.34, 'message' => 'rien'], $idx);
check($c === [], 'aucune proposition');

check(twm_name_score('Jean Dupont', 'DUPONT Jean') === 1.0, 'nom inversé');
check(twm_name_score('Müller Bau AG', 'Muller Bau') === 1.0, 'accents et forme juridique');
check(twm_name_score('Alpha Sàrl', 'Beta GmbH') === 0.0, 'noms différents');

$rows = twm_allocate([
  ['key' => 'a', 'amount' => 600.0, 'invoice_id' => 35, 'auto' => true],
  ['key' => 'b', 'amount' => 100.0, 'invoice_id' => 35, 'auto' => true],
], $idx);
check($rows[0]['auto'] && $rows[1]['auto'] === false && $rows[1]['conflict'] !== '', 'cumul sur une facture : second paiement bloqué');

$paidIdx = twm_build_index([['id' => 9, 'ref' => 'FA2411-0009', 'ref_client' => '', 'thirdparty' => 'X', 'remaining' => 0]]);
check(twm_cited(['message' => 'Rappel FA2411-0009'], $paidIdx) === [9 => 'ref'], 'facture déjà payée citée détectée');
check(twm_cited(['message' => ''], $paidIdx) === [], 'rien de cité');

echo $fail ? "$fail / $n tests en échec\n" : "OK — $n tests réussis\n";
exit($fail ? 1 : 0);
