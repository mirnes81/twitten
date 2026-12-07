<?php
/**
 * Twitten Bridge — moteur de correspondance « transaction bancaire -> facture client ».
 * Fonctions pures (sans Dolibarr) : testées par tests/match_test.php.
 *
 * Score (0-100) et règle d'auto-sélection :
 *   référence de facture trouvée dans la référence/communication ... 90 (100 si montant = reste dû)
 *   référence QR (QRR) se terminant par les chiffres de la facture .. 85 (97 si montant exact)
 *   référence client (ref_client) .................................. 70 (88 si montant exact)
 *   nom du payeur ≈ client + montant exact .......................... 75
 *   montant exact, unique parmi les factures ouvertes ............... 45
 *   montant exact, plusieurs factures possibles ..................... 30
 * Une proposition n'est cochée d'office que si score ≥ 85 ET montant ≤ reste dû.
 * Montant supérieur au reste dû : jamais automatique (signalé « trop-perçu »).
 */

const TWM_AUTO_SCORE = 85;

function twm_norm(string $s): string {
  $s = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : $s;
  return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s));
}
function twm_cents($v): int { return (int) round(((float) $v) * 100); }

/** Nom de société/personne normalisé en mots significatifs. */
function twm_name_tokens(string $s): array {
  $s = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) : $s;
  $s = strtolower(preg_replace('/[^A-Za-z0-9]+/', ' ', $s));
  $stop = ['ag', 'sa', 'sarl', 'gmbh', 'ltd', 'llc', 'sas', 'srl', 'et', 'und', 'and', 'de', 'du', 'des', 'la', 'le', 'les', 'mr', 'mme', 'm', 'herr', 'frau', 'c', 'o', 'co', 'cie', 'fils', 'succ', 'the', 'von', 'van'];
  return array_values(array_filter(array_unique(explode(' ', trim($s))), fn($t) => strlen($t) > 1 && !in_array($t, $stop, true)));
}
/** Similarité de noms 0..1 (mots communs, ordre indifférent : « Dupont Jean » = « Jean Dupont »). */
function twm_name_score(string $a, string $b): float {
  $ta = twm_name_tokens($a); $tb = twm_name_tokens($b);
  if (!$ta || !$tb) return 0.0;
  $common = 0;
  foreach ($ta as $t) foreach ($tb as $u) { if ($t === $u || (strlen($t) > 4 && strlen($u) > 4 && levenshtein($t, $u) <= 1)) { $common++; break; } }
  return round($common / min(count($ta), count($tb)), 2);
}

/** Motif regex tolérant aux séparateurs : FA2412-0034 trouve « FA 2412 0034 », « fa2412/0034 »… */
function twm_ref_pattern(string $ref): ?string {
  $n = twm_norm($ref);
  if (strlen($n) < 5 || !preg_match('/\d/', $n)) return null; // référence trop courte : faux positifs
  $parts = array_map(fn($c) => preg_quote($c, '/'), str_split($n));
  return '/(?<![A-Z0-9])'.implode('[\s\-_\/.:]?', $parts).'(?![0-9])/i';
}

/**
 * Prépare l'index des factures ouvertes.
 * $invoices : [ ['id','ref','ref_client','socid','thirdparty','remaining','currency'] , ... ]
 */
function twm_build_index(array $invoices): array {
  $idx = ['inv' => [], 'by_amount' => [], 'by_digits' => []];
  foreach ($invoices as $inv) {
    $id = (int) $inv['id'];
    $inv['remaining'] = round((float) $inv['remaining'], 2);
    $inv['_pattern'] = twm_ref_pattern((string) $inv['ref']);
    $inv['_norm'] = twm_norm((string) $inv['ref']);
    $inv['_client_pattern'] = !empty($inv['ref_client']) ? twm_ref_pattern((string) $inv['ref_client']) : null;
    $inv['_client_norm'] = !empty($inv['ref_client']) ? twm_norm((string) $inv['ref_client']) : '';
    $idx['inv'][$id] = $inv;
    $idx['by_amount'][twm_cents($inv['remaining'])][] = $id;
    $digits = ltrim(preg_replace('/\D/', '', (string) $inv['ref']), '0');
    if (strlen($digits) >= 6) $idx['by_digits'][$digits][] = $id;
  }
  return $idx;
}

/** Factures dont la référence (ou la référence client) est citée dans le paiement : [id => 'ref'|'client']. */
function twm_cited(array $e, array $idx): array {
  $hay = trim(($e['reference'] ?? '').' '.($e['message'] ?? '').' '.($e['end_to_end'] ?? ''));
  $hayNorm = twm_norm($hay);
  $out = [];
  if ($hayNorm === '') return $out;
  foreach ($idx['inv'] as $id => $inv) {
    if ($inv['_pattern'] && strpos($hayNorm, $inv['_norm']) !== false && preg_match($inv['_pattern'], $hay)) $out[$id] = 'ref';
    elseif ($inv['_client_pattern'] && strpos($hayNorm, $inv['_client_norm']) !== false && preg_match($inv['_client_pattern'], $hay)) $out[$id] = 'client';
  }
  return $out;
}

/**
 * Propositions pour une transaction créditrice.
 * $e : ['amount','reference','ref_type','message','end_to_end','debtor']
 * Retour : liste triée de ['invoice_id','score','reasons'=>[],'amount_check'=>exact|partial|over,'auto'=>bool]
 */
