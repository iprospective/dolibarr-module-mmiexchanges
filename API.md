# MMIExchanges — API fournisseurs et lecteurs (version 1.1)

API **figée** (RM4242) : les fournisseurs (mmimail, puis mmiwildx, mmibrevo, webmail RM3335…) écrivent
**uniquement** par ces méthodes, jamais en SQL dans les tables `llx_mmiexchanges_*` ; les lecteurs (mmicrm,
onglet, reporting) lisent par `MmiExchangeReader`. Les tests de contrat `test/unit/contract_test.php` et
`test/integration/contract_test.php` verrouillent ce document.

```php
dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
if (version_compare(MmiExchange::API_VERSION, '1.0', '<')) { /* mmiexchanges trop ancien */ }
```

Versionnage : `MmiExchange::API_VERSION`. Majeure = rupture de contrat ; mineure = ajout compatible.

## 1. Écrire un échange : `MmiExchange::record(array $data, User $user, $notrigger = 0): int`

Écriture **idempotente** sur `(entity, channel, ext_ref)` (index unique en base).

| Champ | Obligatoire | Contrat |
|---|---|---|
| `channel` | oui | `email`, `call`, `sms`, `whatsapp`, `other` (`MmiExchange::CHANNELS`) |
| `direction` | oui | `in` / `out` ; **jamais modifiée** après création |
| `date` | oui | timestamp, ou date lisible par `strtotime()` |
| `ext_ref` | non | référence externe ; email : Message-ID sans `<>`, casse conservée (`normalizeExtRef()`), 255 car. Absente : empreinte stable (`fallbackExtRef()`) |
| `entity` | non | défaut : `$conf->entity` |
| `provider` | non | module fournisseur (`mmimail`, `core`…), défaut `unknown`, 32 car. |
| `subject` (512), `body_text`, `excerpt` (255, calculé depuis `body_text` si absent) | non | |
| `body_truncated` (0/1, depuis 1.1) | non | le fournisseur a déjà tronqué le corps (ex. limite de collecte) : `is_truncated` = ce drapeau OU la limite de mmiexchanges |
| `status` (16), `outcome` (32), `category` (`normal` / `auto` / `bulk`), `duration`, `fk_user` | non | |
| `is_private`, `has_attachments` | non | 0 / 1 |
| `thread_key` | non | clé de fil ; email : racine des en-têtes de réponse |
| `fk_actioncomm`, `import_key` (14) | non | |
| `participants` | non | liste de `array('role' => from/to/cc/bcc, 'value' => adresse ou numéro[, 'kind' => email/phone][, 'name'])` |
| `links` | non | liste de `array('element_type', 'fk_element'[, 'origin'])` ; origine par défaut `provider` |

**Retour** :

- **id de l'échange** : créé, ou **EXISTANT** si `ext_ref` est déjà connue (idempotence : un fournisseur
  qui pose ses liens dans la foulée, comme `linkPending` ou le moteur de règles de mmimail, reçoit toujours
  l'id utile) ; `$exchange->created` vaut `true` seulement si l'appel a créé l'échange ;
- `-1` données invalides (`$exchange->error` : `Missing channel`, `Unknown direction`, `Bad date`, `Bad origin …`) ;
- `-2` conflit d'insertion non résolu ;
- `-3` écriture dérivée (corps, participant, lien) en erreur : **tout est annulé**, rien n'est écrit.

**Complément d'un échange existant** (jamais de doublon, jamais d'écrasement) : un champ vide est
complété (`subject`, `excerpt`, `outcome`, `duration`, `fk_user`, `fk_actioncomm`) ; `status` est mis à jour
s'il diffère ; `is_private` et `has_attachments` ne passent que de 0 à 1 ; le corps n'est écrit que s'il
manque ; participants et liens sont ajoutés s'ils manquent. `direction`, `date`, `channel`, `provider` ne
changent jamais.

**Ordre et transaction** : échange → corps → participants (adresses normalisées et rattachées) → fil →
liens (fournisseur, puis hérités du fil `thread`, puis correspondants `sender` / `recipient`, puis
domaine du tiers `domain`) → tiers principal, **dans une transaction**. L'événement part **après** le
`commit`, l'objet rechargé (`links`, `participants` chargés) :

- `EXCHANGE_CREATE` si l'appel a créé l'échange ;
- `EXCHANGE_MODIFY` s'il a complété un échange existant (avec `$exchange->oldcopy`) ;
- rien si rien n'a changé, ou si `$notrigger = 1` (reprises d'historique).

Une instance peut servir à plusieurs `record()` de suite : l'état de l'appel précédent est remis à zéro.

## 2. Liens : origines

