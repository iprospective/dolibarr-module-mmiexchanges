<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangeaddress.class.php
 * \ingroup mmiexchanges
 * \brief   Correspondants (adresse email, numéro de téléphone) : normalisation, création,
 *          rattachement aux fiches qui les portent (CDC chapitre 62 § 1, chapitre 63 § 2).
 */

/**
 * Correspondant d'un échange.
 */
class MmiExchangeAddress
{
	const TABLE = 'mmiexchanges_address';
	const TABLE_LINK = 'mmiexchanges_address_link';

	const KIND_EMAIL = 'email';
	const KIND_PHONE = 'phone';

	/**
	 * Indicatif international et préfixe national (0 retiré) par pays.
	 * Le préfixe national est conservé pour l'Italie.
	 */
	const COUNTRY_CODES = array(
		'FR' => array('33', true), 'BE' => array('32', true), 'CH' => array('41', true), 'LU' => array('352', false),
		'DE' => array('49', true), 'ES' => array('34', false), 'IT' => array('39', false), 'GB' => array('44', true),
		'NL' => array('31', true), 'PT' => array('351', false), 'MC' => array('377', false), 'AT' => array('43', true),
		'RE' => array('262', true), 'GP' => array('590', true), 'MQ' => array('596', true), 'GF' => array('594', true),
	);

	/** @var DoliDB */
	public $db;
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
	 * Genre d'une valeur brute : email si elle contient « @ », sinon téléphone.
	 *
	 * @param  string $value Valeur brute
	 * @return string        'email' ou 'phone'
	 */
	public static function guessKind($value)
	{
		return strpos((string) $value, '@') !== false ? self::KIND_EMAIL : self::KIND_PHONE;
	}

