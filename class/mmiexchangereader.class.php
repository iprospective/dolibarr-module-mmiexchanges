<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangereader.class.php
 * \ingroup mmiexchanges
 * \brief   Lectures prêtes pour les consommateurs (CRM, onglet, reporting) — CDC chapitre 63 § 4-5, RM4074.
 *
 * Toutes les lectures passent par l'index de lecture des liens
 * `mmiexchanges_link (element_type, fk_element, date_exchange)` et sont bornées.
 *
 * DROITS (D081)
 *  - `mmiexchanges->readall` : tout, y compris les échanges privés ;
 *  - `mmiexchanges->read`    : les échanges des fiches que l'utilisateur peut voir
 *    (droits natifs de l'objet, restriction commerciale des tiers, projets privés) ;
 *    les échanges privés (`is_private`) sont masqués, sauf si le fournisseur les autorise ;
 *  - sans l'un ni l'autre : rien.
 *
 * AUTORISATION FOURNISSEUR DES ÉCHANGES PRIVÉS (point d'extension)
 *  Hook `canReadExchanges`, contexte `mmiexchangesreader`. Paramètres :
 *    'user'      => User
 *    'exchanges' => array(id => array('provider' => …, 'ext_ref' => …)) : les échanges privés à juger
 *  Le module fournisseur place dans `$this->results['allowed']` la liste des ids qu'il autorise
 *  (ex. mmimail : l'utilisateur a accès à la boîte). Un échange non autorisé reste masqué.
 */
class MmiExchangeReader
{
	/** Contexte de hook de l'autorisation des échanges privés */
	const HOOK_CONTEXT = 'mmiexchangesreader';
	/** Plafond de toute liste lue */
	const MAX_LIMIT = 500;

	/**
	 * Objets rattachables lus avec contrôle de droits : table, champ tiers, droit natif de lecture.
	 * Un type absent de la liste n'est lisible qu'avec `readall`.
	 */
	const OBJECTS = array(
		'societe'   => array('table' => 'societe', 'soc' => 'rowid', 'right' => array('societe', 'lire')),
		'socpeople' => array('table' => 'socpeople', 'soc' => 'fk_soc', 'right' => array('societe', 'contact', 'lire')),
		'projet'    => array('table' => 'projet', 'soc' => 'fk_soc', 'right' => array('projet', 'lire')),
		'propal'    => array('table' => 'propal', 'soc' => 'fk_soc', 'right' => array('propal', 'lire')),
		'commande'  => array('table' => 'commande', 'soc' => 'fk_soc', 'right' => array('commande', 'lire')),
		'facture'   => array('table' => 'facture', 'soc' => 'fk_soc', 'right' => array('facture', 'lire')),
	);

	/** @var DoliDB */
	public $db;
	/** @var User */
	public $user;
	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db   Database handler
	 * @param User   $user Utilisateur dont les droits s'appliquent
	 */
	public function __construct($db, $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	// ── Lectures ─────────────────────────────────────────────────────────────

	/**
	 * Échanges d'une fiche, du plus récent au plus ancien. Un tiers inclut ses contacts.
	 *
	 * @param string $elementType 'societe', 'socpeople', 'projet', 'propal', 'commande', 'facture'…
	 * @param int    $fkElement   Id de la fiche
	 * @param array  $filters     'channel', 'direction', 'category' (valeur ou liste), 'date_from', 'date_to' (timestamps)
	 * @param int    $limit       Nombre maximal (≤ MAX_LIMIT)
	 * @param int    $offset      Décalage
	 * @return array              Liste de lignes (id, channel, direction, date_exchange, subject, excerpt, status,
	 *                            category, provider, fk_user, fk_soc, is_private, has_attachments)
	 */
	public function listFor($elementType, $fkElement, $filters = array(), $limit = 50, $offset = 0)
	{
		$fkElement = (int) $fkElement;
		if (!$this->allowedIds($elementType, array($fkElement))) {
			return array();
		}
		$limit = static::clampLimit($limit);
		$offset = max(0, (int) $offset);
		$readAll = $this->canReadAll();

		$sql = 'SELECT e.rowid, e.channel, e.direction, e.date_exchange, e.subject, e.excerpt, e.status, e.category,';
		$sql .= ' e.provider, e.ext_ref, e.fk_user, e.fk_soc, e.is_private, e.has_attachments';
		$sql .= ' FROM '.$this->db->prefix().'mmiexchanges_exchange AS e';
		$sql .= ' WHERE e.rowid IN ('.$this->linkSubquery($elementType, $fkElement, $filters).')';
		$sql .= ' AND e.entity = '.((int) $this->entity());
		$sql .= static::exchangeFilterSql($this->db, $filters, 'e');
		if (!$readAll && !$this->hasPrivateHook()) {
			$sql .= ' AND e.is_private = 0';
		}
		$sql .= ' ORDER BY e.date_exchange DESC, e.rowid DESC';
		$sql .= $this->db->plimit($limit, $offset);

		$rows = array();
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return array();
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[(int) $obj->rowid] = array(
				'id' => (int) $obj->rowid,
				'channel' => $obj->channel,
				'direction' => $obj->direction,
				'date_exchange' => $this->db->jdate($obj->date_exchange),
				'subject' => $obj->subject,
				'excerpt' => $obj->excerpt,
				'status' => $obj->status,
				'category' => $obj->category,
				'provider' => $obj->provider,
				'ext_ref' => $obj->ext_ref,
				'fk_user' => (int) $obj->fk_user,
				'fk_soc' => (int) $obj->fk_soc,
				'is_private' => (int) $obj->is_private,
				'has_attachments' => (int) $obj->has_attachments,
			);
		}

		return array_values($this->filterPrivate($rows));
	}

	/**
	 * Dernier échange (date, sens, canal) pour une liste de fiches, en une requête — pour les cartes du kanban.
	 *
	 * @param string      $elementType Type de fiche
	 * @param int[]       $ids         Ids des fiches
	 * @param string|null $direction   'in' / 'out' / null (tous)
	 * @return array                   fk_element => array('fk_exchange', 'date_exchange', 'direction', 'channel') ;
	 *                                 une fiche sans échange (ou non visible) est absente
	 */
	public function lastFor($elementType, $ids, $direction = null)
	{
		$ids = $this->allowedIds($elementType, $ids);
		if (!$ids) {
			return array();
		}
		$readAll = $this->canReadAll();
		$hook = $this->hasPrivateHook();
		$where = "l.element_type = '".$this->db->escape($elementType)."' AND l.fk_element IN (".implode(',', $ids).')';
		if (in_array($direction, array('in', 'out'), true)) {
			$where .= " AND l.direction = '".$direction."'";
		}
		$join = '';
		if (!$readAll) {
			// Le plus récent parmi les échanges visibles : les privés sont écartés dès la recherche.
			$join = ' INNER JOIN '.$this->db->prefix().'mmiexchanges_exchange AS e ON e.rowid = l.fk_exchange';
			$where .= $hook ? '' : ' AND e.is_private = 0';
		}

		// Une requête par fiche, servie par l'index (element_type, fk_element, date_exchange) et bornée :
		// une seule requête triée sur toutes les fiches lisait tous leurs liens (21 000 pour un gros
		// client) et sa limite globale faisait disparaître les fiches suivantes (RM4074, mesuré sur
		// 96 000 échanges repris). Sans droit « tout voir », on lit quelques lignes de plus pour
		// sauter les échanges privés refusés.
		$per = ($readAll || !$hook) ? 1 : 20;
		$candidates = array();
		foreach ($ids as $id) {
			$sql = 'SELECT l.fk_element, l.fk_exchange, l.date_exchange, l.direction, l.channel'.($readAll ? '' : ', e.is_private, e.provider, e.ext_ref');
			$sql .= ' FROM '.$this->db->prefix().'mmiexchanges_link AS l'.$join;
			$sql .= ' WHERE '.str_replace('l.fk_element IN ('.implode(',', $ids).')', 'l.fk_element = '.((int) $id), $where);
			$sql .= ' ORDER BY l.date_exchange DESC, l.fk_exchange DESC';
			$sql .= $this->db->plimit($per);
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				return array();
			}
			while ($obj = $this->db->fetch_object($resql)) {
				$candidates[] = $obj;
			}
		}
		$allowedPrivate = array();
		if (!$readAll && $hook) {
			$priv = array();
			foreach ($candidates as $obj) {
				if ((int) $obj->is_private) {
					$priv[(int) $obj->fk_exchange] = array('provider' => $obj->provider, 'ext_ref' => $obj->ext_ref);
				}
			}
			$allowedPrivate = array_flip($this->allowedPrivate($priv));
		}
		$out = array();
		foreach ($candidates as $obj) {
			$fk = (int) $obj->fk_element;
			if (isset($out[$fk])) {
				continue;
			}
			if (!$readAll && (int) ($obj->is_private ?? 0) && !isset($allowedPrivate[(int) $obj->fk_exchange])) {
				continue;
			}
			$out[$fk] = array(
				'fk_exchange' => (int) $obj->fk_exchange,
				'date_exchange' => $this->db->jdate($obj->date_exchange),
				'direction' => $obj->direction,
				'channel' => $obj->channel,
			);
		}

		return $out;
	}

	/**
	 * Y a-t-il un échange (visible) sur la fiche depuis la date donnée ? Un tiers inclut ses contacts.
	 *
	 * @param string      $elementType Type de fiche
	 * @param int         $fkElement   Id de la fiche
	 * @param int         $date        Timestamp : échanges strictement postérieurs
	 * @param string|null $direction   'in' / 'out' / null
	 * @param array       $filters     Filtres complémentaires ('channel', 'category'…), comme listFor()
	 * @return bool
	 */
	public function existsSince($elementType, $fkElement, $date, $direction = null, $filters = array())
	{
		if ($direction !== null) {
			$filters['direction'] = $direction;
		}
		$filters['date_after'] = (int) $date;
		$rows = $this->listFor($elementType, $fkElement, $filters, 1);
		if ($rows) {
			return true;
		}
		// Les privés masqués peuvent avoir caché un échange visible : on refait la lecture sans limite stricte.
		return $this->hasPrivateHook() && (bool) $this->listFor($elementType, $fkElement, $filters, 20);
	}

	/**
	 * Nombre d'échanges (visibles) par fiche, en une requête.
	 *
	 * @param string      $elementType Type de fiche
	 * @param int[]       $ids         Ids des fiches
	 * @param string|null $channel     Canal ('call', 'email'…) ou null
	 * @param int|null    $since       Timestamp : à partir de cette date, ou null
	 * @return array                   fk_element => nombre (fiches sans échange absentes)
	 */
	public function countFor($elementType, $ids, $channel = null, $since = null)
	{
		$ids = $this->allowedIds($elementType, $ids);
		if (!$ids) {
			return array();
		}
		$readAll = $this->canReadAll();
		$sql = 'SELECT l.fk_element, COUNT(DISTINCT l.fk_exchange) AS n';
		$sql .= ' FROM '.$this->db->prefix().'mmiexchanges_link AS l';
		if (!$readAll) {
			$sql .= ' INNER JOIN '.$this->db->prefix().'mmiexchanges_exchange AS e ON e.rowid = l.fk_exchange';
		}
		$sql .= " WHERE l.element_type = '".$this->db->escape($elementType)."' AND l.fk_element IN (".implode(',', $ids).')';
		if ($channel !== null && $channel !== '') {
			$sql .= " AND l.channel = '".$this->db->escape($channel)."'";
		}
		if ($since !== null) {
			$sql .= " AND l.date_exchange >= '".$this->db->idate((int) $since)."'";
		}
		if (!$readAll) {
			// Compte : les privés ne sont comptés qu'avec readall (pas d'arbitrage fournisseur au volume).
			$sql .= ' AND e.is_private = 0';
		}
		$sql .= ' GROUP BY l.fk_element';

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return array();
		}
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[(int) $obj->fk_element] = (int) $obj->n;
		}

		return $out;
	}

	// ── Droits ───────────────────────────────────────────────────────────────

	/**
	 * L'utilisateur voit-il tous les échanges ?
	 *
	 * @return bool
	 */
	public function canReadAll()
	{
		return !empty($this->user->admin) || $this->user->hasRight('mmiexchanges', 'readall');
	}

	/**
	 * Parmi des ids de fiches, ceux dont l'utilisateur peut lire les échanges.
	 *
	 * @param string $elementType Type de fiche
	 * @param array  $ids         Ids
	 * @return int[]
	 */
	public function allowedIds($elementType, $ids)
	{
		$ids = static::normalizeIds($ids);
		if (!$ids) {
			return array();
		}
		if ($this->canReadAll()) {
			return $ids;
		}
		if (!$this->user->hasRight('mmiexchanges', 'read') || !isset(static::OBJECTS[$elementType])) {
			return array();
		}
		$def = static::OBJECTS[$elementType];
		$right = $def['right'];
		if (count($right) === 3 ? !$this->user->hasRight($right[0], $right[1], $right[2]) : !$this->user->hasRight($right[0], $right[1])) {
			return array();
		}

		$p = $this->db->prefix();
		$sql = 'SELECT t.rowid FROM '.$p.$def['table'].' AS t WHERE t.rowid IN ('.implode(',', $ids).')';
		// Restriction commerciale : sans « voir tous les tiers », seulement les tiers dont on est commercial.
		if (!$this->user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND (t.'.$def['soc'].' IN (SELECT sc.fk_soc FROM '.$p.'societe_commerciaux AS sc WHERE sc.fk_user = '.((int) $this->user->id).')';
			// Pièces sans tiers (projet interne…) : visibles si le reste des droits le permet.
			$sql .= $elementType === 'societe' ? ')' : ' OR t.'.$def['soc'].' IS NULL OR t.'.$def['soc'].' = 0)';
		}
		// Projets : sans « voir tous les projets », les projets publics et ceux dont on est contact interne.
		if ($elementType === 'projet' && !$this->user->hasRight('projet', 'all', 'lire')) {
			$sql .= ' AND (t.public = 1 OR t.rowid IN (SELECT ec.element_id FROM '.$p.'element_contact AS ec';
			$sql .= ' INNER JOIN '.$p."c_type_contact AS tc ON tc.rowid = ec.fk_c_type_contact AND tc.element = 'project' AND tc.source = 'internal'";
			$sql .= ' WHERE ec.fk_socpeople = '.((int) $this->user->id).'))';
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return array();
		}
		$out = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = (int) $obj->rowid;
		}

		return $out;
	}

	// ── Outils ───────────────────────────────────────────────────────────────

	/**
	 * Ids entiers positifs, uniques, bornés à MAX_LIMIT × 20.
	 *
	 * @param mixed $ids Liste ou valeur
	 * @return int[]
	 */
	public static function normalizeIds($ids)
	{
		$out = array();
		foreach ((array) $ids as $id) {
			$id = (int) $id;
			if ($id > 0) {
				$out[$id] = $id;
			}
		}

		return array_slice(array_values($out), 0, static::MAX_LIMIT * 20);
	}

	/**
	 * Limite bornée entre 1 et MAX_LIMIT.
	 *
	 * @param int $limit Limite demandée
	 * @return int
	 */
	public static function clampLimit($limit)
	{
		$limit = (int) $limit;

		return $limit < 1 ? 50 : min($limit, static::MAX_LIMIT);
	}

	/**
	 * Filtres SQL sur la table des échanges (canal, sens, catégorie, période).
	 *
	 * @param DoliDB $db      Database handler (escape, idate)
	 * @param array  $filters 'channel', 'direction', 'category' (valeur ou liste), 'date_from', 'date_to', 'date_after'
	 * @param string $alias   Alias de la table des échanges
	 * @return string         Fragment SQL commençant par « AND », ou ''
	 */
	public static function exchangeFilterSql($db, $filters, $alias = 'e')
	{
		$sql = '';
		foreach (array('channel', 'direction', 'category') as $field) {
			if (!isset($filters[$field]) || $filters[$field] === '' || $filters[$field] === array()) {
				continue;
			}
			$values = array();
			foreach ((array) $filters[$field] as $v) {
				$values[] = "'".$db->escape((string) $v)."'";
			}
			$sql .= ' AND '.$alias.'.'.$field.' IN ('.implode(',', $values).')';
		}
		if (!empty($filters['date_from'])) {
			$sql .= ' AND '.$alias.".date_exchange >= '".$db->idate((int) $filters['date_from'])."'";
		}
		if (!empty($filters['date_to'])) {
			$sql .= ' AND '.$alias.".date_exchange <= '".$db->idate((int) $filters['date_to'])."'";
		}
		if (isset($filters['date_after'])) {
			$sql .= ' AND '.$alias.".date_exchange > '".$db->idate((int) $filters['date_after'])."'";
		}

		return $sql;
	}

	/**
	 * Sous-requête des ids d'échanges liés à une fiche (un tiers inclut ses contacts), par l'index de lecture.
	 *
	 * @param string $elementType Type de fiche
	 * @param int    $fkElement   Id
	 * @param array  $filters     Filtres (période et sens appliqués dès l'index)
	 * @return string
	 */
	protected function linkSubquery($elementType, $fkElement, $filters)
	{
		$p = $this->db->prefix();
		$cond = "(l.element_type = '".$this->db->escape($elementType)."' AND l.fk_element = ".((int) $fkElement).')';
		if ($elementType === 'societe') {
			$contacts = $this->allowedIds('socpeople', $this->contactIds((int) $fkElement));
			if ($contacts) {
				$cond = '('.$cond." OR (l.element_type = 'socpeople' AND l.fk_element IN (".implode(',', $contacts).')))';
			}
		}
		$sql = 'SELECT l.fk_exchange FROM '.$p.'mmiexchanges_link AS l WHERE '.$cond;
		$sql .= static::exchangeFilterSql($this->db, array_intersect_key($filters, array_flip(array('direction', 'channel', 'date_from', 'date_to', 'date_after'))), 'l');

		return $sql;
	}

	/**
	 * Contacts d'un tiers.
	 *
	 * @param int $socId Tiers
	 * @return int[]
	 */
	protected function contactIds($socId)
	{
		$out = array();
		$resql = $this->db->query('SELECT rowid FROM '.$this->db->prefix().'socpeople WHERE fk_soc = '.((int) $socId).' LIMIT '.(static::MAX_LIMIT * 2));
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$out[] = (int) $obj->rowid;
		}

		return $out;
	}

	/**
	 * Entité courante.
	 *
	 * @return int
	 */
	protected function entity()
	{
		global $conf;

		return !empty($conf->entity) ? (int) $conf->entity : 1;
	}

	/**
	 * Un module fournisseur arbitre-t-il les échanges privés (hook canReadExchanges) ?
	 *
	 * @return bool
	 */
	protected function hasPrivateHook()
	{
		global $hookmanager;

		if ($this->canReadAll() || !is_object($hookmanager)) {
			return false;
		}
		$hookmanager->initHooks(array(static::HOOK_CONTEXT));

		return !empty($hookmanager->hooks[static::HOOK_CONTEXT]);
	}

	/**
	 * Garde les échanges privés autorisés par leur fournisseur (sans readall).
	 *
	 * @param array $rows id => ligne (avec is_private, provider, ext_ref)
	 * @return array
	 */
	protected function filterPrivate($rows)
	{
		if ($this->canReadAll()) {
			return $rows;
		}
		$priv = array();
		foreach ($rows as $id => $r) {
			if (!empty($r['is_private'])) {
				$priv[$id] = array('provider' => $r['provider'], 'ext_ref' => $r['ext_ref']);
			}
		}
		if (!$priv) {
			return $rows;
		}
		$allowed = array_flip($this->allowedPrivate($priv));
		foreach (array_keys($priv) as $id) {
			if (!isset($allowed[$id])) {
				unset($rows[$id]);
			}
		}

		return $rows;
	}

	/**
	 * Ids d'échanges privés que les fournisseurs autorisent (hook canReadExchanges).
	 *
	 * @param array $priv id => array('provider', 'ext_ref')
	 * @return int[]
	 */
	protected function allowedPrivate($priv)
	{
		global $hookmanager;

		if (!$priv || !$this->hasPrivateHook()) {
			return array();
		}
		$parameters = array('user' => $this->user, 'exchanges' => $priv);
		$action = '';
		$dummy = null;
		$hookmanager->executeHooks('canReadExchanges', $parameters, $dummy, $action);
		$allowed = array();
		foreach ((array) ($hookmanager->resArray['allowed'] ?? array()) as $id) {
			if (isset($priv[(int) $id])) {
				$allowed[] = (int) $id;
			}
		}

		return $allowed;
	}
}
