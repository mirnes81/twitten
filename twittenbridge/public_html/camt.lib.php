<?php
/**
 * Twitten — lecture des relevés bancaires ISO 20022 (camt.054 / camt.053 / camt.052).
 *
 * Fonctions pures (aucune dépendance Dolibarr) : testables en ligne de commande.
 * - Accepte un fichier XML ou un ZIP contenant plusieurs XML (PostFinance, UBS, Raiffeisen…).
 * - Indépendant de la version du schéma (001.02 à 001.08) : lecture par nom local des balises.
 * - Une écriture (Ntry) groupée est éclatée en transactions (TxDtls) : une ligne = un paiement client.
 * - Chaque transaction reçoit une clé stable (« key ») servant à empêcher un double import.
 * - Ne lève jamais d'exception vers l'appelant : les problèmes sont rendus dans 'errors' / 'warnings'.
 */

const TW_CAMT_MAX_BYTES = 10485760;   // 10 Mo par fichier XML
const TW_CAMT_MAX_ZIP_FILES = 60;
const TW_CAMT_MAX_ENTRIES = 5000;

/** Point d'entrée : chemin d'un fichier téléversé + nom d'origine. */
function tw_camt_parse_upload(string $path, string $originalName): array {
  $out = ['files' => [], 'statements' => [], 'entries' => [], 'warnings' => [], 'errors' => []];
  if (!is_file($path) || !is_readable($path)) { $out['errors'][] = 'Fichier introuvable sur le serveur.'; return $out; }
  $size = filesize($path);
  if ($size === 0) { $out['errors'][] = 'Le fichier est vide.'; return $out; }
  $head = (string) file_get_contents($path, false, null, 0, 4);
  $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

  if ($head === "PK\x03\x04" || $ext === 'zip') {
    if (!class_exists('ZipArchive')) { $out['errors'][] = 'Les fichiers ZIP ne sont pas pris en charge par ce serveur (extension PHP zip absente) : importez les fichiers XML un par un.'; return $out; }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) { $out['errors'][] = 'Archive ZIP illisible ou corrompue.'; return $out; }
    $n = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $st = $zip->statIndex($i);
      if (!$st || substr($st['name'], -1) === '/' || strtolower(pathinfo($st['name'], PATHINFO_EXTENSION)) !== 'xml') continue;
      if (strpos($st['name'], '__MACOSX') === 0) continue;
      if (++$n > TW_CAMT_MAX_ZIP_FILES) { $out['warnings'][] = 'Archive limitée aux '.TW_CAMT_MAX_ZIP_FILES.' premiers fichiers XML.'; break; }
      if ($st['size'] > TW_CAMT_MAX_BYTES) { $out['warnings'][] = basename($st['name']).' ignoré : fichier trop volumineux.'; continue; }
      $xml = $zip->getFromIndex($i);
      if ($xml === false) { $out['warnings'][] = basename($st['name']).' ignoré : lecture impossible.'; continue; }
      tw_camt_merge($out, tw_camt_parse_xml($xml, basename($st['name'])));
    }
    $zip->close();
    if (!$out['files'] && !$out['errors']) $out['errors'][] = 'Aucun fichier XML camt trouvé dans l’archive.';
    return tw_camt_finalize($out);
  }

  if ($size > TW_CAMT_MAX_BYTES) { $out['errors'][] = 'Fichier trop volumineux (max. 10 Mo).'; return $out; }
  tw_camt_merge($out, tw_camt_parse_xml((string) file_get_contents($path), $originalName));
  return tw_camt_finalize($out);
}

function tw_camt_merge(array &$out, array $r): void {
  foreach (['files', 'statements', 'entries', 'warnings', 'errors'] as $k) $out[$k] = array_merge($out[$k], $r[$k] ?? []);
}

/** Dédoublonne les transactions présentes dans plusieurs fichiers du même lot, numérote les lignes. */
function tw_camt_finalize(array $out): array {
  $seen = []; $entries = [];
  foreach ($out['entries'] as $e) {
    if (isset($seen[$e['key']])) { $out['warnings'][] = 'Transaction présente deux fois dans le lot, gardée une seule fois : '.($e['reference'] ?: $e['key']); continue; }
    $seen[$e['key']] = true;
    if (count($entries) >= TW_CAMT_MAX_ENTRIES) { $out['warnings'][] = 'Import limité aux '.TW_CAMT_MAX_ENTRIES.' premières transactions.'; break; }
    $e['line'] = count($entries) + 1;
    $entries[] = $e;
  }
  $out['entries'] = $entries;
  $out['warnings'] = array_values(array_unique($out['warnings']));
  return $out;
}

