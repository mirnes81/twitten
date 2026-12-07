<?php
/**
 * Twitten Bridge — Banque : import camt.054 & rapprochement (V12).
 *
 * Inclus par api.php (après finance.inc.php : réutilise twf_*).
 *
 * Lecture :  camt_match        (POST : JSON des transactions lues par Twitten)  -> propositions + contrôles
 *            bank_unreconciled (écritures bancaires non rapprochées)
 * Écriture : camt_apply        (POST) encaissements / rapprochements / mises de côté, ligne par ligne
 *            bank_reconcile    (POST) marquer des écritures comme rapprochées (n° de relevé)
 *            bank_unreconcile  (POST) annuler le rapprochement d'une écriture
 *
 * Garde-fous (tout est revérifié ici, quel que soit le navigateur) :
 *  - une transaction (clé unique) ne peut être traitée qu'une fois : table llx_twittenbridge_bankimport,
 *    index UNIQUE (entity, entry_key) inséré AVANT le paiement dans la même transaction SQL ;
 *  - jamais de paiement supérieur au reste dû, ni sur une facture non ouverte / un avoir ;
 *  - devise du relevé = devise du compte ; débit, extourne ou écriture non comptabilisée : pas d'encaissement ;
 *  - une écriture bancaire déjà saisie (même montant, ±7 j, non rapprochée) est proposée au rapprochement
 *    plutôt qu'un nouveau paiement (évite les doublons avec les saisies manuelles) ;
 *  - chaque ligne est traitée dans sa propre transaction : une erreur n'annule pas les autres et est expliquée.
 */

if (!defined('DOL_VERSION')) { exit; }
require_once __DIR__.'/match.lib.php';

const TWB_IMPORT_TABLE = 'twittenbridge_bankimport';

/* ------------------------------------------------------------------ helpers */

/** Crée la table de suivi des imports si besoin. Renvoie false si impossible (les écritures sont alors refusées). */
function twb_ensure_table() {
    global $db;
    static $ok = null;
    if ($ok !== null) return $ok;
    if (tw_pc_table_exists(TWB_IMPORT_TABLE)) return $ok = true;
    $sql = 'CREATE TABLE IF NOT EXISTS '.MAIN_DB_PREFIX.TWB_IMPORT_TABLE.' (
        rowid integer AUTO_INCREMENT PRIMARY KEY,
        entity integer NOT NULL DEFAULT 1,
        entry_key varchar(128) NOT NULL,
        action varchar(16) NOT NULL,
        fk_account integer NULL,
        statement varchar(64) NULL,
        booking_date date NULL,
        amount double(24,8) NULL,
        currency varchar(3) NULL,
        reference varchar(64) NULL,
        debtor varchar(128) NULL,
        fk_facture integer NULL,
        fk_paiement integer NULL,
        fk_bank integer NULL,
        fk_user integer NULL,
        datec datetime NULL,
        UNIQUE KEY uk_twittenbridge_bankimport (entity, entry_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $ok = (bool) $db->query($sql);
    if (!$ok) dol_syslog('twittenbridge: création table bankimport impossible: '.$db->lasterror(), LOG_ERR);
    return $ok;
}

function twb_iban($v) { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v)); }

/** Comptes bancaires actifs avec IBAN et devise. */
function twb_accounts() {
    $p = MAIN_DB_PREFIX;
    if (!tw_pc_table_exists('bank_account')) return [];
    $ibanCol = tw_pc_column('bank_account', ['iban_prefix', 'iban']);
    $rows = twf_q("SELECT ba.rowid AS id, ba.ref, ba.label, ba.currency_code AS currency".($ibanCol ? ", ba.$ibanCol AS iban" : ", '' AS iban")
        ." FROM {$p}bank_account ba WHERE ".twf_ent('ba', 'bank_account')." AND ba.clos = 0 ORDER BY ba.label");
    foreach ($rows as &$r) { $r['id'] = (int) $r['id']; $r['iban'] = twb_iban($r['iban']); $r['currency'] = strtoupper($r['currency'] ?: 'CHF'); }
    unset($r);
    return $rows;
}
function twb_account($id) { foreach (twb_accounts() as $a) if ($a['id'] === (int) $id) return $a; return null; }

/** Lit le JSON des transactions envoyé en POST (jamais via GETPOST qui altérerait le contenu). */
function twb_entries_param() {
    $raw = $_POST['entries'] ?? '';
    if (!is_string($raw) || $raw === '') tw_json(['ok' => false, 'error' => 'Aucune transaction transmise'], 400);
    if (strlen($raw) > 8 * 1024 * 1024) tw_json(['ok' => false, 'error' => 'Lot trop volumineux'], 413);
    $e = json_decode($raw, true);
    if (!is_array($e)) tw_json(['ok' => false, 'error' => 'Transactions illisibles (JSON invalide)'], 400);
    return array_values(array_filter($e, 'is_array'));
}

function twb_date($v) { return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : ''; }