Une origine est un jeton `[a-z_]{1,16}` (`MmiExchange::ORIGIN_PATTERN`, `isValidOrigin()`), **connu ou non** :
un fournisseur peut apporter le sien. Origines connues (`MmiExchange::ORIGINS`) :

| Origine | Posée par |
|---|---|
| `provider` | le fournisseur (défaut de `record()`) |
| `sender`, `recipient` | correspondant reconnu sur une fiche (recalculées par RM4196) |
| `domain` | domaine déclaré par un tiers |
| `thread` | héritée d'un échange du même fil |
| `trackid`, `ref`, `reference`, `actioncomm`, `agenda`, `rule`, `test` | reprises de mmimail (`matched_by`) et de l'agenda |
| `manuel` | un utilisateur — **jamais** retirée par un recalcul |

### `addLink($id, $elementType, $fkElement, $origin, User $user): int`

Idempotent sur `(échange, element_type, fk_element, origin)` (clé unique, comme `mmimail_message_link`).
Origine vide = `manuel`. Retour : `1` ajouté (déclenche `EXCHANGE_LINK`, `$exchange->added_link` renseigné),
`0` déjà présent (aucun événement), `-1` échange inconnu, `-2` origine invalide, `-3` objet invalide,
`-4` erreur SQL.

### `removeLinks($id, array $origins, User $user): int`

Retire les liens des origines données (avant un recalcul) ; **`manuel` n'est jamais retirée**, même
demandée. Retour : nombre de liens retirés, `<0` si erreur. Pas d'événement.

### `removeManualLink($id, $elementType, $fkElement, User $user): int`

Détachement à la main : seul le lien `manuel` est retiré. `1` retiré (déclenche `EXCHANGE_MODIFY`), `0` aucun.

## 3. `setStatus($id, $status, User $user): int`

Retour d'envoi, rebond… `1` OK (déclenche `EXCHANGE_MODIFY`, `oldcopy` renseigné), `-1` échange inconnu,
`-2` erreur SQL.

## 4. Correspondants : `MmiExchangeAddress`

- `MmiExchangeAddress::normalize($kind, $value, $country = '')` (statique) : email en minuscules ;
  téléphone au format E.164 (`+33…`), pays par défaut réglable (`MMIEXCHANGES_DEFAULT_COUNTRY`) ;
  `''` si inexploitable.
- `->resolve($kind, $value, $displayName = '', $relink = false)` : trouve ou crée l'adresse et la
  rattache aux tiers, contacts et utilisateurs qui la portent (adresses génériques jamais rattachées).
  Retourne l'id de l'adresse, `0` si inexploitable, `<0` si erreur.

## 5. Événements (triggers Dolibarr)

| Code | Quand | `$object` |
|---|---|---|
| `EXCHANGE_CREATE` | après le `commit` d'un `record()` qui a créé | `MmiExchange` rechargé, `links` et `participants` chargés |
| `EXCHANGE_MODIFY` | `record()` qui a complété, `setStatus()`, `removeManualLink()` | idem, `oldcopy` |
| `EXCHANGE_LINK` | `addLink()` qui a ajouté | idem, `added_link` |

## 6. Lire : `MmiExchangeReader($db, $user)`

| Méthode | Retour |
|---|---|
| `listFor($elementType, $fkElement, $filters = array(), $limit = 50, $offset = 0)` | lignes du plus récent au plus ancien ; un tiers inclut ses contacts ; filtres `channel`, `direction`, `category`, `date_from`, `date_to` ; limite ≤ 500 |
| `lastFor($elementType, $ids, $direction = null)` | `fk_element => array(fk_exchange, date_exchange, direction, channel)` ; une requête indexée par fiche |
| `existsSince($elementType, $fkElement, $date, $direction = null, $filters = array())` | booléen |
| `countFor($elementType, $ids, $channel = null, $since = null)` | `fk_element => nombre` (privés exclus sans `readall`) |

## 7. Droits et échanges privés

Droits du module : `read` (échanges des fiches que l'utilisateur peut voir), `readall` (tout, privés
compris), `link` (rattacher / détacher), `admin`. Un échange `is_private = 1` n'est lu que par `readall`,
ou si le fournisseur l'autorise par le hook **`canReadExchanges`** (contexte `mmiexchangesreader`) :
paramètres `user` et `exchanges` (`id => array('provider', 'ext_ref')`), le fournisseur place dans
`$this->results['allowed']` les ids autorisés (ex. mmimail : l'utilisateur a accès à la boîte).

## Historique

- **1.1** (2026-12-17) : champ facultatif `body_truncated` de `record()` (demande de mmimail, RM4072). Rétrocompatible.
- **1.0** (2026-12-17) : version initiale figée (RM4242).