/** Analyse un document XML camt. */
function tw_camt_parse_xml(string $xml, string $fileName = 'fichier.xml'): array {
  $out = ['files' => [], 'statements' => [], 'entries' => [], 'warnings' => [], 'errors' => []];
  $xml = preg_replace('/^\xEF\xBB\xBF/', '', $xml);
  if (trim($xml) === '') { $out['errors'][] = $fileName.' : fichier vide.'; return $out; }
  // Protection XXE / « billion laughs » : un relevé bancaire n'a jamais de DOCTYPE.
  if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) { $out['errors'][] = $fileName.' : structure XML non autorisée (DOCTYPE).'; return $out; }

  $prev = libxml_use_internal_errors(true);
  $dom = new DOMDocument();
  $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | (defined('LIBXML_BIGLINES') ? LIBXML_BIGLINES : 0));
  $xmlErrors = libxml_get_errors(); libxml_clear_errors(); libxml_use_internal_errors($prev);
  if (!$ok) {
    $msg = $xmlErrors ? trim($xmlErrors[0]->message).' (ligne '.$xmlErrors[0]->line.')' : 'XML invalide';
    $out['errors'][] = $fileName.' : ce n’est pas un fichier XML valide — '.$msg;
    return $out;
  }
  $x = new DOMXPath($dom);
  $ns = (string) $dom->documentElement->namespaceURI;
  $type = 'camt';
  if (preg_match('/camt\.(05[234])\.001\.(\d+)/', $ns, $m)) $type = 'camt.'.$m[1].' v'.(int) $m[2];

  // camt.054 : Ntfctn — camt.053 : Stmt — camt.052 : Rpt
  $containers = $x->query('/*/*[local-name()="BkToCstmrDbtCdtNtfctn" or local-name()="BkToCstmrStmt" or local-name()="BkToCstmrAcctRpt"]/*[local-name()="Ntfctn" or local-name()="Stmt" or local-name()="Rpt"]');
  if (!$containers || $containers->length === 0) {
    $root = $dom->documentElement->localName;
    $out['errors'][] = $fileName.' : ce fichier n’est pas un relevé camt.054/053/052 (élément racine « '.$root.' »'.($ns ? ', schéma '.$ns : '').'). Exportez depuis votre e-banking le format « camt.054 » (avis de crédit / QR-facture).';
    return $out;
  }
  $out['files'][] = ['name' => $fileName, 'type' => $type];

  foreach ($containers as $c) {
    $stmt = [
      'file' => $fileName, 'type' => $type,
      'id' => tw_camt_txt($x, 'x:Id', $c),
      'seq' => tw_camt_txt($x, 'x:ElctrncSeqNb', $c),
      'created' => tw_camt_date(tw_camt_txt($x, 'x:CreDtTm', $c)),
      'iban' => tw_camt_iban(tw_camt_txt($x, 'x:Acct/x:Id/x:IBAN', $c) ?: tw_camt_txt($x, 'x:Acct/x:Id/x:Othr/x:Id', $c)),
      'currency' => tw_camt_txt($x, 'x:Acct/x:Ccy', $c),
      'from' => tw_camt_date(tw_camt_txt($x, 'x:FrToDt/x:FrDtTm', $c)),
      'to' => tw_camt_date(tw_camt_txt($x, 'x:FrToDt/x:ToDtTm', $c)),
      'count' => 0, 'credit_total' => 0.0, 'debit_total' => 0.0,
    ];
    $occurrence = [];
    $ntries = $x->query(tw_camt_xp('x:Ntry'), $c);
    if ($ntries->length === 0) $out['warnings'][] = $fileName.' : le relevé '.($stmt['id'] ?: '').' ne contient aucune écriture.';
    foreach ($ntries as $ni => $n) {
      $ntryAmount = tw_camt_amount($x, 'x:Amt', $n);
      $ntryCcy = tw_camt_attr($x, 'x:Amt', 'Ccy', $n) ?: $stmt['currency'];
      $ntryCdi = strtoupper(tw_camt_txt($x, 'x:CdtDbtInd', $n));
      $status = strtoupper(tw_camt_txt($x, 'x:Sts/x:Cd', $n) ?: tw_camt_txt($x, 'x:Sts', $n));
      $reversal = in_array(strtolower(tw_camt_txt($x, 'x:RvslInd', $n)), ['true', '1'], true);
      $book = tw_camt_date(tw_camt_txt($x, 'x:BookgDt/x:Dt', $n) ?: tw_camt_txt($x, 'x:BookgDt/x:DtTm', $n));
      $val = tw_camt_date(tw_camt_txt($x, 'x:ValDt/x:Dt', $n) ?: tw_camt_txt($x, 'x:ValDt/x:DtTm', $n));
      $ntryRef = tw_camt_txt($x, 'x:AcctSvcrRef', $n) ?: tw_camt_txt($x, 'x:NtryRef', $n);
      $addInfo = tw_camt_txt($x, 'x:AddtlNtryInf', $n);
      $txs = $x->query(tw_camt_xp('x:NtryDtls/x:TxDtls'), $n);
      $list = $txs->length ? iterator_to_array($txs) : [null];
      $single = count($list) === 1;

      foreach ($list as $ti => $t) {
        $amount = $ntryAmount; $ccy = $ntryCcy; $cdi = $ntryCdi;
        $e = ['reference' => '', 'ref_type' => '', 'ref_valid' => null, 'message' => '', 'end_to_end' => '', 'debtor' => '', 'debtor_iban' => '', 'tx_ref' => ''];
        if ($t) {
          $txAmt = tw_camt_amount($x, 'x:Amt', $t);
          if ($txAmt === null) $txAmt = tw_camt_amount($x, 'x:AmtDtls/x:TxAmt/x:Amt', $t);
          if ($txAmt === null) $txAmt = tw_camt_amount($x, 'x:AmtDtls/x:InstdAmt/x:Amt', $t);
          if ($txAmt !== null) { $amount = $txAmt; $ccy = tw_camt_attr($x, 'x:Amt', 'Ccy', $t) ?: tw_camt_attr($x, 'x:AmtDtls/x:TxAmt/x:Amt', 'Ccy', $t) ?: $ccy; }
          elseif (!$single) { $out['warnings'][] = $fileName.' : transaction sans montant ignorée (écriture '.($ntryRef ?: $ni + 1).').'; continue; }
          $cdi = strtoupper(tw_camt_txt($x, 'x:CdtDbtInd', $t)) ?: $cdi;
          $e['tx_ref'] = tw_camt_txt($x, 'x:Refs/x:AcctSvcrRef', $t);
          $e['end_to_end'] = tw_camt_txt($x, 'x:Refs/x:EndToEndId', $t);
          if (strtoupper($e['end_to_end']) === 'NOTPROVIDED') $e['end_to_end'] = '';
          $party = $cdi === 'DBIT' ? 'Cdtr' : 'Dbtr';
          $e['debtor'] = tw_camt_txt($x, 'x:RltdPties/x:'.$party.'/x:Nm', $t) ?: tw_camt_txt($x, 'x:RltdPties/x:'.$party.'/x:Pty/x:Nm', $t) ?: tw_camt_txt($x, 'x:RltdPties/x:Ultmt'.$party.'/x:Nm', $t);
          $e['debtor_iban'] = tw_camt_iban(tw_camt_txt($x, 'x:RltdPties/x:'.$party.'Acct/x:Id/x:IBAN', $t));
          $e['reference'] = preg_replace('/\s+/', '', tw_camt_txt($x, 'x:RmtInf/x:Strd/x:CdtrRefInf/x:Ref', $t));
          $e['ref_type'] = strtoupper(tw_camt_txt($x, 'x:RmtInf/x:Strd/x:CdtrRefInf/x:Tp/x:CdOrPrtry/x:Prtry', $t) ?: tw_camt_txt($x, 'x:RmtInf/x:Strd/x:CdtrRefInf/x:Tp/x:CdOrPrtry/x:Cd', $t));
          $msgs = [];
          foreach ($x->query(tw_camt_xp('x:RmtInf/x:Ustrd | x:RmtInf/x:Strd/x:AddtlRmtInf'), $t) as $u) $msgs[] = trim($u->textContent);
          $e['message'] = trim(implode(' ', array_filter($msgs)));
        }
        if ($amount === null) { $out['warnings'][] = $fileName.' : écriture sans montant ignorée.'; continue; }
        if ($e['message'] === '' && $addInfo !== '') $e['message'] = $addInfo;
        if ($e['reference'] !== '') {
          if ($e['ref_type'] === '') $e['ref_type'] = ctype_digit($e['reference']) ? 'QRR' : (stripos($e['reference'], 'RF') === 0 ? 'SCOR' : '');
          $e['ref_valid'] = $e['ref_type'] === 'QRR' || $e['ref_type'] === 'ISR' || $e['ref_type'] === 'ESR' ? tw_qrr_valid($e['reference']) : ($e['ref_type'] === 'SCOR' ? tw_scor_valid($e['reference']) : null);
        }
        $signed = $cdi === 'DBIT' ? -abs($amount) : abs($amount);
        // Clé stable : référence banque de la transaction (unique chez l'émetteur), sinon empreinte du contenu.
        if ($e['tx_ref'] !== '') $key = 'A:'.$stmt['iban'].':'.$e['tx_ref'];
        elseif ($single && $ntryRef !== '') $key = 'N:'.$stmt['iban'].':'.$ntryRef;
        else {
          $comp = implode('|', [$stmt['iban'], $book, number_format($signed, 2, '.', ''), $e['reference'], $e['end_to_end'], $e['debtor_iban'], $e['message']]);
          $occurrence[$comp] = ($occurrence[$comp] ?? 0) + 1;
          $key = 'H:'.sha1($comp.'#'.$occurrence[$comp]);
        }
        if (strlen($key) > 120) $key = 'H:'.sha1($key);
        $out['entries'][] = $e + [
          'key' => $key, 'file' => $fileName, 'statement_id' => $stmt['id'], 'iban' => $stmt['iban'],
          'booking_date' => $book ?: $val, 'value_date' => $val ?: $book,
          'amount' => round(abs($amount), 2), 'signed_amount' => round($signed, 2), 'currency' => strtoupper($ccy ?: 'CHF'),
          'direction' => $cdi === 'DBIT' ? 'debit' : 'credit', 'status' => $status ?: 'BOOK', 'reversal' => $reversal,
          'entry_ref' => $ntryRef, 'batch' => !$single,
        ];
        $stmt['count']++;
        if ($cdi === 'DBIT') $stmt['debit_total'] += abs($amount); else $stmt['credit_total'] += abs($amount);
      }
    }
    $stmt['credit_total'] = round($stmt['credit_total'], 2); $stmt['debit_total'] = round($stmt['debit_total'], 2);
    $out['statements'][] = $stmt;
  }
  return $out;
}