/** Clés déjà traitées : key => [action, fk_facture, datec]. */
function twb_done_keys(array $keys) {
    global $db, $conf;
    $out = [];
    if (!$keys || !tw_pc_table_exists(TWB_IMPORT_TABLE)) return $out;
    foreach (array_chunk(array_values(array_unique($keys)), 300) as $chunk) {
        $in = implode(',', array_map(fn($k) => "'".$db->escape((string) $k)."'", $chunk));
        foreach (twf_q('SELECT t.entry_key, t.action, t.fk_facture, t.datec, f.ref AS invoice_ref FROM '.MAIN_DB_PREFIX.TWB_IMPORT_TABLE.' t LEFT JOIN '.MAIN_DB_PREFIX.'facture f ON f.rowid = t.fk_facture WHERE t.entity = '.(int) $conf->entity.' AND t.entry_key IN ('.$in.')') as $r) $out[$r['entry_key']] = $r;
    }
    return $out;
}

/** Factures clients ouvertes (reste dû > 0) pour la correspondance. */
function twb_open_invoices() {
    $p = MAIN_DB_PREFIX;
    $remain = twf_customer_remain('f');
    $rows = twf_q("SELECT t.* FROM (SELECT f.rowid AS id, f.ref, f.ref_client, f.fk_soc AS socid, s.nom AS thirdparty, f.total_ttc, f.date_lim_reglement AS due, f.datef, $remain AS remaining"
        .(tw_pc_column('facture', ['multicurrency_code']) ? ', f.multicurrency_code AS currency' : ", '' AS currency")
        ." FROM {$p}facture f ".twf_customer_paid_join('f')." LEFT JOIN {$p}societe s ON s.rowid = f.fk_soc
        WHERE ".twf_ent('f', 'invoice')." AND f.fk_statut = 1 AND f.paye = 0 AND f.type IN (0,1,3,5)) t WHERE t.remaining > 0.004");
    return $rows;
}

