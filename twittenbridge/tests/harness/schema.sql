CREATE TABLE llx_user (rowid integer PRIMARY KEY, login text, admin int, statut int, entity int, lastname text, firstname text);
CREATE TABLE llx_societe (rowid integer PRIMARY KEY, nom text, email text, phone text, address text, zip text, town text, code_client text, entity int DEFAULT 1, client int DEFAULT 1, datec text);
CREATE TABLE llx_facture (rowid integer PRIMARY KEY, ref text, ref_client text, entity int DEFAULT 1, fk_soc int, type int DEFAULT 0, fk_statut int, paye int DEFAULT 0, datef text, date_lim_reglement text, total_ht real, total_tva real, total_ttc real, multicurrency_code text DEFAULT 'CHF', fk_cond_reglement int, fk_mode_reglement int, close_code text, close_note text, note_public text, note_private text, fk_projet int);
CREATE TABLE llx_paiement (rowid integer PRIMARY KEY AUTOINCREMENT, ref text, entity int, datep text, amount real, fk_paiement int, num_paiement text, fk_bank int, note text);
CREATE TABLE llx_paiement_facture (rowid integer PRIMARY KEY AUTOINCREMENT, fk_paiement int, fk_facture int, amount real);
CREATE TABLE llx_bank_account (rowid integer PRIMARY KEY, ref text, label text, entity int DEFAULT 1, clos int DEFAULT 0, currency_code text, iban_prefix text);
CREATE TABLE llx_bank (rowid integer PRIMARY KEY AUTOINCREMENT, fk_account int, dateo text, datev text, amount real, label text, rappro int DEFAULT 0, num_releve text, num_chq text, fk_type text, fk_user_rappro int);
CREATE TABLE llx_bank_url (rowid integer PRIMARY KEY AUTOINCREMENT, fk_bank int, url_id int, type text, label text);
CREATE TABLE llx_c_paiement (id integer PRIMARY KEY, code text, libelle text, active int);
CREATE TABLE llx_c_payment_term (rowid integer PRIMARY KEY, code text, libelle text, active int, sortorder int);
INSERT INTO llx_user VALUES (1,'admin',1,1,1,'Admin','');
INSERT INTO llx_c_paiement VALUES (2,'VIR','Virement',1),(4,'LIQ','Espèces',1);
INSERT INTO llx_bank_account VALUES (1,'PF','PostFinance',1,0,'CHF','CH44 3199 9123 0008 8901 2'),(2,'EUR','Compte EUR',1,0,'EUR','CH5604835012345678009');
INSERT INTO llx_societe (rowid, nom) VALUES (1,'Müller Bau AG'),(2,'Dupont Jean'),(3,'Garage du Lac SA'),(4,'Client Payé');
INSERT INTO llx_facture (rowid, ref, fk_soc, fk_statut, paye, datef, date_lim_reglement, total_ht, total_tva, total_ttc) VALUES
 (34,'FA2412-0034',1,1,0,'2026-11-20','2026-12-20',1000,80,1080),
 (35,'FA2412-0035',2,1,0,'2026-11-21','2026-12-21',555.5,44.5,600),
 (36,'FA2412-0036',3,1,0,'2026-11-22','2026-12-22',92.5,7.4,99.90),
 (9,'FA2411-0009',4,2,1,'2026-10-01','2026-10-31',100,8,108);
