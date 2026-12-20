# MMIExchanges

Module Dolibarr (19 et au-delà) : tables communes des échanges avec les clients
(emails, appels, SMS…), quel que soit le fournisseur, rattachés aux objets Dolibarr
(tiers, contacts, projets, devis, commandes, factures…).

- Fournisseurs (écrivent par l'API du module) : mmimail, puis mmiwildx et mmibrevo.
- Consommateurs (lisent) : onglet « Échanges », mmicrm, reporting.

Licence : GPL-3.0-or-later (voir COPYING).

**API fournisseurs et lecteurs (figée, version 1.0) : [API.md](API.md).** Les fournisseurs écrivent
uniquement par ces méthodes ; `test/unit/contract_test.php` et `test/integration/contract_test.php`
en verrouillent le comportement.

## Contenu (V1, RM4069 : socle)

- 7 tables `llx_mmiexchanges_*` : échange, corps, fil, correspondant, rattachement du correspondant
  aux fiches, participant, lien échange → objet (avec origine, index de lecture).
- `MmiExchange::record($data, $user)` : écriture idempotente sur (entité, canal, référence externe),
  en transaction ; complète un échange déjà connu au lieu de le dupliquer.
  Puis `setStatus()`, `addLink()`, `removeLinks()` (ne retire jamais les liens `manuel`).
- `MmiExchangeAddress` : normalisation (email en minuscules, téléphone E.164 avec pays par défaut),
  rattachement aux tiers, contacts et utilisateurs qui portent l'adresse ou le numéro ;
  adresses génériques jamais rattachées.
- Triggers `EXCHANGE_CREATE`, `EXCHANGE_MODIFY`, `EXCHANGE_LINK`, émis après écriture complète.
- Droits : read, readall, link, admin. Réglages : pays par défaut, adresses génériques
  (+ trace agenda et onglet, utilisés par les lots suivants).

Les fournisseurs n'écrivent jamais en SQL dans ces tables : ils passent par `record()`.

## Onglet « Échanges » (RM4070)

- Sur tiers, contact, projet, devis, commande, facture, selon le réglage `MMIEXCHANGES_TAB_OBJECTS`
  (`thirdparty,contact,project,propal,order,invoice`). Un tiers montre aussi les échanges de ses contacts.
- Lecture par `MmiExchangeReader` (droits D081), filtres canal / sens / catégorie / période, pagination,
  extrait sans le corps.
- Rattachement manuel (droit `link`) vers un projet, devis, commande, facture ou contact du même tiers ;
  détachement des seuls liens posés à la main (`MmiExchange::removeManualLink()`).
- Point d'extension : hook `addExchangeRows`, contexte `mmiexchangestab` (même contrat que dans mmimail).
  Paramètre `source` = `'mmiexchanges'` quand c'est cet onglet qui appelle : un module dont les échanges sont
  déjà dans les tables communes (mmimail après RM4072) n'y renvoie rien, sinon ses lignes seraient en double.
- Coexistence avec mmimail : tant que mmimail porte son propre onglet (jusqu'à RM4072), celui-ci est
  masqué quand mmimail est actif, sauf réglage `MMIEXCHANGES_TAB_WITH_MMIMAIL`. Les conditions des onglets
  sont évaluées par `verifCond()` : pas de point, de crochet ni de regex (refusés par `dol_eval`).

## Envois faits depuis Dolibarr (RM4071, D085)

- Chaque trigger natif `*_SENTBYMAIL` (devis, commande, facture, tiers, contact…) devient un échange :
  fournisseur `core`, référence = Message-ID, liens vers l'objet, son projet, son tiers et les contacts
  destinataires. Une copie lue plus tard dans « Envoyés » (mmimail) retombe sur le même échange.
- Trace courte : l'événement d'agenda `AC_*_SENTBYMAIL` du cœur est **gardé** (les relances de mmicrm
  s'en servent), son corps est remplacé par un renvoi vers l'échange, seulement une fois le corps
  enregistré dans l'échange.
- Réglage `MMIEXCHANGES_AGENDA_TRACE` : à « non », les `MAIN_AGENDA_ACTIONAUTO_*_SENTBYMAIL` actifs sont
  coupés (et mémorisés pour être rétablis à l'identique à « oui ») ; la capture continue. À laisser à
  « oui » avec mmicrm. Appliqué à l'affichage de la configuration et, au plus tard, au premier envoi.
- Le trigger du module (priorité 99) passe après celui de l'agenda (50), qui vide `$object->actionmsg` :
  le corps est alors lu dans l'événement créé.

## Migration des données de mmimail (RM4243, données de RM4072)

Outil lancé à la demande, `scripts/mmiexchanges_migrate_mmimail.php` (détail dans son en-tête et dans
`class/mmiexchangesmmimailmigration.class.php`) : `--survey`, `--migrate` (simulation sans `--write`,
`--limit`, `--after-id`, `--batch`, reprenable), `--verify`, `--rollback` (simulation sans `--write`),
`--report=<fichier.json>`, `--with-triggers` (sans événement par défaut), `--private=location|none`.

- Chaque message passe par `MmiExchange::record()` (API 1.0) : `ext_ref` = Message-ID, fournisseur
  `mmimail`, `matched_by` reporté tel quel en origine, `thread_key` -> fil, message présent dans une boîte
  -> `is_private`. Un Message-ID déjà connu (envoi natif, reprise d'agenda) est complété, pas dupliqué.
- Correspondance message -> échange : `llx_mmiexchanges_migration_map` (source `mmimail`, `created`).
- **Coordination mmimail** : `--migrate --write` ajoute `fk_exchange` (+ index) à `llx_mmimail_location`,
  `llx_mmimail_attachment` et `llx_mmimail_rule_log`, à côté de `fk_message`, qui reste. Rien n'est
  supprimé dans mmimail.
- Retour arrière : supprime les échanges *créés* par la migration, remet `fk_exchange` à NULL, vide la
  correspondance ; les échanges seulement complétés et les correspondants restent.

## Tests

```bash
php test/unit/address_test.php        # sans base
php test/unit/exchange_data_test.php  # sans base
php test/unit/tab_test.php            # sans base (onglet)
php test/unit/nativemail_test.php     # sans base (envois natifs)
php8.3 test/integration/record_test.php --host=<HTTP_HOST>   # base Dolibarr de DÉVELOPPEMENT, nettoie derrière lui
php8.3 test/integration/tab_test.php --host=<HTTP_HOST>      # onglet : conditions, rattachement manuel
php8.3 test/integration/nativemail_test.php --host=<HTTP_HOST> # envois natifs, trace courte (aucun email envoyé)
php test/unit/contract_test.php       # sans base : contrat de l'API (API.md)
php8.3 test/integration/contract_test.php --host=<HTTP_HOST> # contrat : codes retour, idempotence, ordre écriture -> événement
php test/unit/migrate_mmimail_test.php # sans base : conversion d'un message mmimail
php8.3 test/integration/migrate_mmimail_test.php --database=<base JETABLE> [--volume]  # migration, jamais sur la base du conf.php
```
