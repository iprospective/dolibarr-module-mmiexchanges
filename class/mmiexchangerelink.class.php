<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangerelink.class.php
 * \ingroup mmiexchanges
 * \brief   Rattachement recalculé quand une fiche change (RM4196).
 *
 * Les liens échange → fiches sont posés à l'enregistrement d'un échange, d'après les fiches qui
 * portent alors l'adresse ou le numéro. Quand une fiche change (email, téléphone, domaine déclaré
 * ajouté ou retiré), on recalcule, POUR CETTE FICHE SEULEMENT :
 *  1. ses rattachements correspondant → fiche (mmiexchanges_address_link, source « fiche ») ;
 *  2. les liens DÉDUITS de ses échanges : origines « sender » / « recipient » (par ses correspondants)
 *     et, pour un tiers, « domain » (par ses domaines déclarés).
 * Les liens posés à la main (« manuel »), par le fournisseur, le fil, le suivi ou l'agenda ne sont
 * jamais touchés. Tout est ciblé (index fk_address, element_type/fk_element) : pas de balayage complet.
 */

if (!class_exists('MmiExchangeAddress')) {
	dol_include_once('/mmiexchanges/class/mmiexchangeaddress.class.php');
}

/**
 * Recalcul des rattachements d'une fiche (tiers, contact, utilisateur).
 */
class MmiExchangeRelink
{
	/** Origines de liens que ce recalcul possède (et seules celles-là) */
	const DERIVED_ORIGINS = array('sender', 'recipient', 'domain');

	/** Extrafield des domaines déclarés d'un tiers (liste séparée par des virgules) */
	const DOMAIN_FIELD = 'mmiexchanges_domains';

	/**
	 * Domaines grand public : deux personnes qui y ont une adresse n'ont rien à voir l'une avec l'autre
	 * (liste reprise de mmimail, MmimailMatcher::$public_domains ; extensible par MMIEXCHANGES_PUBLIC_DOMAINS).
	 */
	const PUBLIC_DOMAINS = array('gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.fr',
		'outlook.com', 'outlook.fr', 'live.fr', 'live.com', 'msn.com', 'yahoo.com', 'yahoo.fr',
		'orange.fr', 'wanadoo.fr', 'free.fr', 'sfr.fr', 'neuf.fr', 'laposte.net', 'bbox.fr',
		'numericable.fr', 'aol.com', 'icloud.com', 'me.com', 'mac.com', 'protonmail.com', 'proton.me',
		'gmx.fr', 'gmx.com', 'club-internet.fr', 'voila.fr', 'aliceadsl.fr', 'dbmail.com');

	/** @var DoliDB */
	public $db;
	/** @var bool Essai à blanc : compte sans écrire */
	public $dryRun = false;
	/** @var array Compteurs du dernier recalcul (cumulés) */
	public $stats = array('address_links_added' => 0, 'address_links_removed' => 0, 'links_added' => 0, 'links_removed' => 0, 'exchanges' => 0);
	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Domaine grand public (liste intégrée + réglage MMIEXCHANGES_PUBLIC_DOMAINS) ?
	 *
	 * @param  string      $domain Domaine
	 * @param  string|null $extra  Domaines en plus, séparés par des virgules ; null = réglage
	 * @return bool
	 */
	public static function isPublicDomain($domain, $extra = null)
	{
		$domain = strtolower(trim((string) $domain));
		if ($domain === '') {
			return true;
		}
		if ($extra === null) {
			$extra = function_exists('getDolGlobalString') ? getDolGlobalString('MMIEXCHANGES_PUBLIC_DOMAINS') : '';
		}
		$list = array_merge(self::PUBLIC_DOMAINS, array_filter(array_map('trim', explode(',', strtolower((string) $extra)))));
		if (in_array($domain, $list, true)) {
			return true;
		}

		// Dictionnaire modifiable de mmimail (RM4272), lu tant qu'il existe (RM4300)
		return isset(self::publicDictionary()[$domain]);
	}

