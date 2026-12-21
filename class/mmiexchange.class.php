<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchange.class.php
 * \ingroup mmiexchanges
 * \brief   Un échange (email, appel, SMS…) et l'API d'écriture des fournisseurs
 *          (CDC dolibarr-dev chapitre 62 § 2, chapitre 63 § 2-3).
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
if (!class_exists('MmiExchangeAddress')) {
	dol_include_once('/mmiexchanges/class/mmiexchangeaddress.class.php');
}

/**
 * Échange avec un client.
 */
class MmiExchange extends CommonObject
{
	/** @var string */
	public $module = 'mmiexchanges';
	/** @var string */
	public $element = 'mmiexchange';
	/** @var string */
	public $table_element = 'mmiexchanges_exchange';
	/** @var string */
	public $picto = 'logo@mmiexchanges';

	const CHANNELS = array('email', 'call', 'sms', 'whatsapp', 'other');
	const DIRECTIONS = array('in', 'out');
	const ROLES = array('from', 'to', 'cc', 'bcc');
	const CATEGORIES = array('normal', 'auto', 'bulk');
	/** Origine d'un lien posé par un utilisateur : jamais retirée par un recalcul automatique. */
	const ORIGIN_MANUAL = 'manuel';
	/**
	 * Version de l'API fournisseur / lecteur documentée dans API.md (RM4242). Un fournisseur peut la
	 * vérifier avec version_compare(MmiExchange::API_VERSION, '1.0', '>=') avant d'écrire.
	 * Majeure : rupture de contrat ; mineure : ajout compatible.
	 */
	const API_VERSION = '1.1';
	/** Origines des liens connues de l'API (une origine inconnue est acceptée, stockée telle quelle). */
	const ORIGINS = array('provider', 'manuel', 'sender', 'recipient', 'domain', 'thread', 'trackid', 'ref', 'reference', 'actioncomm', 'agenda', 'rule', 'test');
	/** Forme d'une origine : jeton de 1 à 16 caractères [a-z_] (colonne origin varchar(16)). */
	const ORIGIN_PATTERN = '/^[a-z_]{1,16}$/';

	/**
	 * Une origine de lien est-elle valide ? Toute origine de la forme ORIGIN_PATTERN est acceptée,
	 * connue (ORIGINS) ou non : les fournisseurs peuvent apporter la leur (ex. matched_by de mmimail).
	 *
	 * @param  string $origin Origine
	 * @return bool
	 */
	public static function isValidOrigin($origin)
	{
		return is_string($origin) && preg_match(self::ORIGIN_PATTERN, $origin) === 1;
	}

	public $entity;
	public $channel;
	public $direction;
	public $date_exchange;
	public $ext_ref;
	public $provider;
	public $fk_conversation;
	public $subject;
	public $excerpt;
	public $status;
	public $outcome;
	public $category = 'normal';
	public $duration;
	public $fk_user;
	public $fk_soc;
	public $is_private = 0;
	public $has_attachments = 0;
	public $fk_actioncomm;
	public $date_creation;
	public $fk_user_creat;
	public $import_key;

	/** @var array Liens chargés : array('element_type', 'fk_element', 'origin') */
	public $links = array();
	/** @var array Participants chargés : array('role', 'kind', 'value', 'fk_address') */
	public $participants = array();
	/** @var array Lien ajouté par addLink(), pour EXCHANGE_LINK */
	public $added_link = array();
	/** @var string[] Erreurs d'écritures dérivées du dernier record() */
	public $writeErrors = array();
	/** @var bool Vrai si le dernier record() a créé l'échange (faux s'il l'a complété) */
	public $created = false;
	/**
	 * @var bool Mode lot (reprises, migrations) : les compteurs des correspondants et des fils ne sont pas
	 *           tenus à chaque échange ; l'appelant lance recountAll() une fois à la fin (RM4243, perf).
	 */
	public $deferCounters = false;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Référence externe canonique. Email : Message-ID sans chevrons ; autres canaux : tel quel.
	 *
	 * @param  string $channel Canal
	 * @param  string $extRef  Référence brute
	 * @return string
	 */
	public static function normalizeExtRef($channel, $extRef)
	{
		$extRef = trim((string) $extRef);
		if ($channel === 'email') {
			$extRef = trim($extRef, '<> ');
		}

		return dol_trunc($extRef, 255, 'right', 'UTF-8', 1);
	}

	/**
	 * Référence de repli quand le fournisseur n'en donne pas (empreinte stable des données).
	 *
	 * @param  array $data Données de record()
	 * @return string
	 */
	public static function fallbackExtRef(array $data)
	{
		$parts = array($data['channel'] ?? '', $data['direction'] ?? '', (string) ($data['date'] ?? ''), $data['subject'] ?? '');
		foreach (($data['participants'] ?? array()) as $p) {
			$parts[] = ($p['role'] ?? '').':'.strtolower(trim((string) ($p['value'] ?? '')));
		}

		return 'sha1:'.sha1(implode('|', $parts));
	}