/** Écritures bancaires non rapprochées d'un compte autour des dates du relevé, avec le lien paiement -> facture. */
function twb_open_bank_lines($accountId, $from, $to) {
    $p = MAIN_DB_PREFIX;
    if (!tw_pc_table_exists('bank')) return [];
    $from = date('Y-m-d', strtotime($from.' -10 days')); $to = date('Y-m-d', strtotime($to.' +10 days'));
    $lines = twf_q("SELECT b.rowid AS id, b.dateo, b.datev, b.amount, b.label, b.num_chq FROM {$p}bank b
        WHERE b.fk_account = ".(int) $accountId." AND (b.rappro = 0 OR b.rappro IS NULL) AND b.dateo BETWEEN '$from' AND '$to' ORDER BY b.dateo LIMIT 3000");
    if (!$lines) return [];
    $ids = implode(',', array_map(fn($l) => (int) $l['id'], $lines));
    $inv = [];
    if (tw_pc_table_exists('bank_url')) {
        foreach (twf_q("SELECT bu.fk_bank, pf.fk_facture, f.ref FROM {$p}bank_url bu JOIN {$p}paiement_facture pf ON pf.fk_paiement = bu.url_id JOIN {$p}facture f ON f.rowid = pf.fk_facture
            WHERE bu.type = 'payment' AND bu.fk_bank IN ($ids)") as $r) $inv[(int) $r['fk_bank']][] = ['id' => (int) $r['fk_facture'], 'ref' => $r['ref']];
    }
    foreach ($lines as &$l) { $l['id'] = (int) $l['id']; $l['amount'] = round((float) $l['amount'], 2); $l['invoices'] = $inv[$l['id']] ?? []; }
    unset($l);
    return $lines;
}

/* ------------------------------------------------------------- camt_match */

if ($action === 'camt_match') {
    twf_require_post();
    $entries = twb_entries_param();
    $accounts = twb_accounts();
    $accountId = (int) GETPOST('account_id', 'int');
    $warnings = [];

    // Compte : choisi, sinon reconnu par l'IBAN du relevé
    $ibans = array_values(array_unique(array_filter(array_map(fn($e) => twb_iban($e['iban'] ?? ''), $entries))));
    $detected = 0;
    foreach ($accounts as $a) if ($a['iban'] && in_array($a['iban'], $ibans, true)) { $detected = $a['id']; break; }
    if (!$accountId) $accountId = $detected;
    $account = $accountId ? twb_account($accountId) : null;
    if ($accountId && !$account) { $warnings[] = 'Compte bancaire choisi introuvable ou clôturé.'; $accountId = 0; }
    if ($account && $account['iban'] && $ibans && !in_array($account['iban'], $ibans, true)) $warnings[] = 'L’IBAN du relevé ('.implode(', ', $ibans).') ne correspond pas au compte choisi ('.$account['label'].' — '.$account['iban'].'). Vérifiez le compte avant de valider.';
    if (count($ibans) > 1) $warnings[] = 'Le lot contient plusieurs comptes ('.implode(', ', $ibans).') : importez un fichier par compte.';
    if (!$accounts) $warnings[] = 'Aucun compte bancaire actif dans Dolibarr : les encaissements ne pourront pas être enregistrés.';
    if (!twb_ensure_table()) $warnings[] = 'Table de suivi des imports impossible à créer : l’enregistrement est bloqué pour éviter les doublons (droits CREATE de l’utilisateur MySQL ?).';

    $done = twb_done_keys(array_map(fn($e) => (string) ($e['key'] ?? ''), $entries));
    $invoices = twb_open_invoices();
    $idx = twm_build_index($invoices);

    // Factures déjà payées citées (pour expliquer « déjà encaissée »)
    $paidIdx = [];
    $dates = array_filter(array_map(fn($e) => twb_date($e['booking_date'] ?? ''), $entries));
    $minD = $dates ? min($dates) : date('Y-m-d'); $maxD = $dates ? max($dates) : date('Y-m-d');
    foreach (twf_q('SELECT f.rowid AS id, f.ref, f.ref_client, f.fk_soc AS socid, s.nom AS thirdparty, 0 AS remaining FROM '.MAIN_DB_PREFIX.'facture f LEFT JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = f.fk_soc WHERE '.twf_ent('f', 'invoice')." AND (f.paye = 1 OR f.fk_statut = 2) AND f.datef >= DATE_SUB('$minD', INTERVAL 2 YEAR)") as $r) $paidIdx[] = $r;
    $paidIdx = twm_build_index($paidIdx);

    $bankLines = $accountId ? twb_open_bank_lines($accountId, $minD, $maxD) : [];
    $usedLines = [];
    $rows = [];
    foreach ($entries as $e) {
        $key = (string) ($e['key'] ?? '');
        $amount = round((float) ($e['amount'] ?? 0), 2);
        $credit = ($e['direction'] ?? 'credit') === 'credit';
        $signed = $credit ? $amount : -$amount;
        $date = twb_date($e['booking_date'] ?? '');
        $row = ['key' => $key, 'state' => 'review', 'action' => 'none', 'invoice_id' => 0, 'bank_line_id' => 0, 'candidates' => [], 'bank_lines' => [], 'checks' => [], 'blocking' => ''];

        if ($key === '') { $row['state'] = 'error'; $row['blocking'] = 'Transaction sans identifiant'; $rows[] = $row; continue; }
        if (isset($done[$key])) {
            $d = $done[$key];
            $row['state'] = 'done';
            $row['blocking'] = $d['action'] === 'ignored' ? 'Déjà mise de côté le '.substr((string) $d['datec'], 0, 10) : 'Déjà importée le '.substr((string) $d['datec'], 0, 10).($d['invoice_ref'] ? ' (facture '.$d['invoice_ref'].')' : '');
            $rows[] = $row; continue;
        }
        if (!empty($e['reversal'])) { $row['state'] = 'skip'; $row['blocking'] = 'Extourne (annulation bancaire) : à traiter manuellement dans Dolibarr'; }
        elseif (strtoupper((string) ($e['status'] ?? 'BOOK')) !== 'BOOK') { $row['state'] = 'skip'; $row['blocking'] = 'Écriture non comptabilisée par la banque (statut '.($e['status'] ?? '?').') : attendre le relevé définitif'; }
        elseif ($amount <= 0) { $row['state'] = 'skip'; $row['blocking'] = 'Montant nul'; }
        elseif ($account && strtoupper((string) ($e['currency'] ?? '')) !== $account['currency']) { $row['state'] = 'skip'; $row['blocking'] = 'Devise '.($e['currency'] ?? '?').' différente de celle du compte ('.$account['currency'].')'; }
        elseif (!$date) { $row['state'] = 'skip'; $row['blocking'] = 'Date de comptabilisation absente'; }
        elseif ($date > date('Y-m-d', strtotime('+1 day'))) { $row['state'] = 'skip'; $row['blocking'] = 'Date dans le futur ('.$date.')'; }

        // Écriture bancaire déjà saisie (même montant signé, ±7 jours, non rapprochée)
        if ($row['state'] === 'review' && $date) {
            foreach ($bankLines as $bl) {
                if (isset($usedLines[$bl['id']]) || abs($bl['amount'] - $signed) > 0.005) continue;
                $days = abs((strtotime($bl['dateo']) - strtotime($date)) / 86400);
                if ($days > 7) continue;
                $row['bank_lines'][] = ['id' => $bl['id'], 'date' => $bl['dateo'], 'label' => $bl['label'], 'amount' => $bl['amount'], 'days' => (int) $days, 'invoices' => $bl['invoices']];
            }
            usort($row['bank_lines'], fn($a, $b) => (count($b['invoices']) <=> count($a['invoices'])) ?: ($a['days'] <=> $b['days']));
            $row['bank_lines'] = array_slice($row['bank_lines'], 0, 5);
        }

        if ($row['state'] === 'review' && $credit) {
            $row['candidates'] = twm_candidates($e, $idx);
            foreach ($row['candidates'] as &$cand) {
                $inv = $idx['inv'][$cand['invoice_id']];
                $cand += ['ref' => $inv['ref'], 'thirdparty' => $inv['thirdparty'], 'remaining' => $inv['remaining'], 'due' => $inv['due']];
            }
            unset($cand);
            $best = $row['candidates'][0] ?? null;
            // Écriture déjà présente liée à un paiement : rapprocher, ne surtout pas ré-encaisser
            $linked = null;
            foreach ($row['bank_lines'] as $bl) if ($bl['invoices']) { $linked = $bl; break; }
            if ($linked) {
                $row['state'] = 'reconcile'; $row['action'] = 'reconcile'; $row['bank_line_id'] = $linked['id']; $usedLines[$linked['id']] = true;
                $row['checks'][] = 'Paiement déjà saisi dans Dolibarr (facture '.implode(', ', array_column($linked['invoices'], 'ref')).', écriture #'.$linked['id'].') : rapprochement seul, aucun nouvel encaissement.';
            } elseif ($best) {
                $row['invoice_id'] = $best['invoice_id'];
                if ($row['bank_lines']) {
                    $row['checks'][] = 'Attention : une écriture bancaire du même montant existe déjà (non rapprochée, #'.$row['bank_lines'][0]['id'].' « '.$row['bank_lines'][0]['label'].' »). Vérifiez qu’il ne s’agit pas d’un doublon avant d’encaisser.';
                    $row['state'] = 'review';
                } elseif ($best['auto']) { $row['state'] = 'matched'; $row['action'] = 'pay'; }
            } else {
                // Rien d'ouvert : la facture citée est-elle déjà payée ?
                $paid = array_keys(array_filter(twm_cited($e, $paidIdx), fn($k) => $k === 'ref'));
                if ($paid) {
                    $pi = $paidIdx['inv'][$paid[0]];
                    $row['checks'][] = 'La facture '.$pi['ref'].' citée est déjà payée : probablement déjà saisie. Rapprochez l’écriture existante ou traitez le trop-perçu manuellement.';
                    $row['paid_invoice'] = ['id' => (int) $pi['id'], 'ref' => $pi['ref']];
                }
                if ($row['bank_lines']) { $row['checks'][] = 'Écriture bancaire non rapprochée du même montant trouvée : rapprochement possible.'; }
                $row['state'] = 'unmatched';
            }
        } elseif ($row['state'] === 'review' && !$credit) {
            $row['state'] = $row['bank_lines'] ? 'reconcile' : 'debit';
            if ($row['bank_lines'] && count($row['bank_lines']) === 1) { $row['action'] = 'reconcile'; $row['bank_line_id'] = $row['bank_lines'][0]['id']; $usedLines[$row['bank_line_id']] = true; }
            $row['checks'][] = $row['bank_lines'] ? 'Débit : écriture correspondante trouvée dans Dolibarr.' : 'Débit sans écriture correspondante : saisir le paiement fournisseur/frais dans Dolibarr, puis relancer l’import.';
        }
        $row['amount'] = $amount;
        $rows[] = $row;
    }

    // Plusieurs paiements du lot sur la même facture : pas de dépassement du reste dû
    $alloc = twm_allocate(array_map(fn($r) => ['key' => $r['key'], 'amount' => $r['amount'] ?? 0, 'invoice_id' => $r['action'] === 'pay' ? $r['invoice_id'] : 0, 'auto' => $r['action'] === 'pay'], $rows), $idx);
    foreach ($alloc as $i => $a) if ($a['conflict']) { $rows[$i]['action'] = 'none'; $rows[$i]['state'] = 'review'; $rows[$i]['checks'][] = $a['conflict']; }

    $open = [];
    foreach ($invoices as $inv) $open[] = ['id' => (int) $inv['id'], 'ref' => $inv['ref'], 'thirdparty' => $inv['thirdparty'], 'remaining' => round((float) $inv['remaining'], 2), 'due' => $inv['due']];
    usort($open, fn($a, $b) => strcmp((string) $a['thirdparty'], (string) $b['thirdparty']) ?: strcmp($a['ref'], $b['ref']));

    $settings = twf_settings();
    tw_json(['ok' => true, 'account_id' => $accountId, 'detected_account_id' => $detected, 'accounts' => $accounts,
        'payment_modes' => $settings['payment_modes'], 'rows' => $rows, 'open_invoices' => $open,
        'tracking_ok' => twb_ensure_table(), 'warnings' => array_values(array_unique(array_merge($warnings, $GLOBALS['TWF_WARNINGS'])))]);
}

/* ------------------------------------------------------------- camt_apply */

/** Marque une écriture comme rapprochée. */
function twb_mark_reconciled($bankLineId, $releve) {
    global $db, $user;
    $cols = tw_pc_columns('bank');
    $set = ['rappro = 1'];
    if (isset($cols['num_releve'])) $set[] = "num_releve = '".$db->escape($releve)."'";
    if (isset($cols['fk_user_rappro'])) $set[] = 'fk_user_rappro = '.(int) ($user->id ?? 0);
    return (bool) $db->query('UPDATE '.MAIN_DB_PREFIX.'bank SET '.implode(', ', $set).' WHERE rowid = '.(int) $bankLineId);
}

function twb_releve_default($date) { return $date ? substr(str_replace('-', '', $date), 0, 6) : date('Ym'); }

if ($action === 'camt_apply') {
    global $db, $user, $conf;
    twf_require_post();
    if (empty($user->id)) tw_json(['ok' => false, 'error' => 'Aucun utilisateur Dolibarr pour signer les écritures : choisissez-le dans la configuration du module Twitten Bridge.'], 500);
    if (!twb_ensure_table()) tw_json(['ok' => false, 'error' => 'Table de suivi des imports indisponible : enregistrement bloqué pour éviter les doublons. Vérifiez les droits MySQL (CREATE TABLE).'], 500);
    $entries = twb_entries_param();
    $accountId = (int) GETPOST('account_id', 'int');
    $account = twb_account($accountId);
    if (!$account) tw_json(['ok' => false, 'error' => 'Compte bancaire obligatoire', 'field' => 'account_id'], 422);
    $modeId = (int) GETPOST('mode_id', 'int');
    $modes = array_map('intval', array_column(twf_settings()['payment_modes'], 'id'));
    if (!$modeId || !in_array($modeId, $modes, true)) tw_json(['ok' => false, 'error' => 'Mode de règlement obligatoire', 'field' => 'mode_id'], 422);
    $reconcile = (int) GETPOST('reconcile', 'int') === 1;
    $releveIn = trim((string) GETPOST('releve', 'alphanohtml'));
    if ($releveIn !== '' && !preg_match('/^[A-Za-z0-9._\-\/ ]{1,50}$/', $releveIn)) tw_json(['ok' => false, 'error' => 'N° de relevé invalide (lettres, chiffres, . _ - / ; 50 caractères max.)', 'field' => 'releve'], 422);

    require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
    require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
    $modeCode = dol_getIdFromCode($db, $modeId, 'c_paiement', 'id', 'code', 1);
    $results = []; $sum = ['paid' => 0, 'reconciled' => 0, 'ignored' => 0, 'errors' => 0, 'skipped' => 0, 'amount' => 0.0];
    $started = microtime(true);

    foreach ($entries as $e) {
        $key = (string) ($e['key'] ?? ''); $act = (string) ($e['action'] ?? 'none');
        $amount = round((float) ($e['amount'] ?? 0), 2);
        $date = twb_date($e['booking_date'] ?? '');
        $credit = ($e['direction'] ?? 'credit') === 'credit';
        $res = ['key' => $key, 'ok' => false, 'action' => $act, 'message' => ''];
        $fail = function ($msg) use (&$res, &$sum, $db) { $db->rollback(); $res['message'] = $msg; $sum['errors']++; };
        if (microtime(true) - $started > 100) { $res['message'] = 'Non traité : délai dépassé, relancez l’import pour les lignes restantes.'; $sum['skipped']++; $results[] = $res; continue; }
        if (!in_array($act, ['pay', 'reconcile', 'ignore'], true)) { $sum['skipped']++; continue; }
        if ($key === '' || strlen($key) > 128) { $res['message'] = 'Identifiant de transaction invalide'; $sum['errors']++; $results[] = $res; continue; }
        if (!$date) { $res['message'] = 'Date de transaction invalide'; $sum['errors']++; $results[] = $res; continue; }

        $db->begin();
        // 1) verrou anti-doublon : la clé unique échoue si la transaction a déjà été traitée (même en parallèle)
        $ins = 'INSERT INTO '.MAIN_DB_PREFIX.TWB_IMPORT_TABLE.' (entity, entry_key, action, fk_account, statement, booking_date, amount, currency, reference, debtor, fk_user, datec) VALUES ('
            .(int) $conf->entity.", '".$db->escape($key)."', '".($act === 'ignore' ? 'ignored' : $db->escape($act))."', ".$accountId.", '".$db->escape(dol_trunc((string) ($e['statement_id'] ?? ''), 60, 'right', 'UTF-8', 1))."', '".$date."', "
            .($credit ? $amount : -$amount).", '".$db->escape(substr((string) ($e['currency'] ?? ''), 0, 3))."', '".$db->escape(dol_trunc((string) ($e['reference'] ?? ''), 60, 'right', 'UTF-8', 1))."', '"
            .$db->escape(dol_trunc((string) ($e['debtor'] ?? ''), 120, 'right', 'UTF-8', 1))."', ".(int) $user->id.", '".$db->idate(dol_now())."')";
        if (!$db->query($ins)) {
            $db->rollback();
            $dupe = twb_done_keys([$key]);
            $res['message'] = $dupe ? 'Déjà traitée auparavant — ignorée (aucun doublon créé)' : 'Enregistrement du suivi impossible : '.$db->lasterror();
            $dupe ? $sum['skipped']++ : $sum['errors']++;
            $results[] = $res; continue;
        }
        $trackId = (int) $db->last_insert_id(MAIN_DB_PREFIX.TWB_IMPORT_TABLE);
        $releve = $releveIn !== '' ? $releveIn : twb_releve_default($date);

        if ($act === 'ignore') {
            $db->commit(); $res['ok'] = true; $res['message'] = 'Mise de côté (ne sera plus proposée)'; $sum['ignored']++; $results[] = $res; continue;
        }

        if ($act === 'reconcile') {
            $bl = (int) ($e['bank_line_id'] ?? 0);
            $line = $bl ? twf_one('SELECT rowid, fk_account, amount, rappro FROM '.MAIN_DB_PREFIX.'bank WHERE rowid = '.$bl) : [];
            if (!$line) { $fail('Écriture bancaire #'.$bl.' introuvable'); $results[] = $res; continue; }
            if ((int) $line['fk_account'] !== $accountId) { $fail('L’écriture #'.$bl.' appartient à un autre compte'); $results[] = $res; continue; }
            if ((int) $line['rappro'] === 1) { $fail('L’écriture #'.$bl.' est déjà rapprochée'); $results[] = $res; continue; }
            if (abs((float) $line['amount'] - ($credit ? $amount : -$amount)) > 0.005) { $fail('Montant différent de l’écriture #'.$bl.' ('.price($line['amount']).')'); $results[] = $res; continue; }
            if (!twb_mark_reconciled($bl, $releve)) { $fail('Rapprochement refusé : '.$db->lasterror()); $results[] = $res; continue; }
            $db->query('UPDATE '.MAIN_DB_PREFIX.TWB_IMPORT_TABLE.' SET fk_bank = '.$bl.' WHERE rowid = '.$trackId);
            $db->commit();
            $res += ['bank_line_id' => $bl]; $res['ok'] = true; $res['message'] = 'Écriture #'.$bl.' rapprochée (relevé '.$releve.')'; $sum['reconciled']++; $results[] = $res; continue;
        }

        // act === 'pay'
        if (!$credit) { $fail('Un débit ne peut pas encaisser une facture client'); $results[] = $res; continue; }
        if (!empty($e['reversal'])) { $fail('Extourne : encaissement interdit'); $results[] = $res; continue; }
        if (strtoupper((string) ($e['status'] ?? 'BOOK')) !== 'BOOK') { $fail('Écriture non comptabilisée par la banque'); $results[] = $res; continue; }
        if (strtoupper((string) ($e['currency'] ?? '')) !== $account['currency']) { $fail('Devise '.($e['currency'] ?? '?').' ≠ devise du compte '.$account['currency']); $results[] = $res; continue; }
        if ($amount <= 0) { $fail('Montant invalide'); $results[] = $res; continue; }
        if ($date > date('Y-m-d', strtotime('+1 day'))) { $fail('Date dans le futur'); $results[] = $res; continue; }
        $fid = (int) ($e['invoice_id'] ?? 0);
        $f = new Facture($db);
        if (!$fid || $f->fetch($fid) <= 0) { $fail('Facture à encaisser introuvable'); $results[] = $res; continue; }
        if (!in_array((int) $f->entity, array_map('intval', explode(',', getEntity('invoice', 1))), true)) { $fail('Facture hors entité'); $results[] = $res; continue; }
        $st = (int) ($f->status ?? $f->statut);
        if ($st !== 1 || (int) $f->paye) { $fail('La facture '.$f->ref.' n’est plus ouverte (déjà payée, abandonnée ou brouillon)'); $results[] = $res; continue; }
        if ((int) $f->type === 2) { $fail('La facture '.$f->ref.' est un avoir'); $results[] = $res; continue; }
        $am = twf_invoice_amounts($f);
        if ($amount - $am['remaining'] > 0.01) { $fail('Montant '.price($amount).' supérieur au reste dû de '.$f->ref.' ('.price($am['remaining']).')'); $results[] = $res; continue; }

        $pay = new Paiement($db);
        $pay->datepaye = dol_mktime(12, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
        $pay->amounts = [$fid => price2num($amount)];
        $pay->multicurrency_amounts = [];
        $pay->paiementid = $modeId;
        $pay->paiementcode = $modeCode;
        $num = dol_trunc((string) (($e['reference'] ?? '') ?: ($e['end_to_end'] ?? '')), 50, 'right', 'UTF-8', 1);
        $pay->num_payment = $num; $pay->num_paiement = $num;
        $note = trim('Import camt.054'.(!empty($e['statement_id']) ? ' '.$e['statement_id'] : '').' — '.($e['debtor'] ?? '').(!empty($e['message']) ? ' — '.$e['message'] : ''));
        $pay->note_private = $note; $pay->note = $note;
        $pid = $pay->create($user, 1);
        if ($pid < 0) { $fail('Paiement refusé par Dolibarr : '.($pay->error ?: implode(', ', (array) $pay->errors))); $results[] = $res; continue; }
        $bankLine = $pay->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $accountId, dol_trunc((string) ($e['debtor'] ?? ''), 60, 'right', 'UTF-8', 1), '');
        if ($bankLine <= 0) { $fail('Écriture bancaire impossible : '.($pay->error ?: implode(', ', (array) $pay->errors))); $results[] = $res; continue; }
        if ($reconcile && !twb_mark_reconciled($bankLine, $releve)) { $fail('Rapprochement impossible : '.$db->lasterror()); $results[] = $res; continue; }
        $db->query('UPDATE '.MAIN_DB_PREFIX.TWB_IMPORT_TABLE.' SET fk_facture = '.$fid.', fk_paiement = '.(int) $pid.', fk_bank = '.(int) $bankLine.' WHERE rowid = '.$trackId);
        $db->commit();
        $f2 = new Facture($db); $f2->fetch($fid); $after = twf_invoice_amounts($f2);
        $res['ok'] = true; $res += ['invoice_id' => $fid, 'invoice_ref' => $f->ref, 'payment_id' => (int) $pid, 'bank_line_id' => (int) $bankLine, 'remaining' => $after['remaining']];
        $res['message'] = price($amount).' encaissé sur '.$f->ref.($after['remaining'] <= 0.005 ? ' — facture soldée' : ' — reste '.price($after['remaining'])).($reconcile ? ' — rapproché' : '');
        $sum['paid']++; $sum['amount'] += $amount;
        $results[] = $res;
    }
    $sum['amount'] = round($sum['amount'], 2);
    $msg = [];
    if ($sum['paid']) $msg[] = $sum['paid'].' encaissement(s) ('.price($sum['amount']).')';
    if ($sum['reconciled']) $msg[] = $sum['reconciled'].' rapprochement(s)';
    if ($sum['ignored']) $msg[] = $sum['ignored'].' mise(s) de côté';
    if ($sum['skipped']) $msg[] = $sum['skipped'].' ignorée(s)';
    if ($sum['errors']) $msg[] = $sum['errors'].' erreur(s) — détail ligne par ligne';
    tw_json(['ok' => $sum['errors'] === 0, 'partial' => $sum['errors'] > 0 && ($sum['paid'] + $sum['reconciled'] + $sum['ignored']) > 0,
        'message' => $msg ? implode(' · ', $msg) : 'Aucune ligne à traiter', 'error' => $sum['errors'] ? implode(' · ', $msg) : null, 'summary' => $sum, 'results' => $results]);
}

/* ------------------------------------------------- rapprochement manuel */

if ($action === 'bank_unreconciled') {
    $p = MAIN_DB_PREFIX;
    $accounts = twb_accounts();
    $accountId = (int) GETPOST('account_id', 'int');
    if (!$accountId && $accounts) $accountId = $accounts[0]['id'];
    if ($accountId && !twb_account($accountId)) tw_json(['ok' => false, 'error' => 'Compte bancaire introuvable', 'field' => 'account_id'], 404);
    $from = twf_date_param('date_from', ''); $to = twf_date_param('date_to', '');
    $dir = GETPOST('direction', 'aZ09');
    $where = ['b.fk_account = '.$accountId, '(b.rappro = 0 OR b.rappro IS NULL)'];
    if ($from) $where[] = "b.dateo >= '$from'";
    if ($to) $where[] = "b.dateo <= '$to'";
    if ($dir === 'credit') $where[] = 'b.amount > 0'; elseif ($dir === 'debit') $where[] = 'b.amount < 0';
    $lines = $accountId && tw_pc_table_exists('bank') ? twf_q("SELECT b.rowid AS id, b.dateo, b.datev, b.amount, b.label, b.num_chq, b.fk_type FROM {$p}bank b WHERE ".implode(' AND ', $where).' ORDER BY b.dateo DESC, b.rowid DESC LIMIT 500') : [];
    $links = [];
    if ($lines && tw_pc_table_exists('bank_url')) {
        $ids = implode(',', array_map(fn($l) => (int) $l['id'], $lines));
        foreach (twf_q("SELECT bu.fk_bank, bu.type, bu.url_id, bu.label FROM {$p}bank_url bu WHERE bu.fk_bank IN ($ids)") as $r) $links[(int) $r['fk_bank']][] = $r;
        foreach (twf_q("SELECT bu.fk_bank, f.rowid AS id, f.ref FROM {$p}bank_url bu JOIN {$p}paiement_facture pf ON pf.fk_paiement = bu.url_id JOIN {$p}facture f ON f.rowid = pf.fk_facture WHERE bu.type = 'payment' AND bu.fk_bank IN ($ids)") as $r) $links['inv'][(int) $r['fk_bank']][] = ['id' => (int) $r['id'], 'ref' => $r['ref']];
    }
    $sumIn = 0; $sumOut = 0;
    foreach ($lines as &$l) {
        $l['id'] = (int) $l['id']; $l['amount'] = round((float) $l['amount'], 2);
        $l['invoices'] = $links['inv'][$l['id']] ?? [];
        $l['links'] = array_map(fn($x) => ['type' => $x['type'], 'label' => $x['label']], $links[$l['id']] ?? []);
        $l['url'] = dol_buildpath('/compta/bank/line.php?rowid='.$l['id'], 2);
        if ($l['amount'] >= 0) $sumIn += $l['amount']; else $sumOut += $l['amount'];
    }
    unset($l);
    $balance = $accountId ? twf_num("SELECT SUM(amount) AS v FROM {$p}bank WHERE fk_account = $accountId") : 0;
    $reconciled = $accountId ? twf_num("SELECT SUM(amount) AS v FROM {$p}bank WHERE fk_account = $accountId AND rappro = 1") : 0;
    $lastReleve = $accountId && isset(tw_pc_columns('bank')['num_releve']) ? (twf_one("SELECT num_releve AS v FROM {$p}bank WHERE fk_account = $accountId AND rappro = 1 AND num_releve IS NOT NULL AND num_releve <> '' ORDER BY dateo DESC, rowid DESC LIMIT 1")['v'] ?? '') : '';
    tw_json(['ok' => true, 'account_id' => $accountId, 'accounts' => $accounts, 'lines' => $lines,
        'totals' => ['count' => count($lines), 'credit' => round($sumIn, 2), 'debit' => round($sumOut, 2), 'balance' => $balance, 'reconciled_balance' => $reconciled, 'last_releve' => $lastReleve, 'truncated' => count($lines) >= 500],
        'dolibarr_url' => $accountId ? dol_buildpath('/compta/bank/bankentries_list.php?id='.$accountId.'&search_conciliated=0', 2) : '',
        'warnings' => array_values(array_unique($GLOBALS['TWF_WARNINGS']))]);
}

if ($action === 'bank_reconcile') {
    global $db;
    twf_require_post();
    $accountId = (int) GETPOST('account_id', 'int');
    if (!twb_account($accountId)) tw_json(['ok' => false, 'error' => 'Compte bancaire obligatoire', 'field' => 'account_id'], 422);
    $releve = trim((string) GETPOST('releve', 'alphanohtml'));
    if ($releve === '' || !preg_match('/^[A-Za-z0-9._\-\/ ]{1,50}$/', $releve)) tw_json(['ok' => false, 'error' => 'N° de relevé obligatoire (lettres, chiffres, . _ - / ; 50 caractères max.)', 'field' => 'releve'], 422);
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) GETPOST('ids', 'alphanohtml'))))));
    if (!$ids) tw_json(['ok' => false, 'error' => 'Aucune écriture sélectionnée'], 422);
    if (count($ids) > 500) tw_json(['ok' => false, 'error' => '500 écritures maximum par rapprochement'], 422);
    $in = implode(',', $ids);
    $found = twf_q('SELECT rowid FROM '.MAIN_DB_PREFIX."bank WHERE rowid IN ($in) AND fk_account = $accountId AND (rappro = 0 OR rappro IS NULL)");
    if (count($found) !== count($ids)) tw_json(['ok' => false, 'error' => (count($ids) - count($found)).' écriture(s) déjà rapprochée(s) ou d’un autre compte : rechargez la page.'], 409);
    $db->begin();
    foreach ($ids as $id) if (!twb_mark_reconciled($id, $releve)) { $db->rollback(); tw_json(['ok' => false, 'error' => 'Rapprochement refusé : '.$db->lasterror()], 500); }
    $db->commit();
    tw_json(['ok' => true, 'message' => count($ids).' écriture(s) rapprochée(s) — relevé '.$releve, 'count' => count($ids)]);
}

if ($action === 'bank_unreconcile') {
    global $db;
    twf_require_post();
    $id = (int) GETPOST('id', 'int');
    $line = $id ? twf_one('SELECT b.rowid, b.fk_account, b.rappro FROM '.MAIN_DB_PREFIX.'bank b WHERE b.rowid = '.$id) : [];
    if (!$line || !twb_account((int) $line['fk_account'])) tw_json(['ok' => false, 'error' => 'Écriture introuvable'], 404);
    if ((int) $line['rappro'] !== 1) tw_json(['ok' => true, 'message' => 'Écriture déjà non rapprochée']);
    $cols = tw_pc_columns('bank');
    $set = ['rappro = 0']; if (isset($cols['num_releve'])) $set[] = 'num_releve = NULL';
    if (!$db->query('UPDATE '.MAIN_DB_PREFIX.'bank SET '.implode(', ', $set).' WHERE rowid = '.$id)) tw_json(['ok' => false, 'error' => $db->lasterror()], 500);
    tw_json(['ok' => true, 'message' => 'Rapprochement annulé pour l’écriture #'.$id]);
}