/* ---------------------------------------------------------------- helpers XML */
function tw_camt_xp(string $path): string {
  // « x:Elem » -> *[local-name()="Elem"] : indépendant de l'espace de noms / version du schéma
  return preg_replace_callback('/x:([A-Za-z0-9]+)/', fn($m) => '*[local-name()="'.$m[1].'"]', $path);
}
function tw_camt_txt(DOMXPath $x, string $path, DOMNode $ctx): string {
  $r = $x->query(tw_camt_xp($path), $ctx);
  return ($r && $r->length) ? trim(preg_replace('/\s+/u', ' ', $r->item(0)->textContent)) : '';
}
function tw_camt_attr(DOMXPath $x, string $path, string $attr, DOMNode $ctx): string {
  $r = $x->query(tw_camt_xp($path), $ctx);
  return ($r && $r->length && $r->item(0) instanceof DOMElement) ? trim($r->item(0)->getAttribute($attr)) : '';
}
function tw_camt_amount(DOMXPath $x, string $path, DOMNode $ctx): ?float {
  $v = tw_camt_txt($x, $path, $ctx);
  return ($v !== '' && is_numeric($v)) ? round((float) $v, 2) : null;
}
function tw_camt_date(string $v): string { return preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) ? $m[1] : ''; }
function tw_camt_iban(string $v): string { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v)); }