	/**
	 * Extrait pour les listes : texte sur une ligne, 255 caractères au plus.
	 *
	 * @param  string $text Texte
	 * @return string
	 */
	public static function makeExcerpt($text)
	{
		$text = trim(preg_replace('/\s+/u', ' ', (string) $text));

		return dol_trunc($text, 250, 'right', 'UTF-8', 1);
	}

	/**
	 * Vérifie et complète les données d'un échange avant écriture. Ne touche pas à la base.
	 *
	 * @param  array  $data  Données brutes du fournisseur
	 * @param  string $error Message d'erreur en sortie
	 * @return array|false   Données prêtes, false si invalide
	 */
	public static function prepareData(array $data, &$error = '')
	{
		foreach (array('channel', 'direction', 'date') as $k) {
			if (empty($data[$k])) {
				$error = 'Missing '.$k;
				return false;
			}
		}
		if (!in_array($data['channel'], self::CHANNELS, true)) {
			$error = 'Unknown channel '.$data['channel'];
			return false;
		}
		if (!in_array($data['direction'], self::DIRECTIONS, true)) {
			$error = 'Unknown direction '.$data['direction'];
			return false;
		}
		if (!is_numeric($data['date'])) {
			$ts = strtotime((string) $data['date']);
			if ($ts === false) {
				$error = 'Bad date';
				return false;
			}
			$data['date'] = $ts;
		}
		$data['date'] = (int) $data['date'];
		$data['ext_ref'] = self::normalizeExtRef($data['channel'], $data['ext_ref'] ?? '');
		if ($data['ext_ref'] === '') {
			$data['ext_ref'] = self::fallbackExtRef($data);
		}
		$data['provider'] = !empty($data['provider']) ? (string) $data['provider'] : 'unknown';
		$data['category'] = (!empty($data['category']) && in_array($data['category'], self::CATEGORIES, true)) ? $data['category'] : 'normal';
		if (isset($data['body_text']) && !isset($data['excerpt'])) {
			$data['excerpt'] = self::makeExcerpt($data['body_text']);
		}
		$participants = array();
		foreach (($data['participants'] ?? array()) as $p) {
			$role = $p['role'] ?? '';
			$value = $p['value'] ?? '';
			if (!in_array($role, self::ROLES, true) || trim((string) $value) === '') {
				continue;
			}
			$kind = $p['kind'] ?? MmiExchangeAddress::guessKind($value);
			$participants[] = array('role' => $role, 'kind' => $kind, 'value' => $value, 'name' => $p['name'] ?? '');
		}
		$data['participants'] = $participants;
		$links = array();
		foreach (($data['links'] ?? array()) as $l) {
			if (empty($l['element_type']) || empty($l['fk_element'])) {
				continue;
			}
			$origin = !empty($l['origin']) ? (string) $l['origin'] : 'provider';
			if (!self::isValidOrigin($origin)) {
				$error = 'Bad origin '.$origin;
				return false;
			}
			$links[] = array('element_type' => (string) $l['element_type'], 'fk_element' => (int) $l['fk_element'], 'origin' => $origin);
		}
		$data['links'] = $links;

		return $data;
	}