	/**
	 * Domaines du dictionnaire llx_c_mmimail_public_domain (actifs), une fois par requête ; vide sans base
	 * ou sans dictionnaire.
	 *
	 * @return array domaine => true
	 */
	public static function publicDictionary()
	{
		static $dict = null;
		if ($dict === null) {
			$dict = array();
			$db = isset($GLOBALS['db']) && is_object($GLOBALS['db']) && method_exists($GLOBALS['db'], 'query') ? $GLOBALS['db'] : null;
			if ($db && method_exists($db, 'DDLListTables')) {
				$t = $db->DDLListTables($db->database_name, $db->prefix().'c_mmimail_public_domain');
				if (is_array($t) && in_array($db->prefix().'c_mmimail_public_domain', $t, true)) {
					$resql = $db->query('SELECT LOWER(code) AS d FROM '.$db->prefix().'c_mmimail_public_domain WHERE active = 1');
					while ($resql && ($o = $db->fetch_object($resql))) {
						$dict[trim($o->d)] = true;
					}
				}
			}
		}

		return $dict;
	}

	/**
	 * Domaines déclarés, normalisés : minuscules, sans « @ », sans schéma ni chemin, dédoublonnés,
	 * domaines grand public écartés.
	 *
	 * @param  string      $raw   Liste brute (virgules, espaces, points-virgules)
	 * @param  string|null $extra Domaines grand public en plus ; null = réglage
	 * @return string[]
	 */
	public static function parseDomains($raw, $extra = null)
	{
		$out = array();
		foreach (preg_split('/[\s,;]+/', strtolower((string) $raw)) as $d) {
			$d = preg_replace('#^[a-z]+://#', '', trim($d));
			$d = ltrim(preg_replace('#[/?].*$#', '', $d), '@.');
			$d = rtrim($d, '.');
			if ($d === '' || strpos($d, '.') === false || !preg_match('/^[a-z0-9.-]+$/', $d)) {
				continue;
			}
			if (self::isPublicDomain($d, $extra) || in_array($d, $out, true)) {
				continue;
			}
			$out[] = $d;
		}

		return $out;
	}

	/**
	 * Valeurs portées par une fiche : emails (dont extrafields « email »), téléphones, domaines.
	 *
	 * @param  string $elementType societe, socpeople, user
	 * @param  object $object      Fiche chargée (objet Dolibarr ou ligne SQL avec les mêmes propriétés)
	 * @return array               array('email' => string[], 'phone' => string[], 'domain' => string[])
	 */
	public static function collectValues($elementType, $object)
	{
		$emails = array();
		$phones = array();
		if (!empty($object->email)) {
			$emails[] = $object->email;
		}
		// Comme mmimail : tout extrafield dont le nom contient « email » et la valeur un « @ ».
		if (!empty($object->array_options) && is_array($object->array_options)) {
			foreach ($object->array_options as $key => $value) {
				if (is_string($value) && strpos($key, 'email') !== false && strpos($value, '@') !== false) {
					foreach (preg_split('/[\s,;]+/', $value) as $one) {
						if (strpos($one, '@') !== false) {
							$emails[] = $one;
						}
					}
				}
			}
		}
		$phoneProps = array(
			'societe' => array('phone', 'phone_mobile', 'fax'),
			'socpeople' => array('phone_pro', 'phone', 'phone_mobile', 'phone_perso'),
			'user' => array('office_phone', 'user_mobile', 'personal_mobile'),
		);
		foreach (isset($phoneProps[$elementType]) ? $phoneProps[$elementType] : array() as $prop) {
			if (!empty($object->$prop)) {
				$phones[] = $object->$prop;
			}
		}
		// Domaines d'un tiers : table llx_mmiexchanges_domain, lue par declaredDomains() (RM4300)
		$domains = array();

		$norm = array('email' => array(), 'phone' => array(), 'domain' => $domains);
		foreach (array('email' => $emails, 'phone' => $phones) as $kind => $values) {
			foreach ($values as $v) {
				$n = MmiExchangeAddress::normalize($kind, $v);
				if ($n !== '' && !in_array($n, $norm[$kind], true)) {
					$norm[$kind][] = $n;
				}
			}
		}

		return $norm;
	}

