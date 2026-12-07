<?php
/**
 * Twitten Bridge — Module Finance, Comptabilité & Statistiques (V11)
 *
 * Inclus par api.php APRÈS le contrôle de la clé API et la déclaration des helpers
 * (fetch_all, tw_json, tw_pc_*). Toutes les lectures sont tolérantes au schéma :
 * une table/colonne absente produit un avertissement, jamais une fiche cassée.
 *
 * Lecture :  finance_overview, finance_settings, stats_overview,
 *            invoice_list, supplier_invoice_list, propal_list, invoice_cockpit
 * Écriture : invoice_payment_add, invoice_status_action, invoice_update_header
 *            (POST obligatoire, utilisateur technique Dolibarr chargé par tw_bridge_user()).
 */

if (!defined('DOL_VERSION')) { exit; }

$GLOBALS['TWF_WARNINGS'] = [];

/* ----------------------------------------------------------------- helpers */

function twf_warn($msg) { $GLOBALS['TWF_WARNINGS'][] = $msg; }

/** Requête tolérante : en cas d'erreur SQL on journalise et on renvoie [] au lieu de tuer la réponse. */
function twf_q($sql) {
    global $db; $out = [];
    $res = $db->query($sql);
    if (!$res) { dol_syslog('twittenbridge finance: '.$db->lasterror().' | '.$sql, LOG_ERR); twf_warn('Lecture partielle ('.mb_substr((string) $db->lasterror(), 0, 140).')'); return []; }
    while ($o = $db->fetch_object($res)) $out[] = (array) $o;
    return $out;
}
function twf_one($sql) { $r = twf_q($sql); return $r ? $r[0] : []; }
function twf_num($sql, $k = 'v') { $r = twf_one($sql); return round((float) ($r[$k] ?? 0), 2); }
function twf_int($sql, $k = 'v') { $r = twf_one($sql); return (int) ($r[$k] ?? 0); }

function twf_ent($alias, $element) { return $alias.'.entity IN ('.getEntity($element, 1).')'; }

function twf_date_param($name, $default) {
    $v = trim((string) GETPOST($name, 'alphanohtml'));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : $default;
}

/** Période [from, to] validée (par défaut : année en cours). */
function twf_period() {
    $from = twf_date_param('date_from', date('Y-01-01'));
    $to   = twf_date_param('date_to', date('Y-m-d'));
    if ($from > $to) { $tmp = $from; $from = $to; $to = $tmp; }
    return [$from, $to];
}

function twf_between($col, $from, $to) {
    return $col." BETWEEN '".$from." 00:00:00' AND '".$to." 23:59:59'";
}

function twf_require_post() {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') tw_json(['ok' => false, 'error' => 'Méthode POST obligatoire pour cette action'], 405);
}

function twf_amount($v) {
    $v = str_replace(["'", ' ', "\xc2\xa0"], '', (string) $v);
    $v = str_replace(',', '.', $v);
    return is_numeric($v) ? round((float) $v, 2) : null;
}

/** Colonne TVA selon la version de Dolibarr (total_tva récent, tva ancien). */
function twf_vat_col($table) { return tw_pc_column($table, ['total_tva', 'tva']) ?: 'total_tva'; }

/** Jointures « déjà payé » + « avoirs/acomptes consommés » pour factures clients. */
function twf_customer_paid_join($alias = 'f') {
    $p = MAIN_DB_PREFIX;
    $j = " LEFT JOIN (SELECT fk_facture, SUM(amount) AS paid FROM {$p}paiement_facture GROUP BY fk_facture) pf ON pf.fk_facture = {$alias}.rowid";
    if (tw_pc_table_exists('societe_remise_except') && isset(tw_pc_columns('societe_remise_except')['fk_facture'])) {
        $j .= " LEFT JOIN (SELECT fk_facture, SUM(amount_ttc) AS used FROM {$p}societe_remise_except WHERE fk_facture IS NOT NULL GROUP BY fk_facture) rx ON rx.fk_facture = {$alias}.rowid";
    }
    return $j;
}
function twf_customer_remain($alias = 'f') {
    $hasRx = tw_pc_table_exists('societe_remise_except') && isset(tw_pc_columns('societe_remise_except')['fk_facture']);
    return "({$alias}.total_ttc - COALESCE(pf.paid,0)".($hasRx ? ' - COALESCE(rx.used,0)' : '').')';
}
function twf_supplier_paid_join($alias = 'ff') {
    $p = MAIN_DB_PREFIX;
    if (!tw_pc_table_exists('paiementfourn_facturefourn')) return '';
    return " LEFT JOIN (SELECT fk_facturefourn, SUM(amount) AS paid FROM {$p}paiementfourn_facturefourn GROUP BY fk_facturefourn) pff ON pff.fk_facturefourn = {$alias}.rowid";
}
function twf_supplier_remain($alias = 'ff') {
    return tw_pc_table_exists('paiementfourn_facturefourn') ? "({$alias}.total_ttc - COALESCE(pff.paid,0))" : "({$alias}.total_ttc)";
}

function twf_invoice_type_label($t) {
    $map = [0 => 'Standard', 1 => 'Remplacement', 2 => 'Avoir', 3 => 'Acompte', 4 => 'Proforma', 5 => 'Situation'];
    return $map[(int) $t] ?? 'Type '.(int) $t;
}

/** Statut lisible d'une facture (client ou fournisseur). */
function twf_invoice_status($status, $paye, $due, $remaining = null) {
    $status = (int) $status; $today = date('Y-m-d');
    if ($status === 0) return ['code' => 'draft', 'label' => 'Brouillon', 'class' => 'secondary'];
    if ($status === 3) return ['code' => 'abandoned', 'label' => 'Abandonnée', 'class' => 'dark'];
    if ($status === 2 || (int) $paye === 1) return ['code' => 'paid', 'label' => 'Payée', 'class' => 'success'];
    $due = $due ? substr((string) $due, 0, 10) : '';
    if ($remaining !== null && $remaining > 0 && $remaining < 0.005) return ['code' => 'paid', 'label' => 'Soldée', 'class' => 'success'];
    if ($due && $due < $today) return ['code' => 'late', 'label' => 'En retard', 'class' => 'danger'];
    return ['code' => 'open', 'label' => 'À encaisser', 'class' => 'warning'];
}

function twf_paging() {
    $limit = max(1, min(200, (int) (GETPOST('limit', 'int') ?: 50)));
    $page  = max(1, (int) (GETPOST('page', 'int') ?: 1));
    return [$limit, $page, ($page - 1) * $limit];
}

/** Liste des mois YYYY-MM entre deux dates (max 36). */
function twf_months($from, $to) {
    $out = []; $cur = strtotime(substr($from, 0, 7).'-01'); $end = strtotime(substr($to, 0, 7).'-01');
    while ($cur <= $end && count($out) < 36) { $out[] = date('Y-m', $cur); $cur = strtotime('+1 month', $cur); }
    return $out;
}
function twf_series($months, $rows, $key = 'm', $val = 'v') {
    $idx = []; foreach ($rows as $r) $idx[$r[$key]] = round((float) $r[$val], 2);
    $out = []; foreach ($months as $m) $out[] = $idx[$m] ?? 0.0;
    return $out;
}

/* ------------------------------------------------------- réglages partagés */

function twf_settings() {
    $p = MAIN_DB_PREFIX;
    $banks = [];
    if (tw_pc_table_exists('bank_account')) {
        $banks = twf_q("SELECT ba.rowid AS id, ba.ref, ba.label, ba.currency_code AS currency FROM {$p}bank_account ba WHERE ".twf_ent('ba', 'bank_account')." AND ba.clos = 0 ORDER BY ba.label");
    }
    return [
        'payment_modes' => tw_pc_table_exists('c_paiement') ? twf_q("SELECT id, code, libelle AS label FROM {$p}c_paiement WHERE active = 1 ORDER BY libelle") : [],
        'payment_terms' => tw_pc_table_exists('c_payment_term') ? twf_q("SELECT rowid AS id, code, libelle AS label FROM {$p}c_payment_term WHERE active = 1 ORDER BY sortorder, rowid") : [],
        'bank_accounts' => $banks,
        'bank_required' => count($banks) > 0,
        'close_codes_paid' => [
            ['code' => 'discount_vat', 'label' => 'Escompte accordé (TVA régularisée)'],
            ['code' => 'bankcharge', 'label' => 'Frais bancaires / différence de change'],
            ['code' => 'badcustomer', 'label' => 'Client mauvais payeur (perte)'],
            ['code' => 'other', 'label' => 'Autre raison'],
        ],
        'close_codes_cancel' => [
            ['code' => 'badcustomer', 'label' => 'Client mauvais payeur'],
            ['code' => 'abandon', 'label' => 'Abandon (autre raison)'],
            ['code' => 'replaced', 'label' => 'Remplacée par une autre facture'],
        ],
        'today' => date('Y-m-d'),
    ];
}

