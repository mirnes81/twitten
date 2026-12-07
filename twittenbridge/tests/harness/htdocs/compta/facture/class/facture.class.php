<?php
class Facture {
    public $db, $id, $ref, $status, $statut, $paye, $type, $total_ttc, $total_ht, $total_tva, $entity, $date, $date_lim_reglement, $lines = [], $multicurrency_code, $error = '', $errors = [], $close_code;
    function __construct($db) { $this->db = $db; }
    function fetch($id) {
        $o = $this->db->fetch_object($this->db->query('SELECT * FROM llx_facture WHERE rowid = '.(int) $id)); if (!$o) return 0;
        $this->id = (int) $o->rowid; $this->ref = $o->ref; $this->status = $this->statut = (int) $o->fk_statut; $this->paye = (int) $o->paye; $this->type = (int) $o->type;
        $this->total_ttc = (float) $o->total_ttc; $this->total_ht = (float) $o->total_ht; $this->total_tva = (float) $o->total_tva; $this->entity = (int) $o->entity;
        $this->date = strtotime($o->datef); $this->date_lim_reglement = $o->date_lim_reglement ? strtotime($o->date_lim_reglement) : null; $this->multicurrency_code = $o->multicurrency_code; return 1;
    }
    function getSommePaiement() { $o = $this->db->fetch_object($this->db->query('SELECT COALESCE(SUM(amount),0) AS s FROM llx_paiement_facture WHERE fk_facture = '.(int) $this->id)); return (float) $o->s; }
}
