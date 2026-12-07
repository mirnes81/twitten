<?php
/** php call.php <action> '<json params>' [post]  — exécute le Bridge sur la base TW_TEST_DB */
[$_, $action, $json, $method] = $argv + [null, 'ping', '{}', 'get'];
$params = json_decode($json, true) ?: [];
$params['action'] = $action; $params['key'] = 'testkey';
if ($method === 'post') { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $params; } else { $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = $params; }
require getenv('TW_BRIDGE_DIR').'/api/api.php';