	/**
	 * Recalcule les rattachements d'une fiche après création ou modification.
	 *
	 * @param  string $elementType societe, socpeople, user
	 * @param  int    $fkElement   Identifiant de la fiche
	 * @param  array  $values      Résultat de collectValues()
	 * @param  int    $fkUser      Utilisateur auteur des liens ajoutés
	 * @return int                 Nombre d'échanges dont les liens ont changé, <0 si erreur
	 */
	public function relinkRecord($elementType, $fkElement, array $values, $fkUser = 0)
	{
		$fkElement = (int) $fkElement;
		if ($fkElement <= 0 || !in_array($elementType, array('societe', 'socpeople', 'user'), true)) {
			return 0;
		}
		$p = $this->db->prefix();
		$addr = new MmiExchangeAddress($this->db);

		// 1. Correspondants CONNUS portant ces valeurs (une valeur jamais vue n'a pas d'échange : rien à faire).
		$wanted = array();
		foreach (array('email', 'phone') as $kind) {
			foreach ($values[$kind] as $v) {
				$id = $addr->fetchIdByValue($kind, $v);
				if ($id > 0 && !$this->isGenericAddress($id)) {
					$wanted[$id] = true;
				}
			}
		}

		// 2. Rattachements correspondant → fiche de source « fiche » : ajout / retrait.
		$current = array();
		$resql = $this->db->query('SELECT fk_address, source FROM '.$p."mmiexchanges_address_link WHERE element_type = '".$this->db->escape($elementType)."' AND fk_element = ".$fkElement);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$current[(int) $o->fk_address] = $o->source;
		}
		foreach ($current as $fkAddress => $source) {
			if ($source === 'fiche' && !isset($wanted[$fkAddress])) {
				$this->stats['address_links_removed']++;
				if (!$this->dryRun) {
					$this->db->query('DELETE FROM '.$p.'mmiexchanges_address_link WHERE fk_address = '.((int) $fkAddress)." AND element_type = '".$this->db->escape($elementType)."' AND fk_element = ".$fkElement." AND source = 'fiche'");
				}
				unset($current[$fkAddress]);
			}
		}
		foreach (array_keys($wanted) as $fkAddress) {
			if (!isset($current[$fkAddress])) {
				$this->stats['address_links_added']++;
				if (!$this->dryRun) {
					$addr->addRecordLink($fkAddress, $elementType, $fkElement, 'fiche');
				}
				$current[$fkAddress] = 'fiche';
			}
		}

		// Un utilisateur n'est pas rattaché aux échanges (comme à l'enregistrement) : on s'arrête là.
		if ($elementType === 'user') {
			return 0;
		}

