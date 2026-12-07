<?php
/** Faux Dolibarr minimal (SQLite) pour exécuter le Bridge en test. Ne PAS déployer. */
define('DOL_VERSION', '20.0.0-test');
define('MAIN_DB_PREFIX', 'llx_');
define('DOL_DOCUMENT_ROOT', __DIR__);
class TwMockDb {
    public $pdo; private $err = ''; private $tx = 0; private $last;
    function __construct($file) {
        $this->pdo = new PDO('sqlite:'.$file); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $this->pdo->sqliteCreateFunction('DATEDIFF', fn($a, $b) => ($a && $b) ? (int) round((strtotime(substr($a, 0, 10)) - strtotime(substr($b, 0, 10))) / 86400) : null, 2);
        $this->pdo->sqliteCreateFunction('YEAR', fn($d) => $d ? (int) substr($d, 0, 4) : null, 1);
        $this->pdo->sqliteCreateFunction('MONTH', fn($d) => $d ? (int) substr($d, 5, 2) : null, 1);
        $this->pdo->sqliteCreateFunction('DATE_FORMAT', fn($d, $f) => $d ? date(str_replace(['%Y', '%m', '%d'], ['Y', 'm', 'd'], $f), strtotime($d)) : null, 2);
    }
    function rewrite($sql) {
        if (preg_match("/^SHOW TABLES LIKE '([^']+)'/i", $sql, $m)) return "SELECT name FROM sqlite_master WHERE type='table' AND name='".$m[1]."'";
        if (preg_match('/^SHOW COLUMNS FROM (\w+)/i', $sql, $m)) return "SELECT name AS Field FROM pragma_table_info('".$m[1]."')";
        $sql = preg_replace_callback("/DATE_(SUB|ADD)\(('[^']*'|[\w.]+),\s*INTERVAL\s+(\d+)\s+(DAY|MONTH|YEAR)\)/i", fn($m) => "date(".$m[2].", '".(strtoupper($m[1]) === 'SUB' ? '-' : '+').$m[3].' '.strtolower($m[4])."')", $sql);
        $sql = preg_replace('/integer AUTO_INCREMENT PRIMARY KEY/i', 'integer PRIMARY KEY AUTOINCREMENT', $sql);
        $sql = preg_replace('/\)\s*ENGINE=\w+.*$/is', ')', $sql);
        $sql = preg_replace('/UNIQUE KEY \w+ \(/i', 'UNIQUE (', $sql);
        $sql = preg_replace('/double\(24,8\)/i', 'real', $sql);
        return $sql;
    }
    function query($sql) {
        $st = $this->pdo->query($this->rewrite($sql));
        if (!$st) { $e = $this->pdo->errorInfo(); $this->err = $e[2].' :: '.$sql; return false; }
        if (preg_match('/^\s*INSERT/i', $sql)) $this->last = $this->pdo->lastInsertId();
        return $st;
    }
    function fetch_object($st) { return $st->fetch(PDO::FETCH_OBJ); }
    function num_rows($st) { $rows = $st->fetchAll(); return count($rows); }
    function escape($s) { return str_replace("'", "''", (string) $s); }
    function lasterror() { return $this->err; }
    function last_insert_id($t = '') { return $this->last; }
    function idate($t) { return date('Y-m-d H:i:s', $t); }
    function begin() { if ($this->tx++ === 0) $this->pdo->beginTransaction(); return 1; }
    function commit() { if ($this->tx > 0 && --$this->tx === 0) $this->pdo->commit(); return 1; }
    function rollback() { if ($this->tx > 1) { $this->tx--; return 1; } if ($this->tx === 1) { $this->tx = 0; $this->pdo->rollBack(); } return 1; }
}
$db = new TwMockDb(getenv('TW_TEST_DB'));
$conf = new stdClass; $conf->entity = 1; $conf->currency = 'CHF'; $conf->global = new stdClass; $conf->global->TWITTENBRIDGE_API_KEY = 'testkey';
$user = new stdClass; $langs = new stdClass;
function GETPOST($n, $c = '') { $v = $_POST[$n] ?? $_GET[$n] ?? ''; if ($c === 'int') return (int) $v; if ($c === 'aZ09') return preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $v); return is_string($v) ? $v : ''; }
function getEntity($e, $s = 1) { return '1'; }
function dol_syslog($m, $l = 0) { file_put_contents(getenv('TW_TEST_DB').'.log', $m."\n", FILE_APPEND); }
function dol_buildpath($p, $t = 0) { return 'https://crm.test'.$p; }
function price($v) { return number_format((float) $v, 2, '.', "'"); }
function price2num($v) { return round((float) $v, 2); }
function dol_mktime($h, $i, $s, $m, $d, $y) { return mktime($h, $i, $s, $m, $d, $y); }
function dol_now() { return time(); }
function dol_print_date($t, $f = '') { return date('Y-m-d H:i:s', $t); }
function dol_trunc($s, $n, $t = 'right', $e = 'UTF-8', $nd = 0) { return mb_substr((string) $s, 0, $n); }
function dol_sanitizeFileName($s) { return preg_replace('/[^\w.\-]/', '_', $s); }
function dol_getIdFromCode($db, $k, $t, $f, $r) { $o = $db->fetch_object($db->query("SELECT $r AS v FROM llx_$t WHERE $f = '".$db->escape($k)."'")); return $o ? $o->v : ''; }
