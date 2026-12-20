<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangedomain.class.php
 * \ingroup mmiexchanges
 * \brief   Domaines déclarés par tiers (RM4300) : la seule déclaration « domaine → tiers », pour tous les
 *          emails (envois natifs, agenda, mmimail). Décision de Mathieu (2026-12-20, « ok »).
 *
 * Règles reprises de MmimailDomain (RM4098, RM4272) : normalisation, un domaine pour un seul tiers,
 * jamais un domaine de l'entreprise ni une messagerie grand public. L'option « collecter » de mmimail
 * reste chez lui (llx_mmimail_domain_collect, clé vers cette table).
 *
 * Triggers : MMIEXCHANGES_DOMAIN_CREATE / _MODIFY / _DELETE, objet = cette classe chargée (id, domain,
 * fk_soc, with_subdomains, note_private).
 */

if (!class_exists('MmiExchangeRelink')) {
	require_once __DIR__.'/mmiexchangerelink.class.php';
}

/**
 * Domaines déclarés
 */
class MmiExchangeDomain
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string Code d'erreur stable : invalid, own, public, taken, nosoc, db */
	public $errorCode = '';

	/** @var int Ligne courante (après add / fetch, pour les triggers) */
	public $id = 0;
	/** @var string */
	public $domain = '';
	/** @var int */
	public $fk_soc = 0;
	/** @var int */
	public $with_subdomains = 1;
	/** @var string */
	public $note_private = '';
	/** @var string Pour les triggers */
	public $element = 'mmiexchanges_domain';

	/** @var array|null Cache de all() par entité */
	private static $cache = array();

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Vide le cache de all().
	 *
	 * @return void
	 */
	public static function resetCache()
	{
		self::$cache = array();
	}

	// ── Fonctions pures ─────────────────────────────────────────────────────────

	/**
	 * Domaine normalisé depuis une saisie : URL (hôte), adresse email ou « @domaine », chemin, « www. ».
	 *
	 * @param  string $raw Saisie brute
	 * @return string      Domaine, ou '' si rien d'exploitable
	 */
	public static function normalize($raw)
	{
		$v = strtolower(trim((string) $raw));
		if ($v === '') {
			return '';
		}
		if (strpos($v, '://') !== false) {
			$host = parse_url($v, PHP_URL_HOST);
			$v = ($host !== false && $host !== null) ? $host : $v;
		}
		if (strpos($v, '@') !== false) {
			$v = substr($v, strrpos($v, '@') + 1);
		}
		$v = explode('/', $v)[0];
		$v = explode('?', $v)[0];
		$v = trim($v, " \t.\u{00A0}");
		if (strpos($v, 'www.') === 0) {
			$v = substr($v, 4);
		}
		if ($v === '' || strpos($v, '.') === false || !preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/', $v) || strlen($v) > 191) {
			return '';
		}

		return $v;
	}

	/**
	 * Domaine d'une adresse email.
	 *
	 * @param  string $email Adresse
	 * @return string        Domaine normalisé, ou ''
	 */
	public static function domainOf($email)
	{
		$email = trim((string) $email);
		if ($email === '' || strpos($email, '@') === false) {
			return '';
		}

		return self::normalize(substr($email, strrpos($email, '@') + 1));
	}

	/**
	 * Domaines de l'entreprise (réglage MMIEXCHANGES_OWN_DOMAINS) : jamais ceux d'un tiers.
	 *
	 * @param  string|null $raw Liste brute ; null = réglage
	 * @return string[]
	 */
	public static function ownDomains($raw = null)
	{
		if ($raw === null) {
			$raw = function_exists('getDolGlobalString') ? getDolGlobalString('MMIEXCHANGES_OWN_DOMAINS') : '';
		}
		$out = array();
		foreach (preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) as $r) {
			$d = self::normalize($r);
			if ($d !== '') {
				$out[$d] = true;
			}
		}

		return array_keys($out);
	}

	/**
	 * Domaine (ou domaine d'une adresse) de l'entreprise, sous-domaines compris ?
	 *
	 * @param  string        $domainOrEmail Domaine ou adresse
	 * @param  string[]|null $own           Domaines de l'entreprise ; null = réglage
	 * @return bool
	 */
	public static function isOwn($domainOrEmail, $own = null)
	{
		$v = (string) $domainOrEmail;
		$d = strpos($v, '@') !== false ? self::domainOf($v) : self::normalize($v);
		if ($d === '') {
			return false;
		}
		foreach ($own === null ? self::ownDomains() : (array) $own as $o) {
			if ($d === $o || substr($d, -strlen('.'.$o)) === '.'.$o) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tiers d'une adresse ou d'un domaine : domaine de l'entreprise → 0 ; correspondance exacte ; puis
	 * domaines parents déclarés avec sous-domaines, du plus précis au plus général.
	 *
	 * @param  string     $emailOrDomain Adresse ou domaine
	 * @param  array|null $declared      domaine => array('fk_soc' =>, 'with_subdomains' =>) ; null = all()
	 * @param  string[]|null $own        Domaines de l'entreprise ; null = réglage
	 * @return int                       Tiers, ou 0
	 */
	public function resolve($emailOrDomain, $declared = null, $own = null)
	{
		return self::resolveIn($emailOrDomain, $declared === null ? $this->all() : $declared, $own);
	}

	/**
	 * Version pure de resolve().
	 *
	 * @param  string        $emailOrDomain Adresse ou domaine
	 * @param  array         $declared      Déclarations
	 * @param  string[]|null $own           Domaines de l'entreprise ; null = réglage
	 * @return int
	 */
	public static function resolveIn($emailOrDomain, array $declared, $own = null)
	{
		$v = (string) $emailOrDomain;
		$d = strpos($v, '@') !== false ? self::domainOf($v) : self::normalize($v);
		if ($d === '' || !$declared || self::isOwn($d, $own)) {
			return 0;
		}
		if (isset($declared[$d])) {
			return (int) $declared[$d]['fk_soc'];
		}
		$parts = explode('.', $d);
		while (count($parts) > 2) {
			array_shift($parts);
			$c = implode('.', $parts);
			if (isset($declared[$c]) && !empty($declared[$c]['with_subdomains'])) {
				return (int) $declared[$c]['fk_soc'];
			}
		}

		return 0;
	}

	// ── Lecture ────────────────────────────────────────────────────────────────

	/**
	 * Toutes les déclarations d'une entité.
	 *
	 * @param  int  $entity Entité (0 = courante)
	 * @param  bool $force  Ignorer le cache
	 * @return array        domaine => array('id' =>, 'fk_soc' =>, 'with_subdomains' =>)
	 */
	public function all($entity = 0, $force = false)
	{
		global $conf;
		$entity = (int) ($entity > 0 ? $entity : (isset($conf->entity) ? $conf->entity : 1));
		if (!$force && isset(self::$cache[$entity])) {
			return self::$cache[$entity];
		}
		$out = array();
		$resql = $this->db->query('SELECT rowid, domain, fk_soc, with_subdomains FROM '.$this->db->prefix().'mmiexchanges_domain WHERE entity = '.$entity);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[strtolower($o->domain)] = array('id' => (int) $o->rowid, 'fk_soc' => (int) $o->fk_soc, 'with_subdomains' => (int) $o->with_subdomains);
		}
		self::$cache[$entity] = $out;

		return $out;
	}

	/**
	 * Domaines déclarés d'un tiers.
	 *
	 * @param  int $fkSoc Tiers
	 * @return array      Liste de array('id', 'domain', 'with_subdomains', 'note')
	 */
	public function forThirdparty($fkSoc)
	{
		$out = array();
		$resql = $this->db->query('SELECT rowid, domain, with_subdomains, note_private FROM '.$this->db->prefix().'mmiexchanges_domain WHERE fk_soc = '.((int) $fkSoc).' AND entity IN ('.getEntity('societe').') ORDER BY domain');
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = array('id' => (int) $o->rowid, 'domain' => $o->domain, 'with_subdomains' => (int) $o->with_subdomains, 'note' => (string) $o->note_private);
		}

		return $out;
	}

	/**
	 * Charge une déclaration.
	 *
	 * @param  int $id Identifiant
	 * @return int     1 si trouvée, 0 sinon
	 */
	public function fetch($id)
	{
		$resql = $this->db->query('SELECT rowid, domain, fk_soc, with_subdomains, note_private FROM '.$this->db->prefix().'mmiexchanges_domain WHERE rowid = '.((int) $id));
		$o = $resql ? $this->db->fetch_object($resql) : null;
		if (!$o) {
			return 0;
		}
		$this->id = (int) $o->rowid;
		$this->domain = $o->domain;
		$this->fk_soc = (int) $o->fk_soc;
		$this->with_subdomains = (int) $o->with_subdomains;
		$this->note_private = (string) $o->note_private;

		return 1;
	}

	// ── Écriture ───────────────────────────────────────────────────────────────

	/**
	 * Déclare un domaine pour un tiers. Déjà déclaré pour ce tiers : met à jour « sous-domaines » et
	 * renvoie l'identifiant existant.
	 *
	 * @param  User   $user           Utilisateur
	 * @param  string $raw            Domaine (ou adresse, ou URL)
	 * @param  int    $fkSoc          Tiers
	 * @param  bool   $withSubdomains Inclure les sous-domaines
	 * @param  string $note           Note
	 * @param  bool   $relink         Recalculer les rattachements du tiers
	 * @return int                    Identifiant, -1 si refus ou erreur ($this->error, $this->errorCode)
	 */
	public function add($user, $raw, $fkSoc, $withSubdomains = true, $note = '', $relink = true)
	{
		global $conf;
		$this->error = $this->errorCode = '';
		$domain = self::normalize($raw);
		if ($domain === '') {
			return $this->fail('invalid', 'MMIExchangesDomainInvalid', $raw);
		}
		if ((int) $fkSoc <= 0) {
			return $this->fail('nosoc', 'MMIExchangesDomainNoThirdparty', '');
		}
		if (self::isOwn($domain)) {
			return $this->fail('own', 'MMIExchangesDomainOwn', $domain);
		}
		if (MmiExchangeRelink::isPublicDomain($domain)) {
			return $this->fail('public', 'MMIExchangesDomainPublic', $domain);
		}
		$entity = (int) $conf->entity;
		$existing = $this->all($entity, true);
		if (isset($existing[$domain])) {
			if ((int) $existing[$domain]['fk_soc'] !== (int) $fkSoc) {
				return $this->fail('taken', 'MMIExchangesDomainTaken', $domain);
			}
			$id = (int) $existing[$domain]['id'];
			if ((int) $existing[$domain]['with_subdomains'] !== ($withSubdomains ? 1 : 0)) {
				$this->update($id, $user, $withSubdomains, null, $relink);
			}

			return $id;
		}
		$sql = 'INSERT INTO '.$this->db->prefix().'mmiexchanges_domain (entity, domain, fk_soc, with_subdomains, note_private, date_creation, fk_user_creat) VALUES ('
			.$entity.", '".$this->db->escape($domain)."', ".((int) $fkSoc).', '.($withSubdomains ? 1 : 0).', '
			.($note !== '' ? "'".$this->db->escape($note)."'" : 'NULL').", '".$this->db->idate(dol_now())."', ".((int) $user->id).')';
		if (!$this->db->query($sql)) {
			return $this->fail('db', $this->db->lasterror(), '');
		}
		self::resetCache();
		$this->id = (int) $this->db->last_insert_id($this->db->prefix().'mmiexchanges_domain');
		$this->domain = $domain;
		$this->fk_soc = (int) $fkSoc;
		$this->with_subdomains = $withSubdomains ? 1 : 0;
		$this->note_private = (string) $note;
		$this->trigger('MMIEXCHANGES_DOMAIN_CREATE', $user);
		if ($relink) {
			$this->relinkThirdparty((int) $fkSoc, $user);
		}

		return $this->id;
	}

	/**
	 * Modifie « sous-domaines » et/ou la note.
	 *
	 * @param  int         $id             Déclaration
	 * @param  User        $user           Utilisateur
	 * @param  bool|null   $withSubdomains null = inchangé
	 * @param  string|null $note           null = inchangée
	 * @param  bool        $relink         Recalculer
	 * @return int                         1 si OK, -1 sinon
	 */
	public function update($id, $user, $withSubdomains = null, $note = null, $relink = true)
	{
		if (!$this->fetch($id)) {
			return $this->fail('db', 'NotFound', '');
		}
		$set = array('fk_user_modif = '.((int) $user->id));
		if ($withSubdomains !== null) {
			$set[] = 'with_subdomains = '.($withSubdomains ? 1 : 0);
			$this->with_subdomains = $withSubdomains ? 1 : 0;
		}
		if ($note !== null) {
			$set[] = 'note_private = '.($note !== '' ? "'".$this->db->escape($note)."'" : 'NULL');
			$this->note_private = (string) $note;
		}
		if (!$this->db->query('UPDATE '.$this->db->prefix().'mmiexchanges_domain SET '.implode(', ', $set).' WHERE rowid = '.((int) $id))) {
			return $this->fail('db', $this->db->lasterror(), '');
		}
		self::resetCache();
		$this->trigger('MMIEXCHANGES_DOMAIN_MODIFY', $user);
		if ($relink && $withSubdomains !== null) {
			$this->relinkThirdparty($this->fk_soc, $user);
		}

		return 1;
	}

	/**
	 * Retire une déclaration.
	 *
	 * @param  int  $id     Déclaration
	 * @param  User $user   Utilisateur
	 * @param  bool $relink Recalculer les rattachements du tiers
	 * @return int          1 si fait, 0 si absente, -1 si erreur
	 */
	public function remove($id, $user, $relink = true)
	{
		if (!$this->fetch($id)) {
			return 0;
		}
		$this->trigger('MMIEXCHANGES_DOMAIN_DELETE', $user);
		if (!$this->db->query('DELETE FROM '.$this->db->prefix().'mmiexchanges_domain WHERE rowid = '.((int) $id))) {
			return $this->fail('db', $this->db->lasterror(), '');
		}
		self::resetCache();
		if ($relink) {
			$this->relinkThirdparty($this->fk_soc, $user);
		}

		return 1;
	}

	/**
	 * Recalcul des rattachements d'un tiers (RM4196).
	 *
	 * @param  int  $fkSoc Tiers
	 * @param  User $user  Utilisateur
	 * @return int         Échanges touchés
	 */
	public function relinkThirdparty($fkSoc, $user)
	{
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$soc = new Societe($this->db);
		if ($soc->fetch((int) $fkSoc) <= 0) {
			return 0;
		}
		$relink = new MmiExchangeRelink($this->db);

		return $relink->relinkRecord('societe', (int) $fkSoc, MmiExchangeRelink::collectValues('societe', $soc), (int) $user->id);
	}

	/**
	 * Refus ou erreur.
	 *
	 * @param  string $code  Code stable
	 * @param  string $key   Clé de traduction ou message
	 * @param  string $param Paramètre du message
	 * @return int           -1
	 */
	private function fail($code, $key, $param)
	{
		global $langs;
		$this->errorCode = $code;
		$this->error = (is_object($langs) && $key !== '') ? $langs->trans($key, $param) : $key;

		return -1;
	}

	/**
	 * Déclenche un trigger Dolibarr (jamais bloquant pour la déclaration elle-même).
	 *
	 * @param  string $code Code
	 * @param  User   $user Utilisateur
	 * @return void
	 */
	private function trigger($code, $user)
	{
		global $conf, $langs;
		if (!is_object($user)) {
			return;
		}
		include_once DOL_DOCUMENT_ROOT.'/core/class/interfaces.class.php';
		$interface = new Interfaces($this->db);
		$interface->run_triggers($code, $this, $user, $langs, $conf);
	}

	// ── Reprise de l'extrafield mmiexchanges_domains (RM4300) ───────────────────

	/**
	 * Reprend dans la table les domaines de l'extrafield mmiexchanges_domains (avec sous-domaines), sans
	 * recalcul (les liens « domain » existants correspondent déjà). Un domaine refusé (entreprise, grand
	 * public) ou déjà déclaré pour un autre tiers est rapporté, jamais deviné.
	 *
	 * @param  User $user Utilisateur
	 * @return array      array('read' =>, 'added' =>, 'kept' => déjà présents, 'conflicts' => [« domaine : tiers A / tiers B »], 'refused' => [« domaine (raison) »], 'errors' => n)
	 */
	public function migrateFromExtrafield($user)
	{
		$out = array('read' => 0, 'added' => 0, 'kept' => 0, 'conflicts' => array(), 'refused' => array(), 'errors' => 0);
		if (!MmiExchangeRelink::hasDomainField($this->db)) {
			return $out;
		}
		$p = $this->db->prefix();
		$resql = $this->db->query('SELECT fk_object, '.MmiExchangeRelink::DOMAIN_FIELD.' AS domains FROM '.$p.'societe_extrafields WHERE '.MmiExchangeRelink::DOMAIN_FIELD." IS NOT NULL AND ".MmiExchangeRelink::DOMAIN_FIELD." <> ''");
		$rows = array();
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$rows[] = $o;
		}

		return $this->migrateFromExtrafieldRows($user, $rows);
	}

	/**
	 * Reprise à partir de lignes (fk_object, domains) déjà lues.
	 *
	 * @param  User  $user Utilisateur
	 * @param  array $rows Objets fk_object, domains
	 * @return array       Voir migrateFromExtrafield()
	 */
	public function migrateFromExtrafieldRows($user, array $rows)
	{
		$out = array('read' => 0, 'added' => 0, 'kept' => 0, 'conflicts' => array(), 'refused' => array(), 'errors' => 0);
		foreach ($rows as $o) {
			foreach (preg_split('/[\s,;]+/', strtolower((string) $o->domains), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
				$out['read']++;
				$before = $this->all(0, true);
				$d = self::normalize($raw);
				$id = $this->add($user, $raw, (int) $o->fk_object, true, '', false);
				if ($id > 0) {
					if ($d !== '' && isset($before[$d])) {
						$out['kept']++;
					} else {
						$out['added']++;
					}
				} elseif ($this->errorCode === 'taken') {
					$out['conflicts'][] = $d.' : '.$before[$d]['fk_soc'].' / '.(int) $o->fk_object;
				} elseif (in_array($this->errorCode, array('own', 'public', 'invalid'), true)) {
					$out['refused'][] = $raw.' ('.$this->errorCode.', tiers '.(int) $o->fk_object.')';
				} else {
					$out['errors']++;
				}
			}
		}

		return $out;
	}
}
