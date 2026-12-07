<?php
/** Tests du parseur camt : php tests/camt_test.php */
require __DIR__.'/../public_html/camt.lib.php';
$fail = 0; $n = 0;
function check($cond, $label) { global $fail, $n; $n++; if (!$cond) { $fail++; echo "ÉCHEC : $label\n"; } }
$f = __DIR__.'/fixtures/';

check(tw_qrr_valid('210000000003139471430009017'), 'QRR valide');
check(!tw_qrr_valid('210000000003139471430009018'), 'QRR clé fausse');
check(tw_scor_valid('RF18539007547034'), 'SCOR valide');
check(!tw_scor_valid('RF19539007547034'), 'SCOR faux');

$r = tw_camt_parse_upload($f.'camt054_v04_qr.xml', 'camt054_v04_qr.xml');
check(!$r['errors'], 'v04 sans erreur');
check(count($r['entries']) === 3, 'v04 : 2 transactions du lot + 1 extourne');
$e = $r['entries'][0];
check($e['amount'] === 1080.0 && $e['direction'] === 'credit', 'v04 montant tx1');
check($e['reference'] === '210000000003139471430009017' && $e['ref_type'] === 'QRR' && $e['ref_valid'] === true, 'v04 référence QRR');
check($e['debtor'] === 'Müller Bau AG' && $e['debtor_iban'] === 'CH9300762011623852957', 'v04 débiteur');
check($e['iban'] === 'CH4431999123000889012' && $e['booking_date'] === '2026-12-06', 'v04 iban/date');
check($e['key'] === 'A:CH4431999123000889012:TX-0001', 'v04 clé banque');
check($e['message'] === 'Facture FA2412-0034', 'v04 message structuré');
check($r['entries'][1]['message'] === 'FA2412-0035 merci' && $r['entries'][1]['amount'] === 460.5, 'v04 tx2');
check($r['entries'][2]['reversal'] === true && $r['entries'][2]['key'] === 'N:CH4431999123000889012:ENTRY-REV', 'v04 extourne');
check($r['statements'][0]['credit_total'] === 1790.5 && $r['statements'][0]['seq'] === '341', 'v04 totaux relevé');

$r = tw_camt_parse_upload($f.'camt054_v08.xml', 'camt054_v08.xml');
check(!$r['errors'] && count($r['entries']) === 2, 'v08 deux écritures');
check($r['entries'][0]['debtor'] === 'Garage du Lac SA' && $r['entries'][0]['ref_type'] === 'SCOR' && $r['entries'][0]['ref_valid'], 'v08 débiteur Pty + SCOR');
check($r['entries'][0]['status'] === 'BOOK', 'v08 statut Cd');
check($r['entries'][1]['direction'] === 'debit' && $r['entries'][1]['signed_amount'] === -300.0 && $r['entries'][1]['message'] === 'Ordre e-banking Fournisseur X', 'v08 débit');
check(strpos($r['entries'][1]['key'], 'H:') === 0, 'v08 clé empreinte');
$r2 = tw_camt_parse_upload($f.'camt054_v08.xml', 'copie.xml');
check($r2['entries'][1]['key'] === $r['entries'][1]['key'], 'clé empreinte stable entre deux fichiers');

$r = tw_camt_parse_upload($f.'lot.zip', 'lot.zip');
check(!$r['errors'] && count($r['files']) === 2 && count($r['entries']) === 5, 'ZIP : 2 fichiers, 5 transactions');
check($r['entries'][4]['line'] === 5, 'numérotation des lignes');

$r = tw_camt_parse_upload($f.'not_camt.xml', 'pain.xml');
check($r['errors'] && strpos($r['errors'][0], 'camt.054') !== false, 'pain.001 refusé proprement');
$r = tw_camt_parse_upload($f.'xxe.xml', 'xxe.xml');
check($r['errors'] && strpos($r['errors'][0], 'DOCTYPE') !== false, 'DOCTYPE refusé');
$r = tw_camt_parse_upload($f.'broken.xml', 'broken.xml');
check($r['errors'] && strpos($r['errors'][0], 'XML valide') !== false, 'XML cassé : message clair');
$r = tw_camt_parse_upload($f.'absent.xml', 'absent.xml');
check((bool) $r['errors'], 'fichier absent');

// Doublon dans le même lot (même fichier deux fois dans un zip)
$tmp = sys_get_temp_dir().'/tw_dup_'.getmypid().'.zip';
$z = new ZipArchive; $z->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE); $z->addFile($f.'camt054_v08.xml', 'a.xml'); $z->addFile($f.'camt054_v08.xml', 'b.xml'); $z->close();
$r = tw_camt_parse_upload($tmp, 'dup.zip'); @unlink($tmp);
check(count($r['entries']) === 2 && $r['warnings'], 'doublons du lot fusionnés');

echo $fail ? "$fail / $n tests en échec\n" : "OK — $n tests réussis\n";
exit($fail ? 1 : 0);