/* ---------------------------------------------------------- références suisses */
/** Référence QR (QRR) / BVR : 27 chiffres, clé modulo 10 récursif. */
function tw_qrr_valid(string $ref): bool {
  $ref = preg_replace('/\s+/', '', $ref);
  if (!preg_match('/^\d{2,27}$/', $ref)) return false;
  $table = [0, 9, 4, 6, 8, 2, 7, 1, 3, 5]; $carry = 0;
  $body = substr($ref, 0, -1);
  for ($i = 0, $l = strlen($body); $i < $l; $i++) $carry = $table[($carry + (int) $body[$i]) % 10];
  return (10 - $carry) % 10 === (int) substr($ref, -1);
}
/** Référence créancier ISO 11649 (RF..), modulo 97. */
function tw_scor_valid(string $ref): bool {
  $ref = strtoupper(preg_replace('/\s+/', '', $ref));
  if (!preg_match('/^RF\d{2}[A-Z0-9]{1,21}$/', $ref)) return false;
  $r = substr($ref, 4).substr($ref, 0, 4); $num = '';
  foreach (str_split($r) as $ch) $num .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
  $mod = 0; foreach (str_split($num) as $d) $mod = ($mod * 10 + (int) $d) % 97;
  return $mod === 1;
}

/** Messages d'erreur PHP d'upload en français. */
function tw_upload_error(int $code): string {
  $map = [
    UPLOAD_ERR_INI_SIZE => 'Fichier trop volumineux pour le serveur (upload_max_filesize).',
    UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux (max. 10 Mo).',
    UPLOAD_ERR_PARTIAL => 'Le fichier n’a été reçu que partiellement : réessayez.',
    UPLOAD_ERR_NO_FILE => 'Aucun fichier sélectionné.',
    UPLOAD_ERR_NO_TMP_DIR => 'Dossier temporaire du serveur manquant (configuration PHP).',
    UPLOAD_ERR_CANT_WRITE => 'Écriture du fichier impossible sur le serveur.',
    UPLOAD_ERR_EXTENSION => 'Téléversement bloqué par une extension PHP.',
  ];
  return $map[$code] ?? 'Erreur de téléversement inconnue ('.$code.').';
}