		// 3. Liens déduits voulus : correspondants de la fiche (toutes sources) → sender / recipient.
		$desired = array();
		if (!empty($current)) {
			$sql = 'SELECT DISTINCT p.fk_exchange, p.role FROM '.$p.'mmiexchanges_participant AS p WHERE p.fk_address IN ('.implode(',', array_map('intval', array_keys($current))).')';
			$resql = $this->db->query($sql);
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$desired[((int) $o->fk_exchange).'|'.($o->role === 'from' ? 'sender' : 'recipient')] = true;
			}
		}
		// … et, pour un tiers, ses domaines déclarés → domain (correspondants sans fiche seulement).
		if ($elementType === 'societe') {
			foreach ($this->declaredDomains($fkElement, $values['domain']) as $domain => $withSub) {
				foreach ($this->exchangesByDomain($domain, $withSub) as $fkExchange) {
					$desired[$fkExchange.'|domain'] = true;
				}
			}
		}

		// 4. Liens déduits existants de la fiche.
		$existing = array();
		$sql = 'SELECT fk_exchange, origin FROM '.$p."mmiexchanges_link WHERE element_type = '".$this->db->escape($elementType)."' AND fk_element = ".$fkElement;
		$sql .= " AND origin IN ('".implode("','", self::DERIVED_ORIGINS)."')";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$existing[((int) $o->fk_exchange).'|'.$o->origin] = true;
		}

		return $this->applyDiff($elementType, $fkElement, $desired, $existing, $fkUser);
	}

	/**
	 * Fiche ou document supprimé : retire ses rattachements de correspondants et TOUS ses liens
	 * d'échanges, quelle que soit leur origine (RM4275 : manuel compris, la cible n'existe plus).
	 * Les échanges eux-mêmes restent.
	 *
	 * @param  string $elementType Type (MmiExchangeTargets::TABLES)
	 * @param  int    $fkElement   Identifiant
	 * @return int                 Nombre d'échanges touchés
	 */
	public function forgetRecord($elementType, $fkElement)
	{
		$fkElement = (int) $fkElement;
		$p = $this->db->prefix();
		$type = "'".$this->db->escape($elementType)."'";
		$touched = array();
		$resql = $this->db->query('SELECT DISTINCT fk_exchange FROM '.$p.'mmiexchanges_link WHERE element_type = '.$type.' AND fk_element = '.$fkElement);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$touched[] = (int) $o->fk_exchange;
		}
		if (!$this->dryRun) {
			$this->db->query('DELETE FROM '.$p.'mmiexchanges_address_link WHERE element_type = '.$type.' AND fk_element = '.$fkElement);
			$this->db->query('DELETE FROM '.$p.'mmiexchanges_link WHERE element_type = '.$type.' AND fk_element = '.$fkElement);
			if (in_array($elementType, array('societe', 'socpeople'), true)) {
				foreach ($touched as $fkExchange) {
					$this->refreshMainThirdparty($fkExchange);
				}
			}
		}
		$this->stats['links_removed'] += count($touched);

		return count($touched);
	}

	/**
	 * Rattrapage (RM4275) : liens d'échanges et rattachements de correspondants vers des fiches ou
	 * documents qui n'existent plus (supprimés avant les triggers, ou en SQL direct). Essai à blanc
	 * avec $this->dryRun.
	 *
	 * @param  int[] $onlyExchanges Limiter aux liens de ces échanges (vide = tous ; les rattachements de
	 *                              correspondants ne sont alors pas traités)
	 * @return array array('links' => n, 'address_links' => n, 'by_type' => type => n, 'exchanges' => n)
	 */
	public function purgeOrphans(array $onlyExchanges = array())
	{
		$only = array_filter(array_map('intval', $onlyExchanges));
		if (!class_exists('MmiExchangeTargets')) {
			require_once __DIR__.'/mmiexchangetargets.class.php';
		}
		$p = $this->db->prefix();
		$out = array('links' => 0, 'address_links' => 0, 'by_type' => array(), 'exchanges' => 0);
		$touched = array();
		foreach (MmiExchangeTargets::TABLES as $type => $table) {
			if (!$this->db->query('SELECT 1 FROM '.$p.$table.' LIMIT 1')) {
				continue;		// module de la cible non installé : on ne sait pas juger
			}
			$cond = " WHERE x.element_type = '".$this->db->escape($type)."' AND t.rowid IS NULL";
			$join = ' LEFT JOIN '.$p.$table.' AS t ON t.rowid = x.fk_element';
			$ids = array();
			$resql = $this->db->query('SELECT x.rowid, x.fk_exchange FROM '.$p.'mmiexchanges_link AS x'.$join.$cond.($only ? ' AND x.fk_exchange IN ('.implode(',', $only).')' : ''));
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$ids[] = (int) $o->rowid;
				$touched[(int) $o->fk_exchange] = $type;
			}
			$aids = array();
			$resql = $only ? false : $this->db->query('SELECT x.rowid FROM '.$p.'mmiexchanges_address_link AS x'.$join.$cond);
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$aids[] = (int) $o->rowid;
			}
			if ($ids || $aids) {
				$out['by_type'][$type] = count($ids) + count($aids);
			}
			$out['links'] += count($ids);
			$out['address_links'] += count($aids);
			if (!$this->dryRun) {
				foreach (array_chunk($ids, 1000) as $chunk) {
					$this->db->query('DELETE FROM '.$p.'mmiexchanges_link WHERE rowid IN ('.implode(',', $chunk).')');
				}
				foreach (array_chunk($aids, 1000) as $chunk) {
					$this->db->query('DELETE FROM '.$p.'mmiexchanges_address_link WHERE rowid IN ('.implode(',', $chunk).')');
				}
			}
		}
		if (!$this->dryRun) {
			foreach ($touched as $fkExchange => $type) {
				if ($type === 'societe' || $type === 'socpeople') {
					$this->refreshMainThirdparty($fkExchange);
				}
			}
		}
		$out['exchanges'] = count($touched);
		$this->stats['links_removed'] += $out['links'];
		$this->stats['address_links_removed'] += $out['address_links'];

		return $out;
	}

	/**
	 * Applique l'écart voulu / existant sur les liens déduits d'une fiche.
	 *
	 * @return int Nombre d'échanges modifiés
	 */
	private function applyDiff($elementType, $fkElement, array $desired, array $existing, $fkUser)
	{
		$p = $this->db->prefix();
		$changed = array();
		$add = array_diff_key($desired, $existing);
		$del = array_diff_key($existing, $desired);
		foreach (array_keys($del) as $key) {
			list($fkExchange, $origin) = explode('|', $key);
			$this->stats['links_removed']++;
			$changed[(int) $fkExchange] = true;
			if (!$this->dryRun) {
				$this->db->query('DELETE FROM '.$p.'mmiexchanges_link WHERE fk_exchange = '.((int) $fkExchange)." AND element_type = '".$this->db->escape($elementType)."' AND fk_element = ".((int) $fkElement)." AND origin = '".$this->db->escape($origin)."'");
			}
		}
		if (!empty($add)) {
			$ids = array();
			foreach (array_keys($add) as $key) {
				$ids[(int) strtok($key, '|')] = true;
			}
			// Date, sens et canal dénormalisés sur le lien (index de lecture des consommateurs).
			$meta = array();
			$resql = $this->db->query('SELECT rowid, date_exchange, direction, channel FROM '.$p.'mmiexchanges_exchange WHERE rowid IN ('.implode(',', array_keys($ids)).')');
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$meta[(int) $o->rowid] = $o;
			}
			foreach (array_keys($add) as $key) {
				list($fkExchange, $origin) = explode('|', $key);
				$fkExchange = (int) $fkExchange;
				if (!isset($meta[$fkExchange])) {
					continue;
				}
				$m = $meta[$fkExchange];
				$this->stats['links_added']++;
				$changed[$fkExchange] = true;
				if (!$this->dryRun) {
					$sql = 'INSERT INTO '.$p.'mmiexchanges_link (fk_exchange, element_type, fk_element, origin, date_exchange, direction, channel, fk_user_creat, date_creation) VALUES (';
					$sql .= $fkExchange.", '".$this->db->escape($elementType)."', ".((int) $fkElement).", '".$this->db->escape($origin)."', ";
					$sql .= "'".$this->db->escape($m->date_exchange)."', '".$this->db->escape($m->direction)."', '".$this->db->escape($m->channel)."', ".((int) $fkUser).", '".$this->db->idate(dol_now())."')";
					$this->db->query($sql); // doublon (course) : refusé par l'index unique, sans effet
				}
			}
		}
		if (!$this->dryRun) {
			foreach (array_keys($changed) as $fkExchange) {
				$this->refreshMainThirdparty($fkExchange);
			}
		}
		$this->stats['exchanges'] += count($changed);

		return count($changed);
	}

	/**
	 * Domaines déclarés d'un tiers : table llx_mmiexchanges_domain (RM4300), plus — tant qu'elle existe,
	 * jusqu'à sa migration par mmimail (RM4072) — la table llx_mmimail_domain, lue sans écrire.
	 *
	 * @param  int      $fkSoc     Tiers
	 * @param  string[] $fromField Domaines en plus (déjà normalisés), avec sous-domaines
	 * @return array               domaine => avec sous-domaines (bool)
	 */
	private function declaredDomains($fkSoc, array $fromField = array())
	{
		$out = array();
		foreach ($fromField as $d) {
			$out[$d] = true;
		}
		$p = $this->db->prefix();
		$sources = array('mmiexchanges_domain');
		if (self::hasMmimailDomains($this->db)) {
			$sources[] = 'mmimail_domain';
		}
		foreach ($sources as $t) {
			$resql = $this->db->query('SELECT domain, with_subdomains FROM '.$p.$t.' WHERE fk_soc = '.((int) $fkSoc).' AND entity IN ('.getEntity('societe').')');
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$d = strtolower(trim((string) $o->domain));
				if ($d !== '' && !self::isPublicDomain($d)) {
					$out[$d] = !empty($o->with_subdomains) || !empty($out[$d]);
				}
			}
		}

		return $out;
	}

	/**
	 * L'extrafield des domaines déclarés existe-t-il ? (module pas encore réinitialisé : non)
	 *
	 * @param  DoliDB $db Database handler
	 * @return bool
	 */
	public static function hasDomainField($db)
	{
		static $has = null;
		if ($has === null) {
			$resql = $db->DDLDescTable($db->prefix().'societe_extrafields', self::DOMAIN_FIELD);
			$has = $resql && $db->num_rows($resql) > 0;
		}

		return $has;
	}

	/**
	 * La table des domaines déclarés de mmimail existe-t-elle ? (testé une fois par processus, sans
	 * requête en erreur : une requête en échec dans le trigger d'une fiche est à éviter)
	 *
	 * @param  DoliDB $db Database handler
	 * @return bool
	 */
	public static function hasMmimailDomains($db)
	{
		static $has = null;
		if ($has === null) {
			$tables = $db->DDLListTables($db->database_name, $db->prefix().'mmimail_domain');
			$has = is_array($tables) && in_array($db->prefix().'mmimail_domain', $tables, true);
		}

		return $has;
	}

	/**
	 * Échanges dont un correspondant email SANS fiche (ni tiers ni contact) est à ce domaine.
	 * Un correspondant qui a déjà une fiche est rattaché par elle : le domaine ne s'y substitue pas.
	 *
	 * @param  string $domain  Domaine
	 * @param  bool   $withSub Sous-domaines compris
	 * @return int[]
	 */
	private function exchangesByDomain($domain, $withSub)
	{
		$p = $this->db->prefix();
		$cond = "a.domain = '".$this->db->escape($domain)."'";
		if ($withSub) {
			$cond = '('.$cond." OR a.domain LIKE '%.".$this->db->escape($domain)."')";
		}
		$sql = 'SELECT DISTINCT pa.fk_exchange FROM '.$p.'mmiexchanges_address AS a';
		$sql .= ' INNER JOIN '.$p.'mmiexchanges_participant AS pa ON pa.fk_address = a.rowid';
		$sql .= " WHERE a.kind = 'email' AND a.is_generic = 0 AND ".$cond;
		$sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$p."mmiexchanges_address_link AS al WHERE al.fk_address = a.rowid AND al.element_type IN ('societe','socpeople'))";
		$out = array();
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = (int) $o->fk_exchange;
		}

		return $out;
	}

	/**
	 * Tiers qui déclare le domaine d'une adresse (extrafield mmiexchanges_domains, ou mmimail_domain s'il
	 * existe). Un domaine déclaré par plusieurs tiers ne désigne personne : 0 (mieux vaut pas de lien
	 * qu'un lien faux, comme mmimail).
	 *
	 * @param  DoliDB $db     Database handler
	 * @param  string $domain Domaine de l'adresse
	 * @return int            Tiers, 0 si aucun ou ambigu
	 */
	public static function thirdpartyForDomain($db, $domain)
	{
		$owners = self::domainOwners($db, $domain);

		return count($owners) === 1 ? (int) $owners[0] : 0;
	}

	/**
	 * Tiers ayant déclaré ce domaine (ou, à défaut, son parent le plus précis) : table
	 * mmiexchanges_domain, et mmimail_domain tant qu'elle existe. Vide si personne, ou domaine grand public.
	 *
	 * @param  DoliDB $db     Base
	 * @param  string $domain Domaine
	 * @return int[]          Identifiants de tiers
	 */
	public static function domainOwners($db, $domain)
	{
		$domain = strtolower(trim((string) $domain));
		if ($domain === '' || self::isPublicDomain($domain)) {
			return array();
		}
		// Un domaine de l'entreprise ne désigne jamais un tiers (RM4272)
		if (!class_exists('MmiExchangeDomain')) {
			require_once __DIR__.'/mmiexchangedomain.class.php';
		}
		if (MmiExchangeDomain::isOwn($domain)) {
			return array();
		}
		// Le domaine et ses parents (mail.exemple.fr → exemple.fr) : une déclaration couvre ses sous-domaines.
		$parts = explode('.', $domain);
		$candidates = array();
		for ($i = 0; $i < count($parts) - 1; $i++) {
			$candidates[] = implode('.', array_slice($parts, $i));
		}
		$found = array();
		$p = $db->prefix();
		foreach ($candidates as $c) {
			$resql = $db->query('SELECT fk_soc, with_subdomains FROM '.$p."mmiexchanges_domain WHERE domain = '".$db->escape($c)."' AND entity IN (".getEntity('societe').')');
			while ($resql && ($o = $db->fetch_object($resql))) {
				if ($c === $domain || !empty($o->with_subdomains)) {
					$found[(int) $o->fk_soc] = true;
				}
			}
			if (self::hasMmimailDomains($db)) {
				$sql = 'SELECT fk_soc, with_subdomains FROM '.$p."mmimail_domain WHERE domain = '".$db->escape($c)."' AND entity IN (".getEntity('societe').')';
				$resql = $db->query($sql);
				while ($resql && ($o = $db->fetch_object($resql))) {
					if ($c === $domain || !empty($o->with_subdomains)) {
						$found[(int) $o->fk_soc] = true;
					}
				}
			}
			if (!empty($found)) {
				break; // la déclaration la plus précise l'emporte
			}
		}

		return array_keys($found);
	}

	/**
	 * @param  int $id Correspondant
	 * @return bool
	 */
	private function isGenericAddress($id)
	{
		$resql = $this->db->query('SELECT is_generic FROM '.$this->db->prefix().'mmiexchanges_address WHERE rowid = '.((int) $id));
		$o = $resql ? $this->db->fetch_object($resql) : null;

		return $o && (int) $o->is_generic;
	}

	/**
	 * Tiers principal dénormalisé de l'échange (même règle que MmiExchange::record()).
	 *
	 * @param  int $id Échange
	 * @return void
	 */
	private function refreshMainThirdparty($id)
	{
		$p = $this->db->prefix();
		$fkSoc = 0;
		$resql = $this->db->query('SELECT fk_element FROM '.$p."mmiexchanges_link WHERE fk_exchange = ".((int) $id)." AND element_type = 'societe' ORDER BY (origin = 'manuel') DESC, (origin = 'provider') DESC, rowid LIMIT 1");
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$fkSoc = (int) $obj->fk_element;
		} else {
			$sql = 'SELECT sp.fk_soc FROM '.$p.'mmiexchanges_link AS l INNER JOIN '.$p.'socpeople AS sp ON sp.rowid = l.fk_element';
			$sql .= " WHERE l.fk_exchange = ".((int) $id)." AND l.element_type = 'socpeople' AND sp.fk_soc > 0 ORDER BY l.rowid LIMIT 1";
			$resql = $this->db->query($sql);
			if ($resql && ($obj = $this->db->fetch_object($resql))) {
				$fkSoc = (int) $obj->fk_soc;
			}
		}
		$this->db->query('UPDATE '.$p.'mmiexchanges_exchange SET fk_soc = '.($fkSoc > 0 ? $fkSoc : 'NULL').' WHERE rowid = '.((int) $id));
	}
}