	/**
	 * Normalise une adresse email ou un numéro.
	 * Email : « Nom <a@b.fr> » → a@b.fr, en minuscules. Téléphone : format international E.164
	 * (+33612345678), un numéro national prenant l'indicatif du pays par défaut.
	 *
	 * @param  string $kind    'email' ou 'phone'
	 * @param  string $value   Valeur brute
	 * @param  string $country Pays par défaut (code ISO) ; vide = réglage MMIEXCHANGES_DEFAULT_COUNTRY
	 * @return string          Valeur normalisée, '' si inexploitable
	 */
	public static function normalize($kind, $value, $country = '')
	{
		$value = trim((string) $value);
		if ($kind === self::KIND_EMAIL) {
			if (preg_match('/<([^<>]+@[^<>]+)>/', $value, $m)) {
				$value = $m[1];
			}
			$value = strtolower(trim($value, " \t\n\r\0\x0B\"'<>"));
			if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $value)) {
				return '';
			}
			return $value;
		}

		if ($country === '') {
			$country = function_exists('getDolGlobalString') ? getDolGlobalString('MMIEXCHANGES_DEFAULT_COUNTRY', 'FR') : 'FR';
		}
		$country = strtoupper($country);
		// « +33 (0)6 12… » : le (0) national entre parenthèses ne se compose pas depuis l'étranger.
		$value = str_replace(array('(0)', '( 0 )'), '', $value);
		$international = (strpos(ltrim($value), '+') === 0);
		$digits = preg_replace('/\D+/', '', $value);
		if ($digits === '') {
			return '';
		}
		if ($international) {
			$e164 = $digits;
		} elseif (strpos($digits, '00') === 0) {
			$e164 = substr($digits, 2);
		} else {
			if (!isset(self::COUNTRY_CODES[$country])) {
				return '';
			}
			list($cc, $dropTrunk) = self::COUNTRY_CODES[$country];
			$national = $digits;
			if ($dropTrunk && strpos($national, '0') === 0) {
				$national = substr($national, 1);
			}
			$e164 = $cc.$national;
		}
		// E.164 : 8 à 15 chiffres indicatif compris.
		if (strlen($e164) < 8 || strlen($e164) > 15) {
			return '';
		}

		return '+'.$e164;
	}

	/**
	 * Formes nationales d'un numéro E.164, pour le retrouver dans les fiches saisies à la main.
	 *
	 * @param  string $e164 Numéro +33612345678
	 * @return string[]     Formes sans séparateurs : +33612345678, 0033612345678, 0612345678
	 */
	public static function phoneVariants($e164)
	{
		$digits = ltrim($e164, '+');
		$variants = array('+'.$digits, '00'.$digits);
		foreach (self::COUNTRY_CODES as $code) {
			list($cc, $dropTrunk) = $code;
			if (strpos($digits, $cc) === 0) {
				$national = substr($digits, strlen($cc));
				$variants[] = ($dropTrunk ? '0' : '').$national;
				break;
			}
		}

		return array_values(array_unique($variants));
	}

	/**
	 * Adresse générique (réglage MMIEXCHANGES_GENERIC_ADDRESSES, joker *) : jamais rattachée à un tiers.
	 *
	 * @param  string $email    Adresse normalisée
	 * @param  string $patterns Motifs séparés par des virgules ; null = réglage
	 * @return bool
	 */
	public static function isGeneric($email, $patterns = null)
	{
		if ($patterns === null) {
			$patterns = function_exists('getDolGlobalString') ? getDolGlobalString('MMIEXCHANGES_GENERIC_ADDRESSES') : '';
		}
		foreach (array_filter(array_map('trim', explode(',', strtolower((string) $patterns)))) as $pattern) {
			$regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/';
			if (preg_match($regex, $email)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Trouve ou crée un correspondant, et le rattache aux tiers, contacts et utilisateurs qui
	 * portent cette adresse ou ce numéro (à la création seulement, ou si $relink).
	 *
	 * @param  string $kind        'email' ou 'phone'
	 * @param  string $value       Valeur brute
	 * @param  string $displayName Nom affiché (email), facultatif
	 * @param  bool   $relink      Refaire le rattachement aux fiches d'un correspondant existant
	 * @return int                 id du correspondant, 0 si valeur inexploitable, <0 si erreur
	 */
	public function resolve($kind, $value, $displayName = '', $relink = false)
	{
		$norm = self::normalize($kind, $value);
		if ($norm === '') {
			return 0;
		}
		$id = $this->fetchIdByValue($kind, $norm);
		$created = false;
		if ($id === 0) {
			$generic = ($kind === self::KIND_EMAIL && self::isGeneric($norm)) ? 1 : 0;
			$domain = ($kind === self::KIND_EMAIL) ? substr($norm, strpos($norm, '@') + 1) : null;
			$sql = 'INSERT INTO '.$this->db->prefix().self::TABLE.' (kind, value, domain, display_name_last, is_generic, date_creation)';
			$sql .= " VALUES ('".$this->db->escape($kind)."', '".$this->db->escape($norm)."', ";
			$sql .= ($domain !== null ? "'".$this->db->escape($domain)."'" : 'NULL').', ';
			$sql .= ($displayName !== '' ? "'".$this->db->escape(dol_trunc($displayName, 190, 'right', 'UTF-8', 1))."'" : 'NULL').', ';
			$sql .= $generic.", '".$this->db->idate(dol_now())."')";
			if ($this->db->query($sql)) {
				$id = (int) $this->db->last_insert_id($this->db->prefix().self::TABLE);
				$created = true;
			} else {
				// Créé entre-temps par un autre processus (index unique) : on le relit.
				$id = $this->fetchIdByValue($kind, $norm);
				if ($id === 0) {
					$this->error = $this->db->lasterror();
					return -1;
				}
			}
		} elseif ($displayName !== '') {
			$this->db->query('UPDATE '.$this->db->prefix().self::TABLE." SET display_name_last = '".$this->db->escape(dol_trunc($displayName, 190, 'right', 'UTF-8', 1))."' WHERE rowid = ".((int) $id));
		}
		if ($created || $relink) {
			$this->linkToRecords($id, $kind, $norm);
		}

		return $id;
	}

	/**
	 * @param  string $kind  Genre
	 * @param  string $value Valeur normalisée
	 * @return int           id, 0 si absent
	 */
	public function fetchIdByValue($kind, $value)
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().self::TABLE." WHERE kind = '".$this->db->escape($kind)."' AND value = '".$this->db->escape($value)."'";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return (int) $obj->rowid;
		}

		return 0;
	}

	/**
	 * Rattache un correspondant aux fiches qui le portent (lecture seule des tables natives).
	 *
	 * @param  int    $id    Correspondant
	 * @param  string $kind  Genre
	 * @param  string $value Valeur normalisée
	 * @return int           Nombre de rattachements ajoutés
	 */
	public function linkToRecords($id, $kind, $value)
	{
		$sqlGeneric = 'SELECT is_generic FROM '.$this->db->prefix().self::TABLE.' WHERE rowid = '.((int) $id);
		$resql = $this->db->query($sqlGeneric);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if ($obj && (int) $obj->is_generic) {
			return 0;
		}

		$queries = array();
		if ($kind === self::KIND_EMAIL) {
			$v = "'".$this->db->escape($value)."'";
			$queries['societe'] = 'SELECT rowid FROM '.$this->db->prefix().'societe WHERE LOWER(email) = '.$v.' AND entity IN ('.getEntity('societe').')';
			$queries['socpeople'] = 'SELECT rowid FROM '.$this->db->prefix().'socpeople WHERE LOWER(email) = '.$v.' AND entity IN ('.getEntity('contact').')';
			$queries['user'] = 'SELECT rowid FROM '.$this->db->prefix().'user WHERE LOWER(email) = '.$v.' AND entity IN ('.getEntity('user').')';
		} else {
			$in = array();
			foreach (self::phoneVariants($value) as $variant) {
				$in[] = "'".$this->db->escape($variant)."'";
			}
			$in = implode(',', $in);
			$clean = function ($col) {
				return "REPLACE(REPLACE(REPLACE(REPLACE(".$col.", ' ', ''), '.', ''), '-', ''), '/', '')";
			};
			$queries['societe'] = 'SELECT rowid FROM '.$this->db->prefix().'societe WHERE ('.$clean('phone').' IN ('.$in.') OR '.$clean('fax').' IN ('.$in.')) AND entity IN ('.getEntity('societe').')';
			$queries['socpeople'] = 'SELECT rowid FROM '.$this->db->prefix().'socpeople WHERE ('.$clean('phone').' IN ('.$in.') OR '.$clean('phone_mobile').' IN ('.$in.') OR '.$clean('phone_perso').' IN ('.$in.')) AND entity IN ('.getEntity('contact').')';
			$queries['user'] = 'SELECT rowid FROM '.$this->db->prefix().'user WHERE ('.$clean('office_phone').' IN ('.$in.') OR '.$clean('user_mobile').' IN ('.$in.')) AND entity IN ('.getEntity('user').')';
		}

		$added = 0;
		foreach ($queries as $elementType => $sql) {
			$resql = $this->db->query($sql);
			if (!$resql) {
				continue;
			}
			while ($row = $this->db->fetch_object($resql)) {
				$added += $this->addRecordLink($id, $elementType, (int) $row->rowid, 'fiche');
			}
		}

		return $added;
	}

	/**
	 * @param  int    $id          Correspondant
	 * @param  string $elementType societe, socpeople, user
	 * @param  int    $fkElement   id de la fiche
	 * @param  string $source      fiche, manual, learned
	 * @return int                 1 si ajouté, 0 si déjà présent
	 */
	public function addRecordLink($id, $elementType, $fkElement, $source = 'fiche')
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().self::TABLE_LINK.' WHERE fk_address = '.((int) $id)." AND element_type = '".$this->db->escape($elementType)."' AND fk_element = ".((int) $fkElement);
		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql)) {
			return 0;
		}
		$sql = 'INSERT INTO '.$this->db->prefix().self::TABLE_LINK.' (fk_address, element_type, fk_element, source, date_creation)';
		$sql .= ' VALUES ('.((int) $id).", '".$this->db->escape($elementType)."', ".((int) $fkElement).", '".$this->db->escape($source)."', '".$this->db->idate(dol_now())."')";

		return $this->db->query($sql) ? 1 : 0;
	}

	/**
	 * Fiches rattachées à un correspondant.
	 *
	 * @param  int $id Correspondant
	 * @return array   Liste de array('element_type' => …, 'fk_element' => …)
	 */
	public function fetchRecordLinks($id)
	{
		$out = array();
		$sql = 'SELECT element_type, fk_element FROM '.$this->db->prefix().self::TABLE_LINK.' WHERE fk_address = '.((int) $id).' ORDER BY rowid';
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$out[] = array('element_type' => $obj->element_type, 'fk_element' => (int) $obj->fk_element);
		}

		return $out;
	}
}
