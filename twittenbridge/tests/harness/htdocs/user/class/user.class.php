<?php
class User { public $id; public $db; function __construct($db) { $this->db = $db; } function fetch($id) { $o = $this->db->fetch_object($this->db->query('SELECT rowid FROM llx_user WHERE rowid = '.(int) $id)); if (!$o) return 0; $this->id = (int) $o->rowid; return 1; } function loadRights() {} }
