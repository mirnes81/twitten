# Twitten V11 — Module Finance, Comptabilité & Statistiques

## Nouveaux écrans

| Page | Rôle |
|---|---|
| `finance.php` | Cockpit finance : trésorerie, créances, retards, dettes fournisseurs, position nette, CA / encaissé / achats / marge, délai d'encaissement, évolution mensuelle, balance âgée clients et fournisseurs, top débiteurs, échéancier, **TVA de la période** (due, impôt préalable, solde AFC), banques, derniers encaissements. Périodes rapides (mois, trimestre, année, N-1, 12 mois) ou dates libres. |
| `stats.php` | Statistiques par exercice : CA mensuel N vs N-1, cumul à date, panier moyen, clients actifs/nouveaux, taux de signature, entonnoir devis, top clients (évolution, part du CA), top produits/services, tableau mensuel. |
| `invoices.php` | Factures clients : onglets par statut avec compteurs (brouillons, à encaisser, en retard, échéance < 15 j, payées, abandonnées, avoirs), recherche, dates, tri, pagination, totaux, export CSV, actions en ligne (encaisser, valider, PDF). |
| `supplier-invoices.php` | Factures fournisseurs : mêmes filtres, reste à payer, échéances. |
| `propals.php` | Devis : statuts + « validité dépassée » + « signés à facturer », actions (valider, relancer, PDF, créer facture/commande Dolibarr). |
| `object.php?type=invoice` | **Cockpit facture** : reste à payer, encaissement, valider, classer payée (motif obligatoire si reste), réouvrir, repasser en brouillon, abandonner (motif), avoir, PDF, relance, lignes (brouillon), conditions, origine, autres factures ouvertes du client, fichiers, notes/tâches. |
| `object.php?type=client` | Fiche client : encours, échu, CA, factures, devis, encaissement direct, notes/tâches. |

## Encaissement (nouveau)

Bouton « Encaisser » disponible partout (finance, listes, tableau de bord, fiche client, fiche facture). Contrôles côté navigateur **et** côté Dolibarr : montant ≤ reste à payer, date non future, mode de règlement obligatoire, compte bancaire obligatoire et vérifié. Le paiement passe par la classe `Paiement` de Dolibarr (écriture bancaire comprise) ; la facture est classée payée automatiquement si soldée.

## Bridge Dolibarr (`custom/twittenbridge`, V11)

Nouvelles actions : `finance_overview`, `finance_settings`, `stats_overview`, `invoice_list`, `supplier_invoice_list`, `propal_list`, `invoice_cockpit`, `invoice_payment_add`, `invoice_status_action`, `invoice_update_header` (code dans `api/finance.inc.php`). Les écritures exigent POST. Requêtes tolérantes au schéma : une table absente donne un avertissement, pas une page cassée.

**Utilisateur technique** : le bridge fonctionne sans session Dolibarr. Les paiements et changements de statut sont désormais signés par un vrai utilisateur : celui choisi dans *Configuration du module Twitten Bridge*, ou à défaut le premier administrateur actif.

## Corrections de bugs existants

- Modification de ligne de **devis** : la description était envoyée à la place du prix (`Propal::updateline`). Corrigé.
- Ajout/modification de ligne de **facture** : le taux de TVA et `HT` étaient passés comme dates. Corrigé.
- La **remise %** des lignes était ignorée. Elle est maintenant appliquée.
- Lien projet du devis : le champ `fk_project` envoyé par le formulaire n'était jamais enregistré. Corrigé.
- Format monétaire : `money()` affichait `1 234'50 CHF` ; maintenant `1'234.50 CHF`.
- Recherche globale : résultats injectés sans échappement (XSS possible via un nom de client) ; maintenant échappés, navigation clavier (`/`, ↑ ↓, Entrée, Échap).
- Dashboard intelligent : les liens « ouvrir » pointaient vers `index.php#…` ; ils ouvrent maintenant la fiche.
- Export CSV : en-têtes en majuscules (style CSS) corrigés ; séparateur `;` + BOM pour Excel CH/FR.

## Sécurité

- `api/twitten-api.php` : liste blanche d'actions ; écritures = POST + jeton CSRF de session. La clé API n'est jamais transmise au navigateur. `twitten-action.php` redirige vers ce proxy.
- Toutes les confirmations passent par des dialogues (plus de `confirm()`/`prompt()`), les boutons se bloquent pendant l'envoi (pas de double paiement par double clic).

## Installation

1. **Sauvegarder** la base Dolibarr et l'ancien dossier `htdocs/custom/twittenbridge`.
2. Remplacer `htdocs/custom/twittenbridge` par le dossier `twittenbridge/twittenbridge` du ZIP.
3. Dans Dolibarr → Configuration → Modules → Twitten Bridge : vérifier la clé API et choisir l'**utilisateur des actions Twitten**.
4. Remplacer les fichiers du site Twitten par `public_html` (conserver `config.php`).
5. Ouvrir `bridge-test.php` : toutes les lignes doivent être `[OK]`.
6. Tester un encaissement sur une petite facture de test avant usage réel.

## Points d'attention

- La TVA est calculée selon les **contre-prestations convenues** (date de facture). Vérifier avec le rapport TVA Dolibarr avant le décompte AFC.
- Le module n'ajoute **aucune authentification** au site Twitten : il doit rester protégé (accès restreint par le serveur, `.htaccess`/mot de passe ou VPN), car il permet désormais d'enregistrer des paiements.
- `twittenbridge/api/api.php` conserve une clé API de secours codée en dur si aucune clé n'est configurée : générer une clé dans la page de configuration du module.