	/**
	 * Enregistre un échange, de façon idempotente sur (entité, canal, référence externe) :
	 * un échange déjà connu est complété (champs vides, statut, corps, participants, liens),
	 * jamais dupliqué. Tout est écrit dans une transaction ; l'événement EXCHANGE_CREATE
	 * (ou EXCHANGE_MODIFY si l'échange a été complété) part après l'écriture complète.
	 *
	 * Données : channel, direction, date, ext_ref (obligatoires sauf ext_ref, remplacée par une
	 * empreinte) ; provider, subject, body_text, excerpt, status, outcome, category, duration,
	 * fk_user, is_private, has_attachments, thread_key, fk_actioncomm, import_key ;
	 * participants (role, value[, kind, name]) ; links (element_type, fk_element[, origin]).
	 *
	 * @param  array $data      Données du fournisseur
	 * @param  User  $user      Utilisateur qui enregistre
	 * @param  int   $notrigger 1 = sans événement
	 * @return int              id de l'échange (créé, ou EXISTANT si la référence externe est déjà connue :
	 *                           idempotence) ; -1 données invalides, -2 conflit d'insertion non résolu,
	 *                           -3 écriture dérivée en erreur (tout est annulé)
	 */
	public function record(array $data, User $user, $notrigger = 0)
	{
		global $conf;

		// Une instance peut servir à plusieurs record() de suite (fournisseur, migration) : l'état du
		// précédent appel ne doit pas fuir dans le suivant (RM4242 : « created » restait vrai).
		$this->created = false;
		$this->added_link = array();
		$this->links = array();
		$this->participants = array();
		$this->writeErrors = array();
		$this->error = '';

		$err = '';
		$data = self::prepareData($data, $err);
		if ($data === false) {
			$this->error = $err;
			return -1;
		}
		$entity = (int) ($data['entity'] ?? $conf->entity);

		$this->db->begin();

		$id = $this->fetchIdByExtRef($entity, $data['channel'], $data['ext_ref']);
		$changed = false;
		if ($id === 0) {
			$id = $this->insertExchange($entity, $data, $user);
			if ($id < 0) {
				// Inséré entre-temps par un autre processus (index unique) : on complète celui-là.
				$id = $this->fetchIdByExtRef($entity, $data['channel'], $data['ext_ref']);
				if ($id === 0) {
					$this->db->rollback();
					return -2;
				}
			} else {
				$this->created = true;
			}
		}
		if (!$this->created) {
			$this->fetch($id);
			$this->oldcopy = clone $this;
			$changed = $this->completeExchange($id, $data);
		}

		// Corps (seulement s'il manque)
		if (isset($data['body_text']) && $data['body_text'] !== '') {
			$changed = $this->saveBody($id, $data['body_text'], !empty($data['body_truncated'])) || $changed;
		}

		// Participants
		$addr = new MmiExchangeAddress($this->db);
		$addressIds = array();
		foreach ($data['participants'] as $p) {
			$fkAddress = $addr->resolve($p['kind'], $p['value'], $p['name']);
			if ($fkAddress > 0) {
				// Compteur incrémental : +1 seulement à la PREMIÈRE participation du correspondant à cet
				// échange (quel que soit le rôle) — plus de COUNT(DISTINCT) à chaque échange (RM4243, perf)
				$firstInExchange = !$this->deferCounters && !$this->hasParticipation($id, $fkAddress);
				$added = $this->addParticipant($id, $fkAddress, $p['role']);
				$changed = $added || $changed;
				$addressIds[] = array($fkAddress, $p['role']);
				if (!$this->deferCounters) {
					$this->touchAddress($fkAddress, $data['date'], $added && $firstInExchange);
				}
			}
		}

		// Fil
		$fkConversation = 0;
		if (!empty($data['thread_key'])) {
			$fkConversation = $this->attachConversation($id, $entity, $data);
		}

		// Liens : fournisseur, puis fil, puis correspondants
		$dates = array($data['date'], $data['direction'], $data['channel']);
		foreach ($data['links'] as $l) {
			$changed = $this->insertLink($id, $l['element_type'], $l['fk_element'], $l['origin'], $dates, $user) || $changed;
		}
		if ($fkConversation > 0) {
			$changed = $this->inheritThreadLinks($id, $fkConversation, $dates, $user) || $changed;
		}
		foreach ($addressIds as $a) {
			list($fkAddress, $role) = $a;
			$origin = ($role === 'from') ? 'sender' : 'recipient';
			foreach ($addr->fetchRecordLinks($fkAddress) as $rl) {
				if ($rl['element_type'] === 'user') {
					continue;
				}
				$changed = $this->insertLink($id, $rl['element_type'], $rl['fk_element'], $origin, $dates, $user) || $changed;
			}
		}
		// Correspondant email sans fiche, à un domaine déclaré par un tiers : lien « domain » (RM4196).
		if ($data['channel'] === 'email') {
			if (!class_exists('MmiExchangeRelink')) {
				dol_include_once('/mmiexchanges/class/mmiexchangerelink.class.php');
			}
			foreach ($addressIds as $a) {
				$fkAddress = (int) $a[0];
				$hasRecord = false;
				foreach ($addr->fetchRecordLinks($fkAddress) as $rl) {
					if ($rl['element_type'] === 'societe' || $rl['element_type'] === 'socpeople') {
						$hasRecord = true;
						break;
					}
				}
				if ($hasRecord) {
					continue;
				}
				$resql = $this->db->query('SELECT domain, is_generic FROM '.$this->db->prefix()."mmiexchanges_address WHERE rowid = ".$fkAddress." AND kind = 'email'");
				$ao = $resql ? $this->db->fetch_object($resql) : null;
				if ($ao && !(int) $ao->is_generic) {
					$fkSocDomain = MmiExchangeRelink::thirdpartyForDomain($this->db, $ao->domain);
					if ($fkSocDomain > 0) {
						$changed = $this->insertLink($id, 'societe', $fkSocDomain, 'domain', $dates, $user) || $changed;
					}
				}
			}
		}
		$this->refreshMainThirdparty($id);

		// Une écriture dérivée (corps, participant, lien) en erreur annule tout : jamais d'échange à moitié
		// écrit (RM4242). Un doublon concurrent sur un index unique n'est pas une erreur.
		if (!empty($this->writeErrors)) {
			$this->db->rollback();
			$this->created = false;
			$this->error = implode(' ; ', $this->writeErrors);
			return -3;
		}

		$this->db->commit();

		$this->fetch($id);
		$this->fetchLinks();
		$this->fetchParticipants();
		if (!$notrigger) {
			if ($this->created) {
				$this->call_trigger('EXCHANGE_CREATE', $user);
			} elseif ($changed) {
				$this->call_trigger('EXCHANGE_MODIFY', $user);
			}
		}

		return $id;
	}

