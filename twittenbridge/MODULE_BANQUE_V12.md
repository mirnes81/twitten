# Twitten V12 — Import camt.054, rapprochement bancaire et fiabilisation finance

## Nouveaux écrans

| Page | Rôle |
|---|---|
| `bank-import.php` | **Import camt.054** (aussi camt.053 / camt.052, fichier XML ou archive ZIP). 3 étapes : fichier → contrôle & choix → résultat. |
| `reconciliation.php` | **Rapprochement bancaire** : écritures Dolibarr non rapprochées, sélection, n° de relevé, contrôle d’écart avec le solde final du relevé. |
| `finance.php` (onglet Banques) | Boutons « Importer camt.054 » et accès direct au rapprochement de chaque compte. |

## Comment l’import décide

Pour chaque transaction du relevé, le Bridge propose une action et l’explique :

| Situation | Proposition | Coché d’office ? |
|---|---|---|
| N° de facture cité (référence, communication) + montant = reste dû | Encaisser | Oui (100 %) |
| Référence QR (QRR) se terminant par le n° de facture | Encaisser | Oui (97 %) |
| Référence client (ref_client) + montant exact | Encaisser | Oui (88 %) |
| Paiement partiel avec n° de facture cité | Encaisser (partiel) | Oui |
| Nom du payeur ≈ client + montant exact | Encaisser | **Non** — à vérifier |
| Montant identique seulement | Liste des factures possibles | **Non** |
| Paiement déjà saisi à la main dans Dolibarr (même montant, ±7 jours, écriture liée à la facture) | **Rapprocher** l’écriture existante | Oui — aucun nouvel encaissement |
| Facture citée déjà payée | Signalé, rien d’automatique | Non |
| Débit | Rapprocher si l’écriture existe, sinon à saisir dans Dolibarr | Selon le cas |

## Contrôles anti-erreur (revérifiés par Dolibarr, quoi que fasse le navigateur)

- **Jamais deux fois la même transaction** : table `llx_twittenbridge_bankimport` (créée automatiquement) avec index unique ; le verrou est posé *avant* le paiement, dans la même transaction SQL. Ré-importer le même fichier est sans risque.
- Jamais de paiement **supérieur au reste dû** (y compris quand deux lignes du relevé visent la même facture).
- Pas d’encaissement sur une facture brouillon, payée, abandonnée ou un avoir.
- Devise du relevé = devise du compte ; IBAN du relevé comparé au compte choisi (avertissement si différent).
- Extournes, écritures non comptabilisées (statut ≠ BOOK), dates futures : exclues.
- Chaque ligne est traitée dans sa propre transaction : une erreur n’annule pas les autres et est expliquée ligne par ligne.
- Les montants viennent du fichier lu par le serveur Twitten (session), jamais du navigateur.
- Fichiers XML dangereux (DOCTYPE / entités) refusés ; ZIP limité à 60 fichiers, 10 Mo par fichier.

## Fiabilisation générale

- Bridge : toute erreur PHP, exception ou erreur fatale revient en **JSON lisible** (plus de page blanche ni de « Réponse Bridge invalide ») ; le SQL n’est plus renvoyé au navigateur (il est écrit dans le journal Dolibarr).
- Twitten : messages clairs selon la cause (clé refusée, Bridge introuvable, délai dépassé, module pas à jour…).
- Correction : génération PDF (`$outputlangs` non défini → erreur fatale).
- Correction : la suppression de lignes était possible sur une facture **validée** ; lignes verrouillées hors brouillon, taux de TVA contrôlé.
- Centre IA / Autonomie : affichent l’erreur au lieu de planter ; échappement HTML du centre IA.

## Installation

1. **Sauvegarder** la base Dolibarr.
2. Remplacer `htdocs/custom/twittenbridge` par `twittenbridge/twittenbridge` (nouveaux fichiers : `api/bank.inc.php`, `api/match.lib.php`).
3. Remplacer les fichiers du site Twitten par `public_html` (conserver `config.php`).
4. Ouvrir `bridge-test.php` : la version doit être **12.0**.
5. Premier essai : importer un camt.054 récent, vérifier les propositions, valider **une seule ligne**, contrôler dans Dolibarr (paiement + écriture bancaire), puis le reste.

L’utilisateur MySQL de Dolibarr doit pouvoir créer une table (création unique de `llx_twittenbridge_bankimport`). Sinon l’import affiche un avertissement et **bloque l’enregistrement** (sécurité anti-doublon) ; créer alors la table à la main avec le SQL de `twb_ensure_table()` dans `api/bank.inc.php`.

## Tests

`php tests/camt_test.php` (lecture camt), `php tests/match_test.php` (correspondance), `php tests/bridge_test.php` (Bridge complet sur un faux Dolibarr SQLite). Le dossier `tests/` n’est **pas** à déployer.