if ($action === 'finance_settings') {
    tw_json(['ok' => true, 'settings' => twf_settings()]);
}

/* ------------------------------------------------------ FINANCE OVERVIEW */

if ($action === 'finance_overview') {
    $p = MAIN_DB_PREFIX;
    [$from, $to] = twf_period();
    $scope = GETPOST('scope', 'aZ09') ?: 'full';
    $today = date('Y-m-d');
    $fEnt = twf_ent('f', 'invoice');
    $vatF = twf_vat_col('facture');
    $hasSupplier = tw_pc_table_exists('facture_fourn');
    $remain = twf_customer_remain('f');
    $paidJoin = twf_customer_paid_join('f');

    // Encours clients (toutes périodes confondues : c'est une photo à date)
    $open = twf_one("SELECT COUNT(*) AS n, SUM($remain) AS amount,
            SUM(CASE WHEN f.date_lim_reglement < '$today' THEN $remain ELSE 0 END) AS late_amount,
            SUM(CASE WHEN f.date_lim_reglement < '$today' THEN 1 ELSE 0 END) AS late_n
        FROM {$p}facture f $paidJoin WHERE $fEnt AND f.fk_statut = 1 AND f.paye = 0 AND f.type <> 2");
    // Avoirs validés non encore imputés/remboursés : présentés à part (ils ne réduisent pas une créance précise)
    $creditOpen = twf_num("SELECT SUM(-$remain) AS v FROM {$p}facture f $paidJoin WHERE $fEnt AND f.fk_statut = 1 AND f.paye = 0 AND f.type = 2");
    $draft = twf_one("SELECT COUNT(*) AS n, SUM(f.total_ttc) AS amount FROM {$p}facture f WHERE $fEnt AND f.fk_statut = 0");

    $kpis = [
        'receivable' => round((float) ($open['amount'] ?? 0), 2),
        'receivable_count' => (int) ($open['n'] ?? 0),
        'overdue' => round((float) ($open['late_amount'] ?? 0), 2),
        'overdue_count' => (int) ($open['late_n'] ?? 0),
        'draft_amount' => round((float) ($draft['amount'] ?? 0), 2),
        'draft_count' => (int) ($draft['n'] ?? 0),
        'credit_notes_open' => $creditOpen,
    ];

    if ($hasSupplier) {
        $sRemain = twf_supplier_remain('ff'); $sJoin = twf_supplier_paid_join('ff'); $ffEnt = twf_ent('ff', 'supplier_invoice');
        $sopen = twf_one("SELECT COUNT(*) AS n, SUM($sRemain) AS amount,
                SUM(CASE WHEN ff.date_lim_reglement < '$today' THEN $sRemain ELSE 0 END) AS late_amount,
                SUM(CASE WHEN ff.date_lim_reglement BETWEEN '$today' AND DATE_ADD('$today', INTERVAL 7 DAY) THEN $sRemain ELSE 0 END) AS due7
            FROM {$p}facture_fourn ff $sJoin WHERE $ffEnt AND ff.fk_statut = 1 AND ff.paye = 0");
        $kpis['payable'] = round((float) ($sopen['amount'] ?? 0), 2);
        $kpis['payable_count'] = (int) ($sopen['n'] ?? 0);
        $kpis['payable_overdue'] = round((float) ($sopen['late_amount'] ?? 0), 2);
        $kpis['payable_due_7d'] = round((float) ($sopen['due7'] ?? 0), 2);
    } else {
        $kpis += ['payable' => 0, 'payable_count' => 0, 'payable_overdue' => 0, 'payable_due_7d' => 0];
    }

    // Trésorerie
    $banks = [];
    if (tw_pc_table_exists('bank_account') && tw_pc_table_exists('bank')) {
        $banks = twf_q("SELECT ba.rowid AS id, ba.ref, ba.label, ba.currency_code AS currency,
                COALESCE(SUM(b.amount),0) AS balance, SUM(CASE WHEN b.rappro = 0 THEN 1 ELSE 0 END) AS unreconciled
            FROM {$p}bank_account ba LEFT JOIN {$p}bank b ON b.fk_account = ba.rowid
            WHERE ".twf_ent('ba', 'bank_account')." AND ba.clos = 0 GROUP BY ba.rowid, ba.ref, ba.label, ba.currency_code ORDER BY ba.label");
        foreach ($banks as &$b) { $b['balance'] = round((float) $b['balance'], 2); $b['unreconciled'] = (int) $b['unreconciled']; $b['url'] = dol_buildpath('/compta/bank/bankentries_list.php?id='.(int) $b['id'], 2); }
        unset($b);
    }
    $kpis['cash'] = round(array_sum(array_column($banks, 'balance')), 2);
    $kpis['net_position'] = round($kpis['cash'] + $kpis['receivable'] - $kpis['payable'], 2);

    if ($scope === 'summary') {
        tw_json(['ok' => true, 'period' => ['from' => $from, 'to' => $to], 'kpis' => $kpis, 'warnings' => $GLOBALS['TWF_WARNINGS']]);
    }

    // Activité de la période
    $per = twf_between('f.datef', $from, $to);
    $inv = twf_one("SELECT COUNT(*) AS n, SUM(f.total_ht) AS ht, SUM(f.$vatF) AS tva, SUM(f.total_ttc) AS ttc,
            SUM(CASE WHEN f.type = 2 THEN f.total_ttc ELSE 0 END) AS credit_notes
        FROM {$p}facture f WHERE $fEnt AND f.fk_statut IN (1,2) AND $per");
    $collected = twf_num("SELECT SUM(pf.amount) AS v FROM {$p}paiement_facture pf
        JOIN {$p}paiement pa ON pa.rowid = pf.fk_paiement JOIN {$p}facture f ON f.rowid = pf.fk_facture
        WHERE $fEnt AND ".twf_between('pa.datep', $from, $to));
    $delay = twf_one("SELECT AVG(DATEDIFF(pa.datep, f.datef)) AS avg_days,
            AVG(CASE WHEN f.date_lim_reglement IS NOT NULL THEN DATEDIFF(pa.datep, f.date_lim_reglement) END) AS avg_late
        FROM {$p}paiement_facture pf JOIN {$p}paiement pa ON pa.rowid = pf.fk_paiement JOIN {$p}facture f ON f.rowid = pf.fk_facture
        WHERE $fEnt AND f.type <> 2 AND ".twf_between('pa.datep', $from, $to));

    // Comparaison N-1 même période
    $pFrom = date('Y-m-d', strtotime($from.' -1 year')); $pTo = date('Y-m-d', strtotime($to.' -1 year'));
    $prevHt = twf_num("SELECT SUM(f.total_ht) AS v FROM {$p}facture f WHERE $fEnt AND f.fk_statut IN (1,2) AND ".twf_between('f.datef', $pFrom, $pTo));

    // DSO (délai moyen d'encaissement) sur les 90 derniers jours
    $ttc90 = twf_num("SELECT SUM(f.total_ttc) AS v FROM {$p}facture f WHERE $fEnt AND f.fk_statut IN (1,2) AND f.datef >= DATE_SUB('$today', INTERVAL 90 DAY)");

    $purchases = ['ht' => 0, 'ttc' => 0, 'paid' => 0, 'tva' => 0];
    if ($hasSupplier) {
        $vatFF = twf_vat_col('facture_fourn');
        $pp = twf_one("SELECT SUM(ff.total_ht) AS ht, SUM(ff.$vatFF) AS tva, SUM(ff.total_ttc) AS ttc FROM {$p}facture_fourn ff
            WHERE ".twf_ent('ff', 'supplier_invoice')." AND ff.fk_statut IN (1,2) AND ".twf_between('ff.datef', $from, $to));
        $purchases['ht'] = round((float) ($pp['ht'] ?? 0), 2);
        $purchases['tva'] = round((float) ($pp['tva'] ?? 0), 2);
        $purchases['ttc'] = round((float) ($pp['ttc'] ?? 0), 2);
        if (tw_pc_table_exists('paiementfourn') && tw_pc_table_exists('paiementfourn_facturefourn')) {
            $purchases['paid'] = twf_num("SELECT SUM(pff.amount) AS v FROM {$p}paiementfourn_facturefourn pff
                JOIN {$p}paiementfourn pa ON pa.rowid = pff.fk_paiementfourn JOIN {$p}facture_fourn ff ON ff.rowid = pff.fk_facturefourn
                WHERE ".twf_ent('ff', 'supplier_invoice')." AND ".twf_between('pa.datep', $from, $to));
        }
    }

    $kpis += [
        'invoiced_ht' => round((float) ($inv['ht'] ?? 0), 2),
        'invoiced_ttc' => round((float) ($inv['ttc'] ?? 0), 2),
        'invoiced_count' => (int) ($inv['n'] ?? 0),
        'credit_notes' => round((float) ($inv['credit_notes'] ?? 0), 2),
        'collected' => $collected,
        'purchases_ht' => $purchases['ht'],
        'supplier_paid' => $purchases['paid'],
        'gross_margin_ht' => round((float) ($inv['ht'] ?? 0) - $purchases['ht'], 2),
        'cash_flow' => round($collected - $purchases['paid'], 2),
        'previous_ht' => $prevHt,
        'growth_pct' => $prevHt != 0.0 ? round(((float) ($inv['ht'] ?? 0) - $prevHt) / abs($prevHt) * 100, 1) : null,
        'avg_payment_days' => isset($delay['avg_days']) ? round((float) $delay['avg_days'], 1) : null,
        'avg_late_days' => isset($delay['avg_late']) ? round((float) $delay['avg_late'], 1) : null,
        'dso_days' => $ttc90 > 0 ? round($kpis['receivable'] / $ttc90 * 90, 0) : null,
    ];
    $kpis['margin_pct'] = $kpis['invoiced_ht'] != 0.0 ? round($kpis['gross_margin_ht'] / $kpis['invoiced_ht'] * 100, 1) : null;

    // Balance âgée clients / fournisseurs
    $agingSql = function ($table, $alias, $remainExpr, $join, $entWhere) use ($p, $today) {
        return "SELECT
            SUM(CASE WHEN $alias.date_lim_reglement IS NULL OR $alias.date_lim_reglement >= '$today' THEN $remainExpr ELSE 0 END) AS not_due,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) BETWEEN 1 AND 30 THEN $remainExpr ELSE 0 END) AS d30,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) BETWEEN 31 AND 60 THEN $remainExpr ELSE 0 END) AS d60,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) BETWEEN 61 AND 90 THEN $remainExpr ELSE 0 END) AS d90,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) > 90 THEN $remainExpr ELSE 0 END) AS d90p,
            SUM(CASE WHEN $alias.date_lim_reglement IS NULL OR $alias.date_lim_reglement >= '$today' THEN 1 ELSE 0 END) AS n_not_due,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) BETWEEN 1 AND 30 THEN 1 ELSE 0 END) AS n_d30,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) BETWEEN 31 AND 60 THEN 1 ELSE 0 END) AS n_d60,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) BETWEEN 61 AND 90 THEN 1 ELSE 0 END) AS n_d90,
            SUM(CASE WHEN DATEDIFF('$today', $alias.date_lim_reglement) > 90 THEN 1 ELSE 0 END) AS n_d90p
            FROM {$p}$table $alias $join WHERE $entWhere AND $alias.fk_statut = 1 AND $alias.paye = 0";
    };
    $shapeAging = function ($r) {
        $labels = ['not_due' => 'Non échu', 'd30' => '1–30 j', 'd60' => '31–60 j', 'd90' => '61–90 j', 'd90p' => '> 90 j'];
        $out = [];
        foreach ($labels as $k => $l) $out[] = ['key' => $k, 'label' => $l, 'amount' => round((float) ($r[$k] ?? 0), 2), 'count' => (int) ($r['n_'.$k] ?? 0)];
        return $out;
    };
    $aging = ['customers' => $shapeAging(twf_one($agingSql('facture', 'f', $remain, $paidJoin, $fEnt.' AND f.type <> 2')))];
    $aging['suppliers'] = $hasSupplier ? $shapeAging(twf_one($agingSql('facture_fourn', 'ff', twf_supplier_remain('ff'), twf_supplier_paid_join('ff'), twf_ent('ff', 'supplier_invoice')))) : [];

    // Évolution mensuelle
    $months = twf_months($from, $to);
    if (count($months) < 2) $months = twf_months(date('Y-m-01', strtotime($to.' -11 months')), $to);
    $mFrom = $months[0].'-01'; $mTo = date('Y-m-t', strtotime(end($months).'-01'));
    $monthly = [
        'months' => $months,
        'invoiced_ht' => twf_series($months, twf_q("SELECT DATE_FORMAT(f.datef,'%Y-%m') AS m, SUM(f.total_ht) AS v FROM {$p}facture f WHERE $fEnt AND f.fk_statut IN (1,2) AND ".twf_between('f.datef', $mFrom, $mTo)." GROUP BY m")),
        'collected' => twf_series($months, twf_q("SELECT DATE_FORMAT(pa.datep,'%Y-%m') AS m, SUM(pf.amount) AS v FROM {$p}paiement_facture pf JOIN {$p}paiement pa ON pa.rowid = pf.fk_paiement JOIN {$p}facture f ON f.rowid = pf.fk_facture WHERE $fEnt AND ".twf_between('pa.datep', $mFrom, $mTo)." GROUP BY m")),
        'purchases_ht' => $hasSupplier ? twf_series($months, twf_q("SELECT DATE_FORMAT(ff.datef,'%Y-%m') AS m, SUM(ff.total_ht) AS v FROM {$p}facture_fourn ff WHERE ".twf_ent('ff', 'supplier_invoice')." AND ff.fk_statut IN (1,2) AND ".twf_between('ff.datef', $mFrom, $mTo)." GROUP BY m")) : array_fill(0, count($months), 0),
    ];

    // Échéancier des encaissements attendus (factures ouvertes, 6 prochains mois + retard)
    $forecastRows = twf_q("SELECT CASE WHEN f.date_lim_reglement < '$today' THEN 'retard' ELSE DATE_FORMAT(COALESCE(f.date_lim_reglement, f.datef),'%Y-%m') END AS m, SUM($remain) AS v
        FROM {$p}facture f $paidJoin WHERE $fEnt AND f.fk_statut = 1 AND f.paye = 0 AND f.type <> 2 GROUP BY m ORDER BY m");
    $forecast = [];
    foreach ($forecastRows as $r) $forecast[] = ['month' => $r['m'], 'amount' => round((float) $r['v'], 2)];
    usort($forecast, fn($a, $b) => ($a['month'] === 'retard' ? -1 : ($b['month'] === 'retard' ? 1 : strcmp($a['month'], $b['month']))));

    // TVA de la période (base « convenue » : date de facture)
    $vat = ['collected' => [], 'deductible' => [], 'collected_total' => 0, 'deductible_total' => 0, 'net_due' => 0];
    $vatRows = twf_q("SELECT fd.tva_tx AS rate, SUM(fd.total_ht) AS base, SUM(fd.total_tva) AS tva FROM {$p}facturedet fd JOIN {$p}facture f ON f.rowid = fd.fk_facture
        WHERE $fEnt AND f.fk_statut IN (1,2) AND $per GROUP BY fd.tva_tx ORDER BY fd.tva_tx DESC");
    foreach ($vatRows as $r) $vat['collected'][] = ['rate' => (float) $r['rate'], 'base' => round((float) $r['base'], 2), 'vat' => round((float) $r['tva'], 2)];
    if ($hasSupplier && tw_pc_table_exists('facture_fourn_det')) {
        $vatDet = tw_pc_column('facture_fourn_det', ['total_tva', 'tva']) ?: 'tva';
        $dRows = twf_q("SELECT fd.tva_tx AS rate, SUM(fd.total_ht) AS base, SUM(fd.$vatDet) AS tva FROM {$p}facture_fourn_det fd JOIN {$p}facture_fourn ff ON ff.rowid = fd.fk_facture_fourn
            WHERE ".twf_ent('ff', 'supplier_invoice')." AND ff.fk_statut IN (1,2) AND ".twf_between('ff.datef', $from, $to)." GROUP BY fd.tva_tx ORDER BY fd.tva_tx DESC");
        foreach ($dRows as $r) $vat['deductible'][] = ['rate' => (float) $r['rate'], 'base' => round((float) $r['base'], 2), 'vat' => round((float) $r['tva'], 2)];
    }
    $vat['collected_total'] = round(array_sum(array_column($vat['collected'], 'vat')), 2);
    $vat['deductible_total'] = round(array_sum(array_column($vat['deductible'], 'vat')), 2);
    $vat['net_due'] = round($vat['collected_total'] - $vat['deductible_total'], 2);

    // Factures en retard (top 15) — avec montant restant, prêtes pour action
    $overdue = twf_q("SELECT f.rowid AS id, f.ref, f.datef, f.date_lim_reglement AS due, f.total_ttc, $remain AS remaining,
            DATEDIFF('$today', f.date_lim_reglement) AS days_late, s.rowid AS socid, s.nom AS thirdparty, s.email
        FROM {$p}facture f $paidJoin LEFT JOIN {$p}societe s ON s.rowid = f.fk_soc
        WHERE $fEnt AND f.fk_statut = 1 AND f.paye = 0 AND f.type <> 2 AND f.date_lim_reglement < '$today'
        ORDER BY f.date_lim_reglement ASC LIMIT 15");
    foreach ($overdue as &$o) { $o['remaining'] = round((float) $o['remaining'], 2); $o['days_late'] = (int) $o['days_late']; }
    unset($o);

    // Top débiteurs
    $debtors = twf_q("SELECT s.rowid AS socid, s.nom AS thirdparty, COUNT(*) AS n, SUM($remain) AS remaining,
            SUM(CASE WHEN f.date_lim_reglement < '$today' THEN $remain ELSE 0 END) AS overdue, MIN(f.date_lim_reglement) AS oldest_due
        FROM {$p}facture f $paidJoin LEFT JOIN {$p}societe s ON s.rowid = f.fk_soc
        WHERE $fEnt AND f.fk_statut = 1 AND f.paye = 0 AND f.type <> 2 GROUP BY s.rowid, s.nom HAVING remaining > 0.009 ORDER BY remaining DESC LIMIT 10");
    foreach ($debtors as &$d) { $d['remaining'] = round((float) $d['remaining'], 2); $d['overdue'] = round((float) $d['overdue'], 2); }
    unset($d);

    // Fournisseurs à payer prochainement
    $toPay = [];
    if ($hasSupplier) {
        $sRemain = twf_supplier_remain('ff');
        $toPay = twf_q("SELECT ff.rowid AS id, ff.ref, ff.ref_supplier, ff.date_lim_reglement AS due, ff.total_ttc, $sRemain AS remaining, s.nom AS thirdparty
            FROM {$p}facture_fourn ff ".twf_supplier_paid_join('ff')." LEFT JOIN {$p}societe s ON s.rowid = ff.fk_soc
            WHERE ".twf_ent('ff', 'supplier_invoice')." AND ff.fk_statut = 1 AND ff.paye = 0
            ORDER BY (ff.date_lim_reglement IS NULL), ff.date_lim_reglement ASC LIMIT 12");
        foreach ($toPay as &$t) { $t['remaining'] = round((float) $t['remaining'], 2); $t['url'] = dol_buildpath('/fourn/facture/card.php?facid='.(int) $t['id'], 2); }
        unset($t);
    }

    // Derniers encaissements
    $numCol = tw_pc_column('paiement', ['num_payment', 'num_paiement']);
    $payments = twf_q("SELECT pa.rowid AS id, pa.ref, pa.datep, pf.amount, ".($numCol ? "pa.$numCol" : "''")." AS num, cp.libelle AS mode,
            f.rowid AS invoice_id, f.ref AS invoice_ref, s.nom AS thirdparty
        FROM {$p}paiement_facture pf JOIN {$p}paiement pa ON pa.rowid = pf.fk_paiement JOIN {$p}facture f ON f.rowid = pf.fk_facture
        LEFT JOIN {$p}societe s ON s.rowid = f.fk_soc LEFT JOIN {$p}c_paiement cp ON cp.id = pa.fk_paiement
        WHERE $fEnt ORDER BY pa.datep DESC, pa.rowid DESC LIMIT 12");

    tw_json([
        'ok' => true,
        'period' => ['from' => $from, 'to' => $to, 'previous_from' => $pFrom, 'previous_to' => $pTo],
        'kpis' => $kpis, 'aging' => $aging, 'monthly' => $monthly, 'forecast' => $forecast, 'vat' => $vat,
        'overdue' => $overdue, 'debtors' => $debtors, 'supplier_due' => $toPay, 'payments' => $payments, 'banks' => $banks,
        'warnings' => array_values(array_unique($GLOBALS['TWF_WARNINGS'])),
    ]);
}

/* ------------------------------------------------------- STATISTIQUES */

if ($action === 'stats_overview') {
    $p = MAIN_DB_PREFIX;
    $year = (int) (GETPOST('year', 'int') ?: date('Y'));
    if ($year < 2000 || $year > 2100) $year = (int) date('Y');
    $prev = $year - 1;
    $fEnt = twf_ent('f', 'invoice');
    $valid = "f.fk_statut IN (1,2)";

    $byMonth = function ($y) use ($p, $fEnt, $valid) {
        $rows = twf_q("SELECT MONTH(f.datef) AS m, SUM(f.total_ht) AS v, COUNT(*) AS n FROM {$p}facture f WHERE $fEnt AND $valid AND YEAR(f.datef) = $y GROUP BY MONTH(f.datef)");
        $v = array_fill(1, 12, 0.0); $n = array_fill(1, 12, 0);
        foreach ($rows as $r) { $v[(int) $r['m']] = round((float) $r['v'], 2); $n[(int) $r['m']] = (int) $r['n']; }
        return ['amounts' => array_values($v), 'counts' => array_values($n)];
    };
    $cur = $byMonth($year); $old = $byMonth($prev);

    // Cumul N vs N-1 à date équivalente
    $cutoff = $year == (int) date('Y') ? date('m-d') : '12-31';
    $ytd = twf_num("SELECT SUM(f.total_ht) AS v FROM {$p}facture f WHERE $fEnt AND $valid AND f.datef BETWEEN '$year-01-01' AND '$year-$cutoff'");
    $ytdPrev = twf_num("SELECT SUM(f.total_ht) AS v FROM {$p}facture f WHERE $fEnt AND $valid AND f.datef BETWEEN '$prev-01-01' AND '$prev-$cutoff'");
    $count = twf_int("SELECT COUNT(*) AS v FROM {$p}facture f WHERE $fEnt AND $valid AND f.type <> 2 AND YEAR(f.datef) = $year");
    $customers = twf_int("SELECT COUNT(DISTINCT f.fk_soc) AS v FROM {$p}facture f WHERE $fEnt AND $valid AND YEAR(f.datef) = $year");

    $topClients = twf_q("SELECT s.rowid AS socid, s.nom AS thirdparty,
            SUM(CASE WHEN YEAR(f.datef) = $year THEN f.total_ht ELSE 0 END) AS amount,
            SUM(CASE WHEN YEAR(f.datef) = $year THEN 1 ELSE 0 END) AS n,
            SUM(CASE WHEN YEAR(f.datef) = $prev THEN f.total_ht ELSE 0 END) AS prev_amount
        FROM {$p}facture f LEFT JOIN {$p}societe s ON s.rowid = f.fk_soc
        WHERE $fEnt AND $valid AND YEAR(f.datef) IN ($year, $prev) GROUP BY s.rowid, s.nom
        HAVING amount <> 0 ORDER BY amount DESC LIMIT 15");
    foreach ($topClients as &$c) { $c['amount'] = round((float) $c['amount'], 2); $c['prev_amount'] = round((float) $c['prev_amount'], 2); $c['n'] = (int) $c['n']; }
    unset($c);

    $topProducts = twf_q("SELECT fd.fk_product AS id, COALESCE(pr.ref, '') AS ref, COALESCE(pr.label, 'Lignes libres (sans produit)') AS label,
            SUM(fd.qty) AS qty, SUM(fd.total_ht) AS amount, fd.product_type AS ptype
        FROM {$p}facturedet fd JOIN {$p}facture f ON f.rowid = fd.fk_facture LEFT JOIN {$p}product pr ON pr.rowid = fd.fk_product
        WHERE $fEnt AND $valid AND YEAR(f.datef) = $year GROUP BY fd.fk_product, pr.ref, pr.label, fd.product_type ORDER BY amount DESC LIMIT 15");
    foreach ($topProducts as &$t) { $t['amount'] = round((float) $t['amount'], 2); $t['qty'] = round((float) $t['qty'], 2); }
    unset($t);

    $byType = twf_q("SELECT fd.product_type AS t, SUM(fd.total_ht) AS v FROM {$p}facturedet fd JOIN {$p}facture f ON f.rowid = fd.fk_facture
        WHERE $fEnt AND $valid AND YEAR(f.datef) = $year GROUP BY fd.product_type");
    $mix = ['products' => 0, 'services' => 0];
    foreach ($byType as $r) { if ((int) $r['t'] === 1) $mix['services'] += round((float) $r['v'], 2); else $mix['products'] += round((float) $r['v'], 2); }

    // Entonnoir devis
    $pEnt = twf_ent('pp', 'propal');
    $funnelRows = twf_q("SELECT pp.fk_statut AS st, COUNT(*) AS n, SUM(pp.total_ht) AS v FROM {$p}propal pp WHERE $pEnt AND YEAR(pp.datep) = $year GROUP BY pp.fk_statut");
    $funnel = [];
    foreach ([0 => 'Brouillon', 1 => 'Ouvert', 2 => 'Signé', 3 => 'Refusé', 4 => 'Facturé'] as $k => $l) $funnel[$k] = ['status' => $k, 'label' => $l, 'count' => 0, 'amount' => 0.0];
    foreach ($funnelRows as $r) { $k = (int) $r['st']; if (isset($funnel[$k])) { $funnel[$k]['count'] = (int) $r['n']; $funnel[$k]['amount'] = round((float) $r['v'], 2); } }
    $won = $funnel[2]['count'] + $funnel[4]['count'];
    $decided = $won + $funnel[3]['count'];
    $sent = $decided + $funnel[1]['count'];
    $propalMonthly = twf_q("SELECT MONTH(pp.datep) AS m, COUNT(*) AS n, SUM(CASE WHEN pp.fk_statut IN (2,4) THEN 1 ELSE 0 END) AS won FROM {$p}propal pp WHERE $pEnt AND YEAR(pp.datep) = $year GROUP BY MONTH(pp.datep)");
    $pm = ['created' => array_fill(0, 12, 0), 'won' => array_fill(0, 12, 0)];
    foreach ($propalMonthly as $r) { $pm['created'][(int) $r['m'] - 1] = (int) $r['n']; $pm['won'][(int) $r['m'] - 1] = (int) $r['won']; }

    $newClients = array_fill(0, 12, 0);
    $sEnt = twf_ent('s', 'societe');
    foreach (twf_q("SELECT MONTH(s.datec) AS m, COUNT(*) AS n FROM {$p}societe s WHERE $sEnt AND s.client IN (1,3) AND YEAR(s.datec) = $year GROUP BY MONTH(s.datec)") as $r) $newClients[(int) $r['m'] - 1] = (int) $r['n'];

    $years = array_map(fn($r) => (int) $r['y'], twf_q("SELECT DISTINCT YEAR(f.datef) AS y FROM {$p}facture f WHERE $fEnt AND f.datef IS NOT NULL ORDER BY y DESC LIMIT 10"));
    if (!in_array($year, $years, true)) array_unshift($years, $year);

    $total = array_sum($cur['amounts']);
    tw_json([
        'ok' => true, 'year' => $year, 'previous_year' => $prev, 'years' => $years,
        'kpis' => [
            'revenue_ht' => round($total, 2),
            'revenue_prev_ht' => round(array_sum($old['amounts']), 2),
            'ytd' => $ytd, 'ytd_prev' => $ytdPrev,
            'ytd_growth_pct' => $ytdPrev != 0.0 ? round(($ytd - $ytdPrev) / abs($ytdPrev) * 100, 1) : null,
            'invoice_count' => $count,
            'avg_invoice_ht' => $count ? round($total / $count, 2) : 0,
            'active_customers' => $customers,
            'revenue_per_customer' => $customers ? round($total / $customers, 2) : 0,
            'conversion_pct' => $decided ? round($won / $decided * 100, 1) : null,
            'win_rate_sent_pct' => $sent ? round($won / $sent * 100, 1) : null,
            'pipeline_open_ht' => $funnel[1]['amount'],
            'new_customers' => array_sum($newClients),
            'top_client_share_pct' => ($total > 0 && $topClients) ? round($topClients[0]['amount'] / $total * 100, 1) : null,
        ],
        'monthly' => ['current' => $cur, 'previous' => $old],
        'top_clients' => $topClients, 'top_products' => $topProducts, 'mix' => $mix,
        'funnel' => array_values($funnel), 'propal_monthly' => $pm, 'new_customers_monthly' => $newClients,
        'warnings' => array_values(array_unique($GLOBALS['TWF_WARNINGS'])),
    ]);
}

/* ------------------------------------------------------------ LISTES */

function twf_sort($key, $map, $default) { return $map[$key] ?? $map[$default]; }

if ($action === 'invoice_list' || $action === 'supplier_invoice_list') {
    global $db;
    $p = MAIN_DB_PREFIX; $today = date('Y-m-d');
    $supplier = $action === 'supplier_invoice_list';
    if ($supplier && !tw_pc_table_exists('facture_fourn')) tw_json(['ok' => true, 'items' => [], 'totals' => ['count' => 0], 'warnings' => ['Module factures fournisseurs non activé']]);
    $a = $supplier ? 'ff' : 'f';
    $table = $supplier ? 'facture_fourn' : 'facture';
    $remain = $supplier ? twf_supplier_remain('ff') : twf_customer_remain('f');
    $join = $supplier ? twf_supplier_paid_join('ff') : twf_customer_paid_join('f');
    $where = [twf_ent($a, $supplier ? 'supplier_invoice' : 'invoice')];

    $status = GETPOST('status', 'aZ09') ?: 'all';
    switch ($status) {
        case 'draft': $where[] = "$a.fk_statut = 0"; break;
        case 'open': $where[] = "$a.fk_statut = 1 AND $a.paye = 0"; break;
        case 'late': $where[] = "$a.fk_statut = 1 AND $a.paye = 0 AND $a.date_lim_reglement < '$today'"; break;
        case 'due_soon': $where[] = "$a.fk_statut = 1 AND $a.paye = 0 AND $a.date_lim_reglement BETWEEN '$today' AND DATE_ADD('$today', INTERVAL 15 DAY)"; break;
        case 'paid': $where[] = "($a.fk_statut = 2 OR $a.paye = 1)"; break;
        case 'abandoned': $where[] = "$a.fk_statut = 3"; break;
        case 'credit': $where[] = "$a.type = 2"; break;
    }
    $from = twf_date_param('date_from', ''); $to = twf_date_param('date_to', '');
    if ($from) $where[] = "$a.datef >= '$from'";
    if ($to) $where[] = "$a.datef <= '$to'";
    $socid = (int) GETPOST('socid', 'int'); if ($socid) $where[] = "$a.fk_soc = $socid";
    $q = trim((string) GETPOST('q', 'alphanohtml'));
    if ($q !== '') {
        $like = $db->escape('%'.$q.'%');
        $extra = $supplier ? " OR $a.ref_supplier LIKE '$like'" : " OR $a.ref_client LIKE '$like'";
        $where[] = "($a.ref LIKE '$like' OR s.nom LIKE '$like'$extra)";
    }
    $w = implode(' AND ', $where);
    $order = twf_sort(GETPOST('sort', 'aZ09'), [
        'date_desc' => "$a.datef DESC, $a.rowid DESC", 'date_asc' => "$a.datef ASC, $a.rowid ASC",
        'due_asc' => "($a.date_lim_reglement IS NULL), $a.date_lim_reglement ASC", 'amount_desc' => "$a.total_ttc DESC",
        'remaining_desc' => 'remaining DESC', 'client_asc' => 's.nom ASC', 'ref_desc' => "$a.ref DESC",
    ], 'date_desc');
    [$limit, $page, $offset] = twf_paging();

    $refExtra = $supplier ? "$a.ref_supplier AS ref_ext" : "$a.ref_client AS ref_ext";
    $items = twf_q("SELECT $a.rowid AS id, $a.ref, $refExtra, $a.type, $a.datef, $a.date_lim_reglement AS due, $a.fk_statut AS status, $a.paye,
            $a.total_ht, $a.total_ttc, $remain AS remaining, s.rowid AS socid, s.nom AS thirdparty, s.email
        FROM {$p}$table $a $join LEFT JOIN {$p}societe s ON s.rowid = $a.fk_soc
        WHERE $w ORDER BY $order LIMIT $limit OFFSET $offset");
    foreach ($items as &$it) {
        $it['remaining'] = ((int) $it['status'] === 1 && !(int) $it['paye']) ? round((float) $it['remaining'], 2) : 0.0;
        $it['status_info'] = twf_invoice_status($it['status'], $it['paye'], $it['due'], $it['remaining']);
        $it['type_label'] = twf_invoice_type_label($it['type']);
        $it['days_late'] = ($it['status_info']['code'] === 'late') ? (int) floor((strtotime($today) - strtotime(substr($it['due'], 0, 10))) / 86400) : 0;
        $it['dolibarr_url'] = $supplier ? dol_buildpath('/fourn/facture/card.php?facid='.(int) $it['id'], 2) : dol_buildpath('/compta/facture/card.php?facid='.(int) $it['id'], 2);
    }
    unset($it);
    $tot = twf_one("SELECT COUNT(*) AS n, SUM($a.total_ht) AS ht, SUM($a.total_ttc) AS ttc,
            SUM(CASE WHEN $a.fk_statut = 1 AND $a.paye = 0 THEN $remain ELSE 0 END) AS remaining
        FROM {$p}$table $a $join LEFT JOIN {$p}societe s ON s.rowid = $a.fk_soc WHERE $w");
    // Compteurs par statut (pour les onglets de filtre)
    $ent = twf_ent($a, $supplier ? 'supplier_invoice' : 'invoice');
    $c = twf_one("SELECT SUM($a.fk_statut = 0) AS draft, SUM($a.fk_statut = 1 AND $a.paye = 0) AS open,
            SUM($a.fk_statut = 1 AND $a.paye = 0 AND $a.date_lim_reglement < '$today') AS late,
            SUM($a.fk_statut = 2 OR $a.paye = 1) AS paid, SUM($a.fk_statut = 3) AS abandoned, COUNT(*) AS all_n
        FROM {$p}$table $a WHERE $ent");
    tw_json(['ok' => true, 'items' => $items, 'page' => $page, 'limit' => $limit,
        'totals' => ['count' => (int) ($tot['n'] ?? 0), 'ht' => round((float) ($tot['ht'] ?? 0), 2), 'ttc' => round((float) ($tot['ttc'] ?? 0), 2), 'remaining' => round((float) ($tot['remaining'] ?? 0), 2)],
        'counters' => array_map('intval', $c ?: []),
        'warnings' => array_values(array_unique($GLOBALS['TWF_WARNINGS']))]);
}

if ($action === 'propal_list') {
    global $db;
    $p = MAIN_DB_PREFIX; $today = date('Y-m-d');
    $where = [twf_ent('pp', 'propal')];
    $status = GETPOST('status', 'aZ09') ?: 'all';
    $map = ['draft' => 'pp.fk_statut = 0', 'open' => 'pp.fk_statut = 1', 'signed' => 'pp.fk_statut = 2', 'refused' => 'pp.fk_statut = 3', 'billed' => 'pp.fk_statut = 4',
        'expired' => "pp.fk_statut = 1 AND pp.fin_validite < '$today'", 'to_bill' => 'pp.fk_statut = 2'];
    if (isset($map[$status])) $where[] = $map[$status];
    $from = twf_date_param('date_from', ''); $to = twf_date_param('date_to', '');
    if ($from) $where[] = "pp.datep >= '$from'";
    if ($to) $where[] = "pp.datep <= '$to'";
    $socid = (int) GETPOST('socid', 'int'); if ($socid) $where[] = "pp.fk_soc = $socid";
    $q = trim((string) GETPOST('q', 'alphanohtml'));
    if ($q !== '') { $like = $db->escape('%'.$q.'%'); $where[] = "(pp.ref LIKE '$like' OR pp.ref_client LIKE '$like' OR s.nom LIKE '$like')"; }
    $w = implode(' AND ', $where);
    $order = twf_sort(GETPOST('sort', 'aZ09'), ['date_desc' => 'pp.datep DESC, pp.rowid DESC', 'date_asc' => 'pp.datep ASC', 'amount_desc' => 'pp.total_ht DESC',
        'validity_asc' => '(pp.fin_validite IS NULL), pp.fin_validite ASC', 'client_asc' => 's.nom ASC', 'ref_desc' => 'pp.ref DESC'], 'date_desc');
    [$limit, $page, $offset] = twf_paging();
    $items = twf_q("SELECT pp.rowid AS id, pp.ref, pp.ref_client AS ref_ext, pp.datep, pp.fin_validite AS validity, pp.fk_statut AS status, pp.total_ht, pp.total_ttc,
            s.rowid AS socid, s.nom AS thirdparty FROM {$p}propal pp LEFT JOIN {$p}societe s ON s.rowid = pp.fk_soc WHERE $w ORDER BY $order LIMIT $limit OFFSET $offset");
    foreach ($items as &$it) {
        $it['status_info'] = tw_pc_status($it['status']);
        $it['expired'] = (int) $it['status'] === 1 && !empty($it['validity']) && substr($it['validity'], 0, 10) < $today;
        if ($it['expired']) $it['status_info'] = ['code' => 'expired', 'label' => 'Validité dépassée', 'class' => 'warning'];
        $it['dolibarr_url'] = dol_buildpath('/comm/propal/card.php?id='.(int) $it['id'], 2);
    }
    unset($it);
    $tot = twf_one("SELECT COUNT(*) AS n, SUM(pp.total_ht) AS ht, SUM(pp.total_ttc) AS ttc FROM {$p}propal pp LEFT JOIN {$p}societe s ON s.rowid = pp.fk_soc WHERE $w");
    $c = twf_one("SELECT SUM(pp.fk_statut = 0) AS draft, SUM(pp.fk_statut = 1) AS open, SUM(pp.fk_statut = 2) AS signed, SUM(pp.fk_statut = 3) AS refused,
            SUM(pp.fk_statut = 4) AS billed, SUM(pp.fk_statut = 1 AND pp.fin_validite < '$today') AS expired, COUNT(*) AS all_n FROM {$p}propal pp WHERE ".twf_ent('pp', 'propal'));
    tw_json(['ok' => true, 'items' => $items, 'page' => $page, 'limit' => $limit,
        'totals' => ['count' => (int) ($tot['n'] ?? 0), 'ht' => round((float) ($tot['ht'] ?? 0), 2), 'ttc' => round((float) ($tot['ttc'] ?? 0), 2)],
        'counters' => array_map('intval', $c ?: []), 'warnings' => array_values(array_unique($GLOBALS['TWF_WARNINGS']))]);
}

/* ------------------------------------------------------ COCKPIT FACTURE */

function twf_load_invoice($id) {
    global $db;
    require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
    $f = new Facture($db);
    if ($f->fetch($id) <= 0) tw_json(['ok' => false, 'error' => 'Facture introuvable'], 404);
    if (!in_array((int) $f->entity, array_map('intval', explode(',', getEntity('invoice', 1))), true)) tw_json(['ok' => false, 'error' => 'Facture hors entité'], 403);
    return $f;
}
function twf_invoice_amounts($f) {
    $paid = (float) $f->getSommePaiement();
    $credit = method_exists($f, 'getSumCreditNotesUsed') ? (float) $f->getSumCreditNotesUsed() : 0.0;
    $deposit = method_exists($f, 'getSumDepositsUsed') ? (float) $f->getSumDepositsUsed() : 0.0;
    $remaining = round((float) $f->total_ttc - $paid - $credit - $deposit, 2);
    return ['paid' => round($paid, 2), 'credit_notes_used' => round($credit, 2), 'deposits_used' => round($deposit, 2), 'remaining' => $remaining];
}

if ($action === 'invoice_cockpit') {
    global $db, $conf;
    $p = MAIN_DB_PREFIX;
    $id = (int) GETPOST('id', 'int'); if (!$id) tw_json(['ok' => false, 'error' => 'ID de facture manquant'], 400);
    $f = twf_load_invoice($id);
    $amounts = twf_invoice_amounts($f);
    $status = (int) ($f->status ?? $f->statut);
    $due = $f->date_lim_reglement ? date('Y-m-d', (int) $f->date_lim_reglement) : null;

    $projectCol = tw_pc_column('facture', ['fk_projet', 'fk_project']);
    $head = twf_one('SELECT f.ref_client, f.note_public, f.note_private, f.fk_cond_reglement AS fk_payment_term, f.fk_mode_reglement AS fk_payment_mode, f.close_code, f.close_note,'
        .($projectCol ? " f.$projectCol AS fk_project," : ' NULL AS fk_project,')
        .' s.rowid AS socid, s.nom AS thirdparty, s.email, s.phone, s.address, s.zip, s.town, s.code_client'
        ." FROM {$p}facture f LEFT JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE f.rowid = $id");

    $doc = array_merge($head, [
        'id' => $id, 'ref' => $f->ref, 'type' => (int) $f->type, 'type_label' => twf_invoice_type_label($f->type),
        'status' => $status, 'paye' => (int) $f->paye,
        'date_invoice' => $f->date ? date('Y-m-d', (int) $f->date) : null, 'date_due' => $due,
        'total_ht' => round((float) $f->total_ht, 2), 'total_tva' => round((float) $f->total_tva, 2), 'total_ttc' => round((float) $f->total_ttc, 2),
        'currency' => $f->multicurrency_code ?: ($conf->currency ?? 'CHF'),
    ], $amounts);
    $doc['status_info'] = twf_invoice_status($status, $f->paye, $due, $amounts['remaining']);
    $doc['days_late'] = ($doc['status_info']['code'] === 'late') ? (int) floor((time() - strtotime($due)) / 86400) : 0;
    $doc['dolibarr_url'] = dol_buildpath('/compta/facture/card.php?facid='.$id, 2);
    $doc['thirdparty_url'] = !empty($head['socid']) ? dol_buildpath('/societe/card.php?socid='.(int) $head['socid'], 2) : '';
    $doc['payment_url'] = dol_buildpath('/compta/paiement.php?facid='.$id.'&action=create', 2);
    $doc['credit_note_url'] = dol_buildpath('/compta/facture/card.php?action=create&type=2&fac_avoir='.$id.'&socid='.(int) ($head['socid'] ?? 0), 2);
    $doc['can'] = [
        'edit_lines' => $status === 0,
        'validate' => $status === 0,
        'pay' => $status === 1 && !(int) $f->paye && $amounts['remaining'] > 0,
        'set_paid' => $status === 1 && !(int) $f->paye,
        'set_unpaid' => $status === 2 && $f->close_code !== 'replaced',
        'cancel' => $status === 1 && !(int) $f->paye && $amounts['paid'] == 0.0,
        'set_draft' => $status === 1 && $amounts['paid'] == 0.0 && !(int) $f->paye,
        'credit_note' => in_array($status, [1, 2], true) && (int) $f->type !== 2,
    ];

    $lines = twf_q("SELECT l.rowid, l.fk_product, l.description, l.qty, l.subprice, l.remise_percent, l.tva_tx, l.total_ht, l.total_tva, l.total_ttc, l.product_type, l.rang,
        pr.ref AS product_ref, pr.label AS product_label FROM {$p}facturedet l LEFT JOIN {$p}product pr ON pr.rowid = l.fk_product WHERE l.fk_facture = $id ORDER BY l.rang, l.rowid");

    $numCol = tw_pc_column('paiement', ['num_payment', 'num_paiement']);
    $payments = twf_q("SELECT pa.rowid AS id, pa.ref, pa.datep, pf.amount, ".($numCol ? "pa.$numCol" : "''")." AS num, cp.libelle AS mode, ba.label AS bank
        FROM {$p}paiement_facture pf JOIN {$p}paiement pa ON pa.rowid = pf.fk_paiement LEFT JOIN {$p}c_paiement cp ON cp.id = pa.fk_paiement
        LEFT JOIN {$p}bank b ON b.rowid = pa.fk_bank LEFT JOIN {$p}bank_account ba ON ba.rowid = b.fk_account
        WHERE pf.fk_facture = $id ORDER BY pa.datep DESC");
    foreach ($payments as &$pay) $pay['url'] = dol_buildpath('/compta/paiement/card.php?id='.(int) $pay['id'], 2);
    unset($pay);

    $events = tw_pc_table_exists('actioncomm') ? twf_q("SELECT rowid, label, note_private, note_public, datec, datep, percent FROM {$p}actioncomm WHERE fk_element = $id AND elementtype IN ('facture','invoice') ORDER BY rowid DESC LIMIT 30") : [];

    // Origine (devis / commande) et autres factures ouvertes du client
    $origin = [];
    if (tw_pc_table_exists('element_element')) {
        foreach (twf_q("SELECT fk_source, sourcetype FROM {$p}element_element WHERE fk_target = $id AND targettype = 'facture'") as $ln) {
            $sid = (int) $ln['fk_source'];
            if ($ln['sourcetype'] === 'propal') { $r = twf_one("SELECT rowid AS id, ref, total_ttc FROM {$p}propal WHERE rowid = $sid"); if ($r) { $r['kind'] = 'Devis'; $r['url'] = 'object.php?type=propal&id='.$sid; $origin[] = $r; } }
            if ($ln['sourcetype'] === 'commande') { $r = twf_one("SELECT rowid AS id, ref, total_ttc FROM {$p}commande WHERE rowid = $sid"); if ($r) { $r['kind'] = 'Commande'; $r['url'] = dol_buildpath('/commande/card.php?id='.$sid, 2); $origin[] = $r; } }
        }
    }
    $others = [];
    if (!empty($head['socid'])) {
        $remain = twf_customer_remain('f');
        $others = twf_q("SELECT f.rowid AS id, f.ref, f.date_lim_reglement AS due, $remain AS remaining FROM {$p}facture f ".twf_customer_paid_join('f')."
            WHERE f.fk_soc = ".(int) $head['socid']." AND f.rowid <> $id AND f.fk_statut = 1 AND f.paye = 0 AND ".twf_ent('f', 'invoice')." ORDER BY f.date_lim_reglement LIMIT 10");
        foreach ($others as &$o) { $o['remaining'] = round((float) $o['remaining'], 2); $o['status_info'] = twf_invoice_status(1, 0, $o['due'], $o['remaining']); }
        unset($o);
    }

    $documents = []; $root = '';
    if (!empty($conf->facture->multidir_output[$conf->entity])) $root = $conf->facture->multidir_output[$conf->entity];
    elseif (!empty($conf->facture->dir_output)) $root = $conf->facture->dir_output;
    $dir = rtrim((string) $root, '/').'/'.dol_sanitizeFileName($f->ref);
    if ($root && is_dir($dir)) {
        foreach (scandir($dir) ?: [] as $file) {
            if ($file === '.' || $file === '..' || is_dir($dir.'/'.$file)) continue;
            $documents[] = ['name' => $file, 'size' => filesize($dir.'/'.$file), 'modified' => date('c', filemtime($dir.'/'.$file)), 'url' => tw_pc_document_url('facture', $f->ref.'/'.$file)];
        }
        usort($documents, fn($a, $b) => strcmp($b['modified'], $a['modified']));
    }

    tw_json(['ok' => true, 'doc' => $doc, 'lines' => $lines, 'payments' => $payments, 'events' => $events, 'origin' => $origin,
        'other_open' => $others, 'documents' => $documents, 'settings' => twf_settings(), 'warnings' => array_values(array_unique($GLOBALS['TWF_WARNINGS']))]);
}

/* ----------------------------------------------------- ÉCRITURES FACTURE */

if ($action === 'invoice_payment_add') {
    global $db, $user, $conf;
    twf_require_post();
    $id = (int) GETPOST('id', 'int'); if (!$id) tw_json(['ok' => false, 'error' => 'ID de facture manquant'], 400);
    $f = twf_load_invoice($id);
    $status = (int) ($f->status ?? $f->statut);
    if ($status !== 1 || (int) $f->paye) tw_json(['ok' => false, 'error' => 'Seule une facture validée et non payée peut recevoir un paiement'], 400);
    $amounts = twf_invoice_amounts($f);

    $amount = twf_amount(GETPOST('amount', 'alphanohtml'));
    if ($amount === null || $amount <= 0) tw_json(['ok' => false, 'error' => 'Montant invalide', 'field' => 'amount'], 422);
    if ($amount - $amounts['remaining'] > 0.01) tw_json(['ok' => false, 'error' => 'Le montant dépasse le reste à payer ('.price($amounts['remaining']).')', 'field' => 'amount'], 422);
    $date = twf_date_param('datep', date('Y-m-d'));
    if ($date > date('Y-m-d', strtotime('+1 day'))) tw_json(['ok' => false, 'error' => 'La date de paiement ne peut pas être dans le futur', 'field' => 'datep'], 422);
    $modeId = (int) GETPOST('mode_id', 'int');
    if (!$modeId) tw_json(['ok' => false, 'error' => 'Mode de règlement obligatoire', 'field' => 'mode_id'], 422);
    $accountId = (int) GETPOST('account_id', 'int');
    $settings = twf_settings();
    if ($settings['bank_required'] && !$accountId) tw_json(['ok' => false, 'error' => 'Compte bancaire obligatoire', 'field' => 'account_id'], 422);
    if ($accountId && !in_array($accountId, array_map('intval', array_column($settings['bank_accounts'], 'id')), true)) tw_json(['ok' => false, 'error' => 'Compte bancaire invalide', 'field' => 'account_id'], 422);
    $num = trim((string) GETPOST('num', 'alphanohtml'));
    $note = trim((string) GETPOST('note', 'restricthtml'));

    require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
    $pay = new Paiement($db);
    $pay->datepaye = dol_mktime(12, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    $pay->amounts = [$id => price2num($amount)];
    $pay->multicurrency_amounts = [];
    $pay->paiementid = $modeId;
    $pay->paiementcode = dol_getIdFromCode($db, $modeId, 'c_paiement', 'id', 'code', 1);
    $pay->num_payment = $num; $pay->num_paiement = $num;
    $pay->note_private = $note; $pay->note = $note;

    $db->begin();
    $pid = $pay->create($user, 1);
    if ($pid < 0) { $db->rollback(); tw_json(['ok' => false, 'error' => $pay->error ?: 'Création du paiement refusée par Dolibarr', 'errors' => $pay->errors], 500); }
    if ($accountId) {
        $label = '(CustomerInvoicePayment)';
        $bankLine = $pay->addPaymentToBank($user, 'payment', $label, $accountId, '', '');
        if ($bankLine < 0) { $db->rollback(); tw_json(['ok' => false, 'error' => $pay->error ?: 'Écriture bancaire impossible', 'errors' => $pay->errors], 500); }
    }
    $db->commit();

    $f2 = twf_load_invoice($id);
    $after = twf_invoice_amounts($f2);
    tw_json(['ok' => true, 'message' => 'Paiement de '.price($amount).' enregistré'.($after['remaining'] <= 0.005 ? ' — facture soldée' : ' — reste '.price($after['remaining'])),
        'payment_id' => $pid, 'remaining' => $after['remaining'], 'paid' => (int) $f2->paye]);
}

if ($action === 'invoice_status_action') {
    global $db, $user;
    twf_require_post();
    $id = (int) GETPOST('id', 'int'); if (!$id) tw_json(['ok' => false, 'error' => 'ID de facture manquant'], 400);
    $op = GETPOST('operation', 'aZ09');
    $closeCode = GETPOST('close_code', 'aZ09');
    $closeNote = trim((string) GETPOST('close_note', 'restricthtml'));
    $f = twf_load_invoice($id);
    $status = (int) ($f->status ?? $f->statut);
    $amounts = twf_invoice_amounts($f);
    $res = -1;
    $call = function ($names, ...$args) use ($f) { foreach ((array) $names as $m) if (method_exists($f, $m)) return $f->$m(...$args); return -99; };

    switch ($op) {
        case 'validate':
            if ($status !== 0) tw_json(['ok' => false, 'error' => 'La facture n\'est pas en brouillon'], 400);
            if (count($f->lines) === 0) tw_json(['ok' => false, 'error' => 'Impossible de valider une facture sans ligne'], 400);
            $res = $f->validate($user);
            break;
        case 'set_paid':
            if ($status !== 1 || (int) $f->paye) tw_json(['ok' => false, 'error' => 'La facture n\'est pas ouverte'], 400);
            if ($amounts['remaining'] > 0.005) {
                $allowed = array_column(twf_settings()['close_codes_paid'], 'code');
                if (!in_array($closeCode, $allowed, true)) tw_json(['ok' => false, 'error' => 'Un reste à payer existe : motif de clôture obligatoire', 'field' => 'close_code'], 422);
            } else { $closeCode = ''; }
            $res = $call(['setPaid', 'set_paid'], $user, $closeCode, $closeNote);
            break;
        case 'set_unpaid':
            if ($status !== 2 && !(int) $f->paye) tw_json(['ok' => false, 'error' => 'La facture n\'est pas classée payée'], 400);
            $res = $call(['setUnpaid', 'set_unpaid'], $user);
            break;
        case 'cancel':
            if ($status !== 1 || $amounts['paid'] > 0) tw_json(['ok' => false, 'error' => 'Seule une facture ouverte sans paiement peut être abandonnée'], 400);
            $allowed = array_column(twf_settings()['close_codes_cancel'], 'code');
            if (!in_array($closeCode, $allowed, true)) tw_json(['ok' => false, 'error' => 'Motif d\'abandon obligatoire', 'field' => 'close_code'], 422);
            $res = $call(['setCanceled', 'set_canceled'], $user, $closeCode, $closeNote);
            break;
        case 'set_draft':
            if ($status !== 1 || $amounts['paid'] > 0) tw_json(['ok' => false, 'error' => 'Retour en brouillon impossible (facture payée ou non validée)'], 400);
            $res = $call(['setDraft', 'set_draft'], $user, -1);
            break;
        default:
            tw_json(['ok' => false, 'error' => 'Opération inconnue'], 400);
    }
    if ($res === -99) tw_json(['ok' => false, 'error' => 'Opération non supportée par cette version de Dolibarr'], 501);
    if ($res < 0) tw_json(['ok' => false, 'error' => $f->error ?: 'Dolibarr a refusé l\'opération', 'errors' => $f->errors], 500);
    $labels = ['validate' => 'Facture validée', 'set_paid' => 'Facture classée payée', 'set_unpaid' => 'Facture réouverte (impayée)', 'cancel' => 'Facture abandonnée', 'set_draft' => 'Facture repassée en brouillon'];
    tw_json(['ok' => true, 'message' => $labels[$op]]);
}

if ($action === 'invoice_update_header') {
    global $db;
    twf_require_post();
    $id = (int) GETPOST('id', 'int'); if (!$id) tw_json(['ok' => false, 'error' => 'ID de facture manquant'], 400);
    $f = twf_load_invoice($id);
    $status = (int) ($f->status ?? $f->statut);
    $cols = tw_pc_columns('facture');
    $map = ['ref_client' => 'ref_client', 'date_due' => 'date_lim_reglement', 'fk_payment_term' => 'fk_cond_reglement', 'fk_payment_mode' => 'fk_mode_reglement', 'note_public' => 'note_public', 'note_private' => 'note_private'];
    if ($status === 0) $map['date_invoice'] = 'datef';
    $set = [];
    foreach ($map as $in => $col) {
        if (!isset($cols[$col]) || !array_key_exists($in, $_POST)) continue;
        $v = trim((string) $_POST[$in]);
        if (strpos($in, 'fk_') === 0) $set[] = $col.'='.(($v === '' || $v === '0') ? 'NULL' : (int) $v);
        elseif (strpos($in, 'date_') === 0) {
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) tw_json(['ok' => false, 'error' => 'Date invalide', 'field' => $in], 422);
            $set[] = $col.'='.($v === '' ? 'NULL' : "'".$db->escape($v)."'");
        } else $set[] = $col."='".$db->escape($v)."'";
    }
    if (isset($_POST['date_due'], $_POST['date_invoice']) && $_POST['date_due'] !== '' && $_POST['date_invoice'] !== '' && $_POST['date_due'] < $_POST['date_invoice']) {
        tw_json(['ok' => false, 'error' => 'L\'échéance ne peut pas précéder la date de facture', 'field' => 'date_due'], 422);
    }
    if (!$set) tw_json(['ok' => true, 'message' => 'Aucune modification']);
    $db->begin();
    if (!$db->query('UPDATE '.MAIN_DB_PREFIX.'facture SET '.implode(',', $set).' WHERE rowid='.$id)) { $db->rollback(); tw_json(['ok' => false, 'error' => $db->lasterror()], 500); }
    $db->commit();
    tw_json(['ok' => true, 'message' => 'Informations de la facture enregistrées']);
}