	/**
	 * Change le statut d'un échange (retour d'envoi, rebond…) et déclenche EXCHANGE_MODIFY.
	 *
	 * @param  int    $id     Échange
	 * @param  string $status Statut
	 * @param  User   $user   Utilisateur
	 * @return int            1 si OK, <0 si erreur
	 */
	public function setStatus($id, $status, User $user)
	{
		if ($this->fetch($id) <= 0) {
			return -1;
		}
		$this->oldcopy = clone $this;
		$sql = 'UPDATE '.$this->db->prefix().$this->table_element." SET status = '".$this->db->escape($status)."' WHERE rowid = ".((int) $id);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -2;
		}
		$this->status = $status;
		$this->fetchLinks();
		$this->fetchParticipants();
		$this->call_trigger('EXCHANGE_MODIFY', $user);

		return 1;
	}

	/**
	 * Rattache un échange à un objet (à la main, ou découvert après coup) ; déclenche EXCHANGE_LINK.
	 *
	 * @param  int    $id          Échange
	 * @param  string $elementType Type d'objet (societe, socpeople, projet, propal, commande, facture…)
	 * @param  int    $fkElement   id de l'objet
	 * @param  string $origin      Origine (manuel par défaut)
	 * @param  User   $user        Utilisateur
	 * @return int                 1 si ajouté, 0 si déjà présent (même échange, type, objet, origine),
	 *                             -1 échange inconnu, -2 origine invalide, -3 objet invalide, -4 erreur SQL
	 */
	public function addLink($id, $elementType, $fkElement, $origin, User $user)
	{
		if ($this->fetch($id) <= 0) {
			return -1;
		}
		$origin = ((string) $origin !== '') ? (string) $origin : self::ORIGIN_MANUAL;
		if (!self::isValidOrigin($origin)) {
			$this->error = 'Bad origin '.$origin;
			return -2;
		}
		if ((int) $fkElement <= 0 || (string) $elementType === '') {
			$this->error = 'Bad element';
			return -3;
		}
		$this->writeErrors = array();
		$dates = array($this->date_exchange, $this->direction, $this->channel);
		$added = $this->insertLink($id, $elementType, (int) $fkElement, $origin, $dates, $user);
		if (!empty($this->writeErrors)) {
			$this->error = implode(' ; ', $this->writeErrors);
			return -4;
		}
		if ($elementType === 'societe') {
			$this->refreshMainThirdparty($id);
		}
		if ($added) {
			$this->added_link = array('element_type' => $elementType, 'fk_element' => (int) $fkElement, 'origin' => $origin);
			$this->fetchLinks();
			$this->fetchParticipants();
			$this->call_trigger('EXCHANGE_LINK', $user);
		}

		return $added ? 1 : 0;
	}

	/**
	 * Retire les liens d'origines données, avant un recalcul. Les liens « manuel » restent toujours.
	 *
	 * @param  int      $id      Échange
	 * @param  string[] $origins Origines à retirer
	 * @param  User     $user    Utilisateur
	 * @return int               Nombre de liens retirés, <0 si erreur
	 */
	public function removeLinks($id, array $origins, User $user)
	{
		$origins = array_values(array_diff($origins, array(self::ORIGIN_MANUAL)));
		if (empty($origins)) {
			return 0;
		}
		$in = array();
		foreach ($origins as $o) {
			$in[] = "'".$this->db->escape($o)."'";
		}
		$sql = 'DELETE FROM '.$this->db->prefix().'mmiexchanges_link WHERE fk_exchange = '.((int) $id).' AND origin IN ('.implode(',', $in).')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$n = $this->db->affected_rows($resql);
		$this->refreshMainThirdparty($id);

		return $n;
	}

	/**
	 * Détache à la main un échange d'un objet : seul le lien d'origine « manuel » est retiré (les liens
	 * posés par le fournisseur, le fil ou les correspondants restent). Déclenche EXCHANGE_MODIFY.
	 *
	 * @param  int    $id          Échange
	 * @param  string $elementType Type d'objet
	 * @param  int    $fkElement   id de l'objet
	 * @param  User   $user        Utilisateur
	 * @return int                 1 si retiré, 0 si aucun lien manuel, <0 si erreur
	 */
	public function removeManualLink($id, $elementType, $fkElement, User $user)
	{
		$sql = 'DELETE FROM '.$this->db->prefix().'mmiexchanges_link WHERE fk_exchange = '.((int) $id)
			." AND element_type = '".$this->db->escape($elementType)."' AND fk_element = ".((int) $fkElement)
			." AND origin = '".$this->db->escape(self::ORIGIN_MANUAL)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$n = $this->db->affected_rows($resql);
		if ($n > 0) {
			if ($elementType === 'societe') {
				$this->refreshMainThirdparty($id);
			}
			if ($this->fetch($id) > 0) {
				$this->fetchLinks();
				$this->fetchParticipants();
				$this->call_trigger('EXCHANGE_MODIFY', $user);
			}
		}

		return $n > 0 ? 1 : 0;
	}

	/**
	 * @param  int    $id  Échange
	 * @param  string $ref Inutilisé
	 * @return int         1 si trouvé, 0 si absent, <0 si erreur
	 */
	public function fetch($id, $ref = '')
	{
		$sql = 'SELECT * FROM '.$this->db->prefix().$this->table_element.' WHERE rowid = '.((int) $id);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->id = (int) $obj->rowid;
		foreach (array('entity', 'channel', 'direction', 'ext_ref', 'provider', 'fk_conversation', 'subject', 'excerpt', 'status', 'outcome', 'category', 'duration', 'fk_user', 'fk_soc', 'is_private', 'has_attachments', 'fk_actioncomm', 'fk_user_creat', 'import_key') as $f) {
			$this->$f = $obj->$f;
		}
		$this->date_exchange = $this->db->jdate($obj->date_exchange);
		$this->date_creation = $this->db->jdate($obj->date_creation);

		return 1;
	}

	/**
	 * Charge $this->links.
	 *
	 * @return void
	 */
	public function fetchLinks()
	{
		$this->links = array();
		$sql = 'SELECT element_type, fk_element, origin FROM '.$this->db->prefix().'mmiexchanges_link WHERE fk_exchange = '.((int) $this->id).' ORDER BY rowid';
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$this->links[] = array('element_type' => $obj->element_type, 'fk_element' => (int) $obj->fk_element, 'origin' => $obj->origin);
		}
	}

	/**
	 * Charge $this->participants.
	 *
	 * @return void
	 */
	public function fetchParticipants()
	{
		$this->participants = array();
		$sql = 'SELECT p.role, a.kind, a.value, a.rowid AS fk_address FROM '.$this->db->prefix().'mmiexchanges_participant AS p';
		$sql .= ' INNER JOIN '.$this->db->prefix().'mmiexchanges_address AS a ON a.rowid = p.fk_address WHERE p.fk_exchange = '.((int) $this->id).' ORDER BY p.rowid';
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$this->participants[] = array('role' => $obj->role, 'kind' => $obj->kind, 'value' => $obj->value, 'fk_address' => (int) $obj->fk_address);
		}
	}

	/**
	 * @param  int    $entity  Entité
	 * @param  string $channel Canal
	 * @param  string $extRef  Référence normalisée
	 * @return int             id, 0 si absent
	 */
	public function fetchIdByExtRef($entity, $channel, $extRef)
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().$this->table_element.' WHERE entity = '.((int) $entity);
		$sql .= " AND channel = '".$this->db->escape($channel)."' AND ext_ref = '".$this->db->escape($extRef)."'";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return (int) $obj->rowid;
		}

		return 0;
	}

	/**
	 * @param  int   $entity Entité
	 * @param  array $data   Données préparées
	 * @param  User  $user   Utilisateur
	 * @return int           id, <0 si l'insertion échoue
	 */
	/**
	 * Exécute une écriture dérivée de record() ; une erreur (hors doublon d'index unique, possible entre
	 * deux processus) est notée pour annuler la transaction.
	 *
	 * @param  string $sql  Requête
	 * @param  string $what Libellé pour le message d'erreur
	 * @return bool         Vrai si une ligne a été écrite
	 */
	private function checkedWrite($sql, $what)
	{
		if ($this->db->query($sql)) {
			return true;
		}
		if ($this->db->lasterrno() !== 'DB_ERROR_RECORD_ALREADY_EXISTS') {
			$this->writeErrors[] = $what.' : '.$this->db->lasterror();
		}
		return false;
	}

	private function insertExchange($entity, array $data, User $user)
	{
		$q = function ($v, $max = 0) {
			if ($v === null || $v === '') {
				return 'NULL';
			}
			$v = (string) $v;
			if ($max > 0) {
				$v = dol_trunc($v, $max, 'right', 'UTF-8', 1);
			}
			return "'".$this->db->escape($v)."'";
		};
		$i = function ($v) {
			return ($v === null || $v === '') ? 'NULL' : (string) ((int) $v);
		};
		$sql = 'INSERT INTO '.$this->db->prefix().$this->table_element.' (entity, channel, direction, date_exchange, ext_ref, provider, subject, excerpt, status, outcome, category, duration, fk_user, is_private, has_attachments, fk_actioncomm, date_creation, fk_user_creat, import_key) VALUES (';
		$sql .= ((int) $entity).', '.$q($data['channel']).', '.$q($data['direction']).", '".$this->db->idate($data['date'])."', ".$q($data['ext_ref']).', '.$q($data['provider'], 32).', ';
		$sql .= $q($data['subject'] ?? null, 512).', '.$q($data['excerpt'] ?? null, 255).', '.$q($data['status'] ?? null, 16).', '.$q($data['outcome'] ?? null, 32).', '.$q($data['category']).', ';
		$sql .= $i($data['duration'] ?? null).', '.$i($data['fk_user'] ?? null).', '.((int) !empty($data['is_private'])).', '.((int) !empty($data['has_attachments'])).', '.$i($data['fk_actioncomm'] ?? null).', ';
		$sql .= "'".$this->db->idate(dol_now())."', ".((int) $user->id).', '.$q($data['import_key'] ?? null, 14).')';
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return (int) $this->db->last_insert_id($this->db->prefix().$this->table_element);
	}

	/**
	 * Complète un échange existant : un champ fourni ne remplace qu'un champ vide, sauf le statut
	 * (dernier connu) ; le sens n'est jamais modifié.
	 *
	 * @param  int   $id   Échange
	 * @param  array $data Données préparées
	 * @return bool        Vrai si quelque chose a changé
	 */
	private function completeExchange($id, array $data)
	{
		$set = array();
		foreach (array('subject' => 512, 'excerpt' => 255, 'outcome' => 32) as $f => $max) {
			if (empty($this->$f) && !empty($data[$f])) {
				$set[] = $f." = '".$this->db->escape(dol_trunc((string) $data[$f], $max, 'right', 'UTF-8', 1))."'";
			}
		}
		foreach (array('duration', 'fk_user', 'fk_actioncomm') as $f) {
			if (empty($this->$f) && !empty($data[$f])) {
				$set[] = $f.' = '.((int) $data[$f]);
			}
		}
		if (!empty($data['status']) && $data['status'] !== $this->status) {
			$set[] = "status = '".$this->db->escape(dol_trunc((string) $data['status'], 16, 'right', 'UTF-8', 1))."'";
		}
		if (!empty($data['is_private']) && !(int) $this->is_private) {
			$set[] = 'is_private = 1';
		}
		if (!empty($data['has_attachments']) && !(int) $this->has_attachments) {
			$set[] = 'has_attachments = 1';
		}
		if (empty($set)) {
			return false;
		}
		$this->db->query('UPDATE '.$this->db->prefix().$this->table_element.' SET '.implode(', ', $set).' WHERE rowid = '.((int) $id));

		return true;
	}

	/**
	 * @param  int    $id   Échange
	 * @param  string $text Corps
	 * @return bool         Vrai si écrit (absent auparavant)
	 */
	private function saveBody($id, $text, $alreadyTruncated = false)
	{
		$resql = $this->db->query('SELECT fk_exchange FROM '.$this->db->prefix().'mmiexchanges_body WHERE fk_exchange = '.((int) $id));
		if ($resql && $this->db->num_rows($resql)) {
			return false;
		}
		$max = 4000000;
		// API 1.1 : body_truncated signale un corps déjà tronqué par le fournisseur (OU avec notre limite).
		$truncated = (strlen($text) > $max || $alreadyTruncated) ? 1 : 0;
		if ($truncated) {
			$text = mb_strcut($text, 0, $max, 'UTF-8');
		}
		$sql = 'INSERT INTO '.$this->db->prefix().'mmiexchanges_body (fk_exchange, body_text, is_truncated) VALUES ('.((int) $id).", '".$this->db->escape($text)."', ".$truncated.')';

		return $this->checkedWrite($sql, 'body');
	}

	/**
	 * @param  int    $id        Échange
	 * @param  int    $fkAddress Correspondant
	 * @param  string $role      Rôle
	 * @return bool              Vrai si ajouté
	 */
	private function addParticipant($id, $fkAddress, $role)
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'mmiexchanges_participant WHERE fk_exchange = '.((int) $id).' AND fk_address = '.((int) $fkAddress)." AND role = '".$this->db->escape($role)."'";
		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql)) {
			return false;
		}
		$sql = 'INSERT INTO '.$this->db->prefix().'mmiexchanges_participant (fk_exchange, fk_address, role) VALUES ('.((int) $id).', '.((int) $fkAddress).", '".$this->db->escape($role)."')";

		return $this->checkedWrite($sql, 'participant');
	}

	/**
	 * Le correspondant participe-t-il déjà à cet échange (quel que soit le rôle) ? Index uk_mmiexchanges_participant.
	 *
	 * @param  int $id        Échange
	 * @param  int $fkAddress Correspondant
	 * @return bool
	 */
	private function hasParticipation($id, $fkAddress)
	{
		$resql = $this->db->query('SELECT 1 FROM '.$this->db->prefix().'mmiexchanges_participant WHERE fk_exchange = '.((int) $id).' AND fk_address = '.((int) $fkAddress).' LIMIT 1');

		return $resql && $this->db->num_rows($resql) > 0;
	}

	/**
	 * Compteur et date du dernier échange d'un correspondant, en incrémental.
	 *
	 * @param  int  $fkAddress Correspondant
	 * @param  int  $date      Date de l'échange
	 * @param  bool $increment Nouvelle participation : compteur + 1
	 * @return void
	 */
	private function touchAddress($fkAddress, $date, $increment)
	{
		$d = "'".$this->db->idate($date)."'";
		$sql = 'UPDATE '.$this->db->prefix().'mmiexchanges_address SET date_last_exchange = CASE WHEN date_last_exchange IS NULL OR date_last_exchange < '.$d.' THEN '.$d.' ELSE date_last_exchange END';
		if ($increment) {
			$sql .= ', nb_exchanges = nb_exchanges + 1';
		}
		$sql .= ' WHERE rowid = '.((int) $fkAddress);
		$this->db->query($sql);
	}

	/**
	 * Recalcul groupé des compteurs des correspondants et des fils (fin d'une reprise en mode lot, ou
	 * réparation). Deux requêtes, quelle que soit la volumétrie.
	 *
	 * @param  DoliDB $db Base
	 * @return array      array('addresses' => lignes modifiées, 'conversations' => lignes modifiées)
	 */
	public static function recountAll($db)
	{
		$p = $db->prefix();
		$out = array('addresses' => 0, 'conversations' => 0);
		$sql = 'UPDATE '.$p.'mmiexchanges_address AS a LEFT JOIN (SELECT pa.fk_address, COUNT(DISTINCT pa.fk_exchange) AS n, MAX(e.date_exchange) AS d';
		$sql .= ' FROM '.$p.'mmiexchanges_participant AS pa INNER JOIN '.$p.'mmiexchanges_exchange AS e ON e.rowid = pa.fk_exchange GROUP BY pa.fk_address) AS s ON s.fk_address = a.rowid';
		$sql .= ' SET a.nb_exchanges = COALESCE(s.n, 0), a.date_last_exchange = s.d';
		$r = $db->query($sql);
		$out['addresses'] = $r ? (int) $db->affected_rows($r) : -1;
		$sql = 'UPDATE '.$p.'mmiexchanges_conversation AS c LEFT JOIN (SELECT e.fk_conversation, COUNT(*) AS n, MIN(e.date_exchange) AS d1, MAX(e.date_exchange) AS d2,';
		$sql .= " SUBSTRING_INDEX(GROUP_CONCAT(e.direction ORDER BY e.date_exchange DESC, e.rowid DESC SEPARATOR ','), ',', 1) AS dir";
		$sql .= ' FROM '.$p.'mmiexchanges_exchange AS e WHERE e.fk_conversation IS NOT NULL GROUP BY e.fk_conversation) AS s ON s.fk_conversation = c.rowid';
		$sql .= ' SET c.nb_exchanges = COALESCE(s.n, 0), c.date_first = s.d1, c.date_last = s.d2, c.last_direction = s.dir';
		$r = $db->query($sql);
		$out['conversations'] = $r ? (int) $db->affected_rows($r) : -1;

		return $out;
	}

	/**
	 * Rattache l'échange à son fil (créé au besoin) et met à jour les compteurs du fil.
	 *
	 * @param  int   $id     Échange
	 * @param  int   $entity Entité
	 * @param  array $data   Données préparées
	 * @return int           id du fil, 0 si échec
	 */
	private function attachConversation($id, $entity, array $data)
	{
		$key = dol_trunc((string) $data['thread_key'], 255, 'right', 'UTF-8', 1);
		$where = ' WHERE entity = '.((int) $entity)." AND channel = '".$this->db->escape($data['channel'])."' AND thread_key = '".$this->db->escape($key)."'";
		$resql = $this->db->query('SELECT rowid FROM '.$this->db->prefix().'mmiexchanges_conversation'.$where);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if ($obj) {
			$fk = (int) $obj->rowid;
		} else {
			$sql = 'INSERT INTO '.$this->db->prefix().'mmiexchanges_conversation (entity, channel, thread_key, subject, date_creation) VALUES (';
			$sql .= ((int) $entity).", '".$this->db->escape($data['channel'])."', '".$this->db->escape($key)."', ";
			$sql .= (!empty($data['subject']) ? "'".$this->db->escape(dol_trunc($data['subject'], 512, 'right', 'UTF-8', 1))."'" : 'NULL').", '".$this->db->idate(dol_now())."')";
			if ($this->db->query($sql)) {
				$fk = (int) $this->db->last_insert_id($this->db->prefix().'mmiexchanges_conversation');
			} else {
				$resql = $this->db->query('SELECT rowid FROM '.$this->db->prefix().'mmiexchanges_conversation'.$where);
				$obj = $resql ? $this->db->fetch_object($resql) : null;
				if (!$obj) {
					return 0;
				}
				$fk = (int) $obj->rowid;
			}
		}
		$t = $this->db->prefix().$this->table_element;
		$resql = $this->db->query('SELECT fk_conversation, date_exchange, direction FROM '.$t.' WHERE rowid = '.((int) $id));
		$cur = $resql ? $this->db->fetch_object($resql) : null;
		$previous = $cur ? (int) $cur->fk_conversation : 0;
		if ($previous === $fk) {
			return $fk;			// déjà dans ce fil : compteurs à jour
		}
		$this->db->query('UPDATE '.$t.' SET fk_conversation = '.$fk.' WHERE rowid = '.((int) $id));
		if ($this->deferCounters || !$cur) {
			return $fk;
		}
		// Compteurs incrémentaux du fil (RM4243, perf) : plus de COUNT / MIN / MAX à chaque échange
		$d = "'".$this->db->escape((string) $cur->date_exchange)."'";
		$sql = 'UPDATE '.$this->db->prefix().'mmiexchanges_conversation SET nb_exchanges = nb_exchanges + 1,';
		$sql .= ' date_first = CASE WHEN date_first IS NULL OR date_first > '.$d.' THEN '.$d.' ELSE date_first END,';
		$sql .= " last_direction = CASE WHEN date_last IS NULL OR date_last <= ".$d." THEN '".$this->db->escape((string) $cur->direction)."' ELSE last_direction END,";
		$sql .= ' date_last = CASE WHEN date_last IS NULL OR date_last < '.$d.' THEN '.$d.' ELSE date_last END';
		$sql .= ' WHERE rowid = '.$fk;
		$this->db->query($sql);
		if ($previous > 0) {
			// Changement de fil (rare) : l'ancien est recalculé entièrement
			$sql = 'UPDATE '.$this->db->prefix().'mmiexchanges_conversation SET';
			$sql .= ' nb_exchanges = (SELECT COUNT(*) FROM '.$t.' WHERE fk_conversation = '.$previous.'),';
			$sql .= ' date_first = (SELECT MIN(date_exchange) FROM '.$t.' WHERE fk_conversation = '.$previous.'),';
			$sql .= ' date_last = (SELECT MAX(date_exchange) FROM '.$t.' WHERE fk_conversation = '.$previous.'),';
			$sql .= ' last_direction = (SELECT direction FROM '.$t.' WHERE fk_conversation = '.$previous.' ORDER BY date_exchange DESC, rowid DESC LIMIT 1)';
			$sql .= ' WHERE rowid = '.$previous;
			$this->db->query($sql);
		}

		return $fk;
	}

	/**
	 * Une réponse hérite des liens « objet » des autres échanges du fil (hors tiers et contacts,
	 * qui viennent des correspondants).
	 *
	 * @param  int   $id             Échange
	 * @param  int   $fkConversation Fil
	 * @param  array $dates          (date, sens, canal) dénormalisés
	 * @param  User  $user           Utilisateur
	 * @return bool                  Vrai si un lien a été ajouté
	 */
	private function inheritThreadLinks($id, $fkConversation, array $dates, User $user)
	{
		$sql = 'SELECT DISTINCT l.element_type, l.fk_element FROM '.$this->db->prefix().'mmiexchanges_link AS l';
		$sql .= ' INNER JOIN '.$this->db->prefix().$this->table_element.' AS e ON e.rowid = l.fk_exchange';
		$sql .= ' WHERE e.fk_conversation = '.((int) $fkConversation).' AND e.rowid <> '.((int) $id);
		$sql .= " AND l.element_type NOT IN ('societe', 'socpeople', 'user')";
		$resql = $this->db->query($sql);
		$added = false;
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$added = $this->insertLink($id, $obj->element_type, (int) $obj->fk_element, 'thread', $dates, $user) || $added;
		}

		return $added;
	}

	/**
	 * @param  int    $id          Échange
	 * @param  string $elementType Type d'objet
	 * @param  int    $fkElement   id
	 * @param  string $origin      Origine
	 * @param  array  $dates       (date, sens, canal)
	 * @param  User   $user        Utilisateur
	 * @return bool                Vrai si ajouté
	 */
	private function insertLink($id, $elementType, $fkElement, $origin, array $dates, User $user)
	{
		if ($fkElement <= 0 || $elementType === '') {
			return false;
		}
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'mmiexchanges_link WHERE fk_exchange = '.((int) $id)." AND element_type = '".$this->db->escape($elementType)."' AND fk_element = ".((int) $fkElement)." AND origin = '".$this->db->escape($origin)."'";
		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql)) {
			return false;
		}
		list($date, $direction, $channel) = $dates;
		$sql = 'INSERT INTO '.$this->db->prefix().'mmiexchanges_link (fk_exchange, element_type, fk_element, origin, date_exchange, direction, channel, fk_user_creat, date_creation) VALUES (';
		$sql .= ((int) $id).", '".$this->db->escape($elementType)."', ".((int) $fkElement).", '".$this->db->escape($origin)."', '".$this->db->idate($date)."', '".$this->db->escape($direction)."', '".$this->db->escape($channel)."', ".((int) $user->id).", '".$this->db->idate(dol_now())."')";

		return $this->checkedWrite($sql, 'link');
	}

	/**
	 * Tiers principal (dénormalisé pour les lectures rapides) : le premier tiers lié, sinon le tiers
	 * d'un contact lié.
	 *
	 * @param  int $id Échange
	 * @return void
	 */
	private function refreshMainThirdparty($id)
	{
		$fkSoc = 0;
		$resql = $this->db->query('SELECT fk_element FROM '.$this->db->prefix()."mmiexchanges_link WHERE fk_exchange = ".((int) $id)." AND element_type = 'societe' ORDER BY (origin = 'manuel') DESC, (origin = 'provider') DESC, rowid LIMIT 1");
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$fkSoc = (int) $obj->fk_element;
		} else {
			$sql = 'SELECT sp.fk_soc FROM '.$this->db->prefix().'mmiexchanges_link AS l INNER JOIN '.$this->db->prefix().'socpeople AS sp ON sp.rowid = l.fk_element';
			$sql .= " WHERE l.fk_exchange = ".((int) $id)." AND l.element_type = 'socpeople' AND sp.fk_soc > 0 ORDER BY l.rowid LIMIT 1";
			$resql = $this->db->query($sql);
			if ($resql && ($obj = $this->db->fetch_object($resql))) {
				$fkSoc = (int) $obj->fk_soc;
			}
		}
		$this->db->query('UPDATE '.$this->db->prefix().$this->table_element.' SET fk_soc = '.($fkSoc > 0 ? $fkSoc : 'NULL').' WHERE rowid = '.((int) $id));
	}
}
