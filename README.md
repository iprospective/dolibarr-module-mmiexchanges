# MMIExchanges

Module Dolibarr (19 et au-delà) : tables communes des échanges avec les clients
(emails, appels, SMS…), quel que soit le fournisseur, rattachés aux objets Dolibarr
(tiers, contacts, projets, devis, commandes, factures…).

- Fournisseurs (écrivent par l'API du module) : mmimail, puis mmiwildx et mmibrevo.
- Consommateurs (lisent) : onglet « Échanges », mmicrm, reporting.

Licence : GPL-3.0-or-later (voir COPYING).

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
- Coexistence avec mmimail : tant que mmimail porte son propre onglet (jusqu'à RM4072), celui-ci est
  masqué quand mmimail est actif, sauf réglage `MMIEXCHANGES_TAB_WITH_MMIMAIL`. Les conditions des onglets
  sont évaluées par `verifCond()` : pas de point, de crochet ni de regex (refusés par `dol_eval`).

## Tests

```bash
php test/unit/address_test.php        # sans base
php test/unit/exchange_data_test.php  # sans base
php test/unit/tab_test.php            # sans base (onglet)
php8.3 test/integration/record_test.php --host=<HTTP_HOST>   # base Dolibarr de DÉVELOPPEMENT, nettoie derrière lui
php8.3 test/integration/tab_test.php --host=<HTTP_HOST>      # onglet : conditions, rattachement manuel
```