function twm_candidates(array $e, array $idx, int $max = 5): array {
  $amountC = twm_cents($e['amount']);
  $c = [];
  $add = function ($id, $base, $reason) use (&$c) {
    if (!isset($c[$id])) $c[$id] = ['invoice_id' => $id, 'base' => 0, 'reasons' => []];
    if ($base > $c[$id]['base']) $c[$id]['base'] = $base;
    if (!in_array($reason, $c[$id]['reasons'], true)) $c[$id]['reasons'][] = $reason;
  };

  // 1. Référence de facture citée (référence structurée, communication, EndToEndId)
  foreach (twm_cited($e, $idx) as $id => $kind) {
    $inv = $idx['inv'][$id];
    $kind === 'ref' ? $add($id, 90, 'Référence '.$inv['ref'].' citée dans le paiement') : $add($id, 70, 'Référence client « '.$inv['ref_client'].' » citée');
  }
  // 2. Référence QR (27 chiffres) : le numéro de facture est en fin de référence (avant la clé)
  $ref = preg_replace('/\s+/', '', (string) ($e['reference'] ?? ''));
  if ($ref !== '' && ctype_digit($ref) && strlen($ref) >= 7) {
    $body = ltrim(substr($ref, 0, -1), '0');
    foreach ($idx['by_digits'] as $digits => $ids) {
      if ($body !== '' && substr($body, -strlen($digits)) === (string) $digits) foreach ($ids as $id) $add($id, 85, 'Référence QR correspondant au n° de facture');
    }
  }
  // 3. Nom du payeur + montant exact
  $debtor = (string) ($e['debtor'] ?? '');
  if ($debtor !== '' && isset($idx['by_amount'][$amountC])) {
    foreach ($idx['by_amount'][$amountC] as $id) {
      $s = twm_name_score($debtor, (string) $idx['inv'][$id]['thirdparty']);
      if ($s >= 0.6) $add($id, 75, 'Payeur « '.$debtor.' » ≈ client, montant identique');
    }
  }
  // 4. Montant exact seul
  if (isset($idx['by_amount'][$amountC])) {
    $ids = $idx['by_amount'][$amountC];
    foreach (array_slice($ids, 0, 5) as $id) $add($id, count($ids) === 1 ? 45 : 30, count($ids) === 1 ? 'Seule facture ouverte de ce montant' : 'Montant identique ('.count($ids).' factures possibles)');
  }

  $out = [];
  foreach ($c as $id => $cand) {
    $remaining = $idx['inv'][$id]['remaining'];
    $diff = $amountC - twm_cents($remaining);
    $check = abs($diff) <= 1 ? 'exact' : ($diff < 0 ? 'partial' : 'over');
    $score = $cand['base'];
    if ($check === 'exact') $score = $score >= 90 ? 100 : ($score >= 85 ? 97 : ($score >= 70 && $score < 75 ? 88 : $score));
    elseif ($check === 'partial') $score = $score >= 85 ? $score - 5 : max(10, $score - 20);
    else $score = min(60, $score - 30);
    if ($check === 'partial') $cand['reasons'][] = 'Paiement partiel (reste dû '.number_format($remaining, 2, '.', "'").')';
    if ($check === 'over') $cand['reasons'][] = 'Montant SUPÉRIEUR au reste dû ('.number_format($remaining, 2, '.', "'").') : trop-perçu à traiter';
    $out[] = ['invoice_id' => $id, 'score' => max(0, (int) $score), 'reasons' => $cand['reasons'], 'amount_check' => $check, 'auto' => false];
  }
  usort($out, fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['invoice_id'] <=> $b['invoice_id']);
  $out = array_slice($out, 0, $max);
  // Auto-sélection uniquement si la meilleure proposition est nette (pas d'ex-æquo proche)
  if ($out && $out[0]['score'] >= TWM_AUTO_SCORE && $out[0]['amount_check'] !== 'over' && (!isset($out[1]) || $out[1]['score'] < $out[0]['score'] - 10)) $out[0]['auto'] = true;
  return $out;
}

/**
 * Répartit les transactions sur les factures sans dépasser le reste dû :
 * si deux paiements du lot visent la même facture, le second n'est plus auto-sélectionné quand le cumul dépasse.
 * $rows : [ ['key','amount','invoice_id','auto'] ] — modifie 'auto' et ajoute 'conflict'.
 */
function twm_allocate(array $rows, array $idx): array {
  $used = [];
  foreach ($rows as &$r) {
    $r['conflict'] = '';
    $id = (int) ($r['invoice_id'] ?? 0);
    if (!$id || !isset($idx['inv'][$id])) continue;
    $left = round($idx['inv'][$id]['remaining'] - ($used[$id] ?? 0), 2);
    if ($r['amount'] - $left > 0.01) {
      $r['conflict'] = $left <= 0.004 ? 'Facture déjà soldée par une autre ligne de ce relevé' : 'Le cumul des paiements du relevé dépasse le reste dû ('.number_format($left, 2, '.', "'").' disponibles)';
      $r['auto'] = false;
      continue;
    }
    if (!empty($r['auto'])) $used[$id] = ($used[$id] ?? 0) + $r['amount'];
  }
  unset($r);
  return $rows;
}
