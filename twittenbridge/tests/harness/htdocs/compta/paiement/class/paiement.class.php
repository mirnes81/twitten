<?php
class Paiement {
    public $db, $datepaye, $amounts = [], $multicurrency_amounts, $paiementid, $paiementcode, $num_payment, $num_paiement, $note, $note_private, $error = '', $errors = [], $id;
    function __construct($db) { $this->db = $db; }
    function create($user, $close = 0) {
        $this->db->begin();
        $total = array_sum($this->amounts);
        if (getenv('TW_FAIL_PAYMENT')) { $this->error = 'Échec simulé'; $this->db->rollback(); return -1; }
        $this->db->query("INSERT INTO llx_paiement (entity, datep, amount, fk_paiement, num_paiement, note) VALUES (1, '".date('Y-m-d H:i:s', $this->datepaye)."', $total, ".(int) $this->paiementid.", '".$this->db->escape($this->num_payment)."', '".$this->db->escape($this->note)."')");
        $this->id = (int) $this->db->last_insert_id();
        foreach ($this->amounts as $fid => $a) {
            $this->db->query("INSERT INTO llx_paiement_facture (fk_paiement, fk_facture, amount) VALUES ($this->id, ".(int) $fid.", $a)");
            if ($close) { $f = new Facture($this->db); $f->fetch($fid); if ($f->total_ttc - $f->getSommePaiement() <= 0.005) $this->db->query('UPDATE llx_facture SET paye = 1, fk_statut = 2 WHERE rowid = '.(int) $fid); }
        }
        $this->db->commit(); return $this->id;
    }
    function addPaymentToBank($user, $mode, $label, $acc, $em, $bq) {
        $total = array_sum($this->amounts);
        $this->db->query("INSERT INTO llx_bank (fk_account, dateo, datev, amount, label, rappro) VALUES (".(int) $acc.", '".date('Y-m-d', $this->datepaye)."', '".date('Y-m-d', $this->datepaye)."', $total, '".$this->db->escape($label)."', 0)");
        $bid = (int) $this->db->last_insert_id();
        $this->db->query("INSERT INTO llx_bank_url (fk_bank, url_id, type, label) VALUES ($bid, $this->id, 'payment', '(paiement)')");
        $this->db->query("UPDATE llx_paiement SET fk_bank = $bid WHERE rowid = $this->id");
        return $bid;
    }
}
