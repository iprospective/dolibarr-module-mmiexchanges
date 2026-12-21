<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangesmmimailmigration.class.php
 * \ingroup mmiexchanges
 * \brief   Migration des données de mmimail vers les tables communes (RM4243, partie données de RM4072).
 *
 * Partage des rôles (décision du 2026-12-17) : mmiexchanges migre les DONNÉES ; le code de mmimail
 * (collecte, rattachement, règles, liste, webmail) est basculé par le lot mmimail, qui supprimera ensuite
 * les anciennes tables et colonnes. Ici, rien n'est supprimé dans mmimail :
 *
 *  - chaque mmimail_message devient un échange par MmiExchange::record() (API 1.0) : ext_ref = message_id,
 *    provider « mmimail », sens, date, sujet, corps (mmimail_body), participants (expéditeur +
 *    mmimail_recipient), fil (thread_key), liens (mmimail_message_link, matched_by reporté tel quel en
 *    origine), fk_actioncomm, pièces jointes ; un échange déjà connu (même Message-ID, ex. envoi capturé
 *    par RM4071 ou reprise d'agenda RM4073) est complété, jamais dupliqué ;
 *  - rattachements manuels d'adresses (mmimail_address_link de source autre que « fiche ») recopiés ;
 *  - correspondance message -> échange dans llx_mmiexchanges_migration_map (source « mmimail ») ;
 *  - colonne fk_exchange AJOUTÉE (si absente) et remplie dans mmimail_location, mmimail_attachment et
 *    mmimail_rule_log, à côté de fk_message, qui reste. POINT DE COORDINATION : ces ALTER touchent le schéma
 *    de mmimail ; le lot mmimail doit les reprendre dans ses fichiers SQL (ou les tolérer) ;
 *  - échanges privés : un message présent dans une boîte (mmimail_location) est marqué is_private : il ne se
 *    lit qu'avec readall ou si mmimail l'autorise par le hook canReadExchanges (droits de boîte) ;
 *  - sans événement EXCHANGE_* (historique), sauf demande.
 *
 * Retour arrière : rollback() supprime les échanges CRÉÉS par la migration (correspondance created = 1),
 * leurs corps, participants et liens, remet fk_exchange à NULL dans mmimail et vide la correspondance. Les
 * échanges seulement complétés restent (ils existaient avant), de même que les correspondants créés.
 */

if (!class_exists('MmiExchange')) {
	dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
}

/**
 * Migration mmimail -> mmiexchanges.
 */
if (!class_exists('MmiExchangeTargets')) {
	require_once __DIR__.'/mmiexchangetargets.class.php';
}

class MmiExchangesMmimailMigration
{
	const SOURCE = 'mmimail';
	/** Tables de mmimail qui gagnent fk_exchange, à côté de fk_message */
	const DETAIL_TABLES = array('mmimail_location', 'mmimail_attachment', 'mmimail_rule_log');

	/** @var DoliDB */
	public $db;
	/** @var bool Simulation : rien n'est écrit */
	public $dryRun = true;
	/** @var bool Déclencher les événements EXCHANGE_* */
	public $withTriggers = false;
	/** @var int Taille des lots */
	public $batch = 200;
	/** @var string 'location' : privé si le message est dans une boîte ; 'none' : jamais privé */
	public $privateMode = 'location';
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
	 * Préfixe des tables.
	 *
	 * @return string
	 */
	protected function p()
	{
		return $this->db->prefix();
	}

	/**
	 * La table existe-t-elle ?
	 *
	 * @param  string $table Nom sans préfixe
	 * @return bool
	 */
	public function tableExists($table)
	{
		$r = $this->db->query("SHOW TABLES LIKE '".$this->db->escape($this->p().$table)."'");
		return $r && $this->db->num_rows($r) > 0;
	}

	/**
	 * La colonne existe-t-elle ?
	 *
	 * @param  string $table  Nom sans préfixe
	 * @param  string $column Colonne
	 * @return bool
	 */
	public function columnExists($table, $column)
	{
		$r = $this->db->query('SHOW COLUMNS FROM '.$this->p().$table." LIKE '".$this->db->escape($column)."'");
		return $r && $this->db->num_rows($r) > 0;
	}

	/**
	 * Prépare le schéma : table de correspondance (si le module n'a pas été réinitialisé) et colonnes
	 * fk_exchange dans les tables de détail de mmimail. Idempotent.
	 *
	 * @return string[] Actions faites (ou à faire en simulation)
	 */
	public function ensureSchema()
	{
		$done = array();
		if (!$this->tableExists('mmiexchanges_migration_map')) {
			$done[] = 'création de llx_mmiexchanges_migration_map';
			if (!$this->dryRun) {
				$this->db->query('CREATE TABLE '.$this->p().'mmiexchanges_migration_map (rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL, source varchar(32) NOT NULL, fk_source integer NOT NULL, fk_exchange integer NOT NULL, created smallint DEFAULT 0 NOT NULL, date_creation datetime NOT NULL) ENGINE=innodb');
				$this->db->query('ALTER TABLE '.$this->p().'mmiexchanges_migration_map ADD UNIQUE INDEX uk_mmiexchanges_migration_map (source, fk_source)');
				$this->db->query('ALTER TABLE '.$this->p().'mmiexchanges_migration_map ADD INDEX idx_mmiexchanges_migration_map_exch (fk_exchange)');
			}
		}
		foreach (self::DETAIL_TABLES as $t) {
			if ($this->tableExists($t) && !$this->columnExists($t, 'fk_exchange')) {
				$done[] = 'ajout de fk_exchange dans llx_'.$t;
				if (!$this->dryRun) {
					$this->db->query('ALTER TABLE '.$this->p().$t.' ADD COLUMN fk_exchange integer NULL');
					$this->db->query('ALTER TABLE '.$this->p().$t.' ADD INDEX idx_'.$t.'_fk_exchange (fk_exchange)');
				}
			}
		}

		return $done;
	}

	/**
	 * Inventaire : messages, déjà migrés, à migrer ; liens, corps, emplacements.
	 *
	 * @return array
	 */
	public function survey()
	{
		$p = $this->p();
		$out = array('mmimail_present' => $this->tableExists('mmimail_message'));
		if (!$out['mmimail_present']) {
			return $out;
		}
		$q = function ($sql) {
			$r = $this->db->query($sql);
			return ($r && ($o = $this->db->fetch_object($r))) ? (int) $o->n : 0;
		};
		$mapped = $this->tableExists('mmiexchanges_migration_map');
		$out['messages'] = $q('SELECT COUNT(*) AS n FROM '.$p.'mmimail_message');
		$out['migrated'] = $mapped ? $q('SELECT COUNT(*) AS n FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."'") : 0;
		$out['to_migrate'] = $out['messages'] - $out['migrated'];
		$out['bodies'] = $q('SELECT COUNT(*) AS n FROM '.$p.'mmimail_body');
		$out['recipients'] = $q('SELECT COUNT(*) AS n FROM '.$p.'mmimail_recipient');
		$out['message_links'] = $q('SELECT COUNT(*) AS n FROM '.$p.'mmimail_message_link');
		$out['manual_address_links'] = $q('SELECT COUNT(*) AS n FROM '.$p."mmimail_address_link WHERE source <> 'fiche'");
		// Déjà connus par Message-ID (envois capturés, reprise d'agenda) : complétés, pas dupliqués. Une
		// requête par entité, pour profiter de l'index unique (entity, channel, ext_ref).
		$out['already_known_ext_ref'] = 0;
		$r = $this->db->query('SELECT DISTINCT entity FROM '.$p."mmiexchanges_exchange WHERE channel = 'email'");
		while ($r && ($o = $this->db->fetch_object($r))) {
			$out['already_known_ext_ref'] += $q('SELECT COUNT(*) AS n FROM '.$p.'mmimail_message AS m INNER JOIN '.$p.'mmiexchanges_exchange AS e ON e.entity = '.((int) $o->entity)." AND e.channel = 'email' AND e.ext_ref = ".self::sqlExtRef('m.message_id'));
		}
		foreach (self::DETAIL_TABLES as $t) {
			$out['rows_'.$t] = $this->tableExists($t) ? $q('SELECT COUNT(*) AS n FROM '.$p.$t) : null;
		}
		$out['schema_todo'] = (function () {
			$d = $this->dryRun;
			$this->dryRun = true;
			$r = $this->ensureSchema();
			$this->dryRun = $d;
			return $r;
		})();

		return $out;
	}

	/**
	 * Expression SQL équivalente à MmiExchange::normalizeExtRef('email', …) : espaces et chevrons retirés
	 * aux deux bouts.
	 *
	 * @param  string $col Colonne
	 * @return string
	 */
	public static function sqlExtRef($col)
	{
		return "TRIM(BOTH '>' FROM TRIM(BOTH '<' FROM TRIM(".$col.')))';
	}

	/**
	 * Données record() d'un message mmimail (sans écrire).
	 *
	 * @param  object $m       Ligne de mmimail_message
	 * @param  array  $context Corps, participants, liens, entité, privé, pièces jointes
	 * @return array
	 */
	public static function buildRecord($m, array $context)
	{
		$data = array(
			'entity' => (int) ($context['entity'] ?? 1),
			'channel' => 'email',
			'direction' => ($m->direction === 'out') ? 'out' : 'in',
			'date' => $context['date'],
			'ext_ref' => (string) $m->message_id,
			'provider' => self::SOURCE,
			'subject' => (string) $m->subject,
			'thread_key' => (string) $m->thread_key,
			'has_attachments' => (int) $m->has_attachments,
			'is_private' => !empty($context['private']) ? 1 : 0,
			'fk_actioncomm' => !empty($m->fk_actioncomm) ? (int) $m->fk_actioncomm : null,
			'import_key' => 'mmimail',
			'participants' => $context['participants'] ?? array(),
			'links' => array(),
		);
		if (isset($context['body']) && $context['body'] !== null && $context['body'] !== '') {
			$data['body_text'] = (string) $context['body'];
		}
		foreach (($context['links'] ?? array()) as $l) {
			$origin = strtolower(trim((string) $l['matched_by']));
			if (!MmiExchange::isValidOrigin($origin)) {
				$origin = 'provider';
			}
			$data['links'][] = array('element_type' => (string) $l['element_type'], 'fk_element' => (int) $l['fk_element'], 'origin' => $origin);
		}

		return $data;
	}

	/**
	 * Migre les messages pas encore migrés, par lots, dans l'ordre des rowid. Reprenable.
	 *
	 * @param  User $user    Utilisateur des écritures
	 * @param  int  $limit   Nombre maximal de messages (0 = tous)
	 * @param  int  $afterId Reprendre après ce rowid
	 * @return array         Statistiques
	 */
	public function migrate(User $user, $limit = 0, $afterId = 0)
	{
		global $conf;

		$p = $this->p();
		$stats = array('read' => 0, 'recorded' => 0, 'created' => 0, 'merged' => 0, 'failed' => 0, 'detail_rows' => 0, 'manual_address_links' => 0,
			'orphan_links_skipped' => 0, 'orphan_address_links_skipped' => 0, 'last_id' => (int) $afterId, 'errors' => array(), 'schema' => array());
		if (!$this->tableExists('mmimail_message')) {
			$stats['errors'][] = 'mmimail absent';
			return $stats;
		}
		$stats['schema'] = $this->ensureSchema();
		$mapped = $this->tableExists('mmiexchanges_migration_map');
		$entityDefault = (int) $conf->entity;
		$exchange = new MmiExchange($this->db);
		$exchange->deferCounters = true;		// compteurs recalculés une fois à la fin (perf)
		$last = (int) $afterId;
		while (true) {
			$n = $this->batch;
			if ($limit > 0) {
				$n = min($n, $limit - $stats['read']);
				if ($n <= 0) {
					break;
				}
			}
			$sql = 'SELECT m.* FROM '.$p.'mmimail_message AS m';
			if ($mapped) {
				$sql .= ' LEFT JOIN '.$p."mmiexchanges_migration_map AS mm ON mm.source = '".self::SOURCE."' AND mm.fk_source = m.rowid";
			}
			$sql .= ' WHERE m.rowid > '.$last.($mapped ? ' AND mm.rowid IS NULL' : '').' ORDER BY m.rowid LIMIT '.((int) $n);
			$resql = $this->db->query($sql);
			if (!$resql) {
				$stats['errors'][] = $this->db->lasterror();
				break;
			}
			$rows = array();
			while ($o = $this->db->fetch_object($resql)) {
				$rows[(int) $o->rowid] = $o;
			}
			if (!$rows) {
				break;
			}
			$ctx = $this->loadContext(array_keys($rows), $entityDefault);
			// RM4275 : un lien vers une fiche ou un document supprimé n'est pas reporté (compté)
			$batchLinks = array();
			foreach ($ctx as $c) {
				foreach (($c['links'] ?? array()) as $l) {
					$batchLinks[] = $l;
				}
			}
			$existing = MmiExchangeTargets::existingKeys($this->db, $batchLinks);
			foreach ($ctx as $cid => $c) {
				if (empty($c['links'])) {
					continue;
				}
				$keep = array();
				foreach ($c['links'] as $l) {
					if (isset(MmiExchangeTargets::TABLES[$l['element_type']]) && !isset($existing[$l['element_type'].':'.(int) $l['fk_element']])) {
						$stats['orphan_links_skipped']++;
						continue;
					}
					$keep[] = $l;
				}
				$ctx[$cid]['links'] = $keep;
			}
			foreach ($rows as $id => $m) {
				$stats['read']++;
				$last = $id;
				$c = $ctx[$id] ?? array();
				$c['date'] = $this->db->jdate($m->date_msg);
				$data = self::buildRecord($m, $c + array('entity' => $entityDefault));
				if ($this->dryRun) {
					$err = '';
					if (MmiExchange::prepareData($data, $err) === false) {
						$stats['failed']++;
						$stats['errors'][] = 'message '.$id.' : '.$err;
					} else {
						$stats['recorded']++;
					}
					continue;
				}
				$fk = $exchange->record($data, $user, $this->withTriggers ? 0 : 1);
				if ($fk <= 0) {
					$stats['failed']++;
					$stats['errors'][] = 'message '.$id.' : '.$exchange->error;
					continue;
				}
				$stats['recorded']++;
				$stats[$exchange->created ? 'created' : 'merged']++;
				$this->db->query('INSERT INTO '.$p."mmiexchanges_migration_map (source, fk_source, fk_exchange, created, date_creation) VALUES ('".self::SOURCE."', ".$id.', '.$fk.', '.($exchange->created ? 1 : 0).", '".$this->db->idate(dol_now())."')");
				foreach (self::DETAIL_TABLES as $t) {
					if (isset($c['detail'][$t]) && $c['detail'][$t]) {
						$r = $this->db->query('UPDATE '.$p.$t.' SET fk_exchange = '.$fk.' WHERE fk_message = '.$id);
						$stats['detail_rows'] += $r ? (int) $this->db->affected_rows($r) : 0;
					}
				}
			}
			$stats['last_id'] = $last;
			if (count($rows) < $n) {
				break;
			}
		}
		if (!$this->dryRun) {
			$stats['recount'] = MmiExchange::recountAll($this->db);
			$skipped = 0;
			$stats['manual_address_links'] = $this->copyManualAddressLinks($skipped);
			$stats['orphan_address_links_skipped'] = $skipped;
		}

		return $stats;
	}

	/**
	 * Corps, participants, liens, entité, caractère privé et présence en tables de détail d'un lot.
	 *
	 * @param  int[] $ids           Messages
	 * @param  int   $entityDefault Entité par défaut
	 * @return array                id => contexte
	 */
	protected function loadContext(array $ids, $entityDefault)
	{
		$p = $this->p();
		$in = implode(',', array_map('intval', $ids));
		$ctx = array();
		$r = $this->db->query('SELECT fk_message, body_text FROM '.$p.'mmimail_body WHERE fk_message IN ('.$in.')');
		while ($r && ($o = $this->db->fetch_object($r))) {
			$ctx[(int) $o->fk_message]['body'] = $o->body_text;
		}
		$r = $this->db->query('SELECT m.rowid AS fk_message, a.email, a.display_name_last FROM '.$p.'mmimail_message AS m INNER JOIN '.$p.'mmimail_address AS a ON a.rowid = m.fk_sender_address WHERE m.rowid IN ('.$in.')');
		while ($r && ($o = $this->db->fetch_object($r))) {
			$ctx[(int) $o->fk_message]['participants'][] = array('role' => 'from', 'kind' => 'email', 'value' => $o->email, 'name' => (string) $o->display_name_last);
		}
		$r = $this->db->query('SELECT r.fk_message, r.kind, a.email, a.display_name_last FROM '.$p.'mmimail_recipient AS r INNER JOIN '.$p.'mmimail_address AS a ON a.rowid = r.fk_address WHERE r.fk_message IN ('.$in.') ORDER BY r.rowid');
		while ($r && ($o = $this->db->fetch_object($r))) {
			$role = in_array($o->kind, array('to', 'cc', 'bcc', 'from'), true) ? $o->kind : 'to';
			$ctx[(int) $o->fk_message]['participants'][] = array('role' => $role, 'kind' => 'email', 'value' => $o->email, 'name' => (string) $o->display_name_last);
		}
		$r = $this->db->query('SELECT fk_message, element_type, fk_element, matched_by FROM '.$p.'mmimail_message_link WHERE fk_message IN ('.$in.') ORDER BY rowid');
		while ($r && ($o = $this->db->fetch_object($r))) {
			$ctx[(int) $o->fk_message]['links'][] = array('element_type' => $o->element_type, 'fk_element' => (int) $o->fk_element, 'matched_by' => $o->matched_by);
		}
		// Entité et caractère privé par l'emplacement : boîte -> compte -> entité.
		if ($this->tableExists('mmimail_location')) {
			$r = $this->db->query('SELECT l.fk_message, MIN(acc.entity) AS entity FROM '.$p.'mmimail_location AS l LEFT JOIN '.$p.'mmimail_account AS acc ON acc.rowid = l.fk_account WHERE l.fk_message IN ('.$in.') GROUP BY l.fk_message');
			while ($r && ($o = $this->db->fetch_object($r))) {
				$id = (int) $o->fk_message;
				$ctx[$id]['entity'] = $o->entity !== null ? (int) $o->entity : $entityDefault;
				$ctx[$id]['private'] = ($this->privateMode === 'location');
			}
		}
		foreach (self::DETAIL_TABLES as $t) {
			if (!$this->tableExists($t)) {
				continue;
			}
			$r = $this->db->query('SELECT DISTINCT fk_message FROM '.$p.$t.' WHERE fk_message IN ('.$in.')');
			while ($r && ($o = $this->db->fetch_object($r))) {
				$ctx[(int) $o->fk_message]['detail'][$t] = true;
			}
		}

		return $ctx;
	}

	/**
	 * Rattachements d'adresses posés à la main dans mmimail (source autre que « fiche ») recopiés dans
	 * mmiexchanges (adresse résolue sans recalcul, lien ajouté s'il manque).
	 *
	 * @return int Nombre de rattachements ajoutés
	 */
	public function copyManualAddressLinks(&$skipped = 0)
	{
		$p = $this->p();
		$addr = new MmiExchangeAddress($this->db);
		$n = 0;
		$skipped = 0;
		$rows = array();
		$r = $this->db->query('SELECT a.email, al.element_type, al.fk_element, al.source FROM '.$p.'mmimail_address_link AS al INNER JOIN '.$p."mmimail_address AS a ON a.rowid = al.fk_address WHERE al.source <> 'fiche'");
		while ($r && ($o = $this->db->fetch_object($r))) {
			$rows[] = array('element_type' => $o->element_type, 'fk_element' => (int) $o->fk_element, 'email' => $o->email, 'source' => $o->source);
		}
		// RM4275 : pas de rattachement vers une fiche supprimée
		$f = MmiExchangeTargets::filterExisting($this->db, $rows);
		$skipped = count($f['dropped']);
		foreach ($f['kept'] as $o) {
			$id = $addr->resolve('email', $o['email']);
			if ($id > 0 && $addr->addRecordLink($id, $o['element_type'], (int) $o['fk_element'], substr((string) $o['source'], 0, 16))) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Vérifications après migration : chaque message a son échange ; même nombre de liens par origine ;
	 * corps présent quand mmimail en a un ; tables de détail renseignées.
	 *
	 * @param  int $sample Nombre de messages contrôlés en détail (0 = tous)
	 * @return array       Écarts (vide = conforme) et compteurs
	 */
	public function verify($sample = 0)
	{
		$p = $this->p();
		$out = array('checked' => 0, 'missing_exchange' => 0, 'missing_body' => 0, 'missing_links' => 0, 'detail_unset' => 0, 'examples' => array());
		if (!$this->tableExists('mmiexchanges_migration_map')) {
			$out['examples'][] = 'pas de correspondance';
			return $out;
		}
		$r = $this->db->query('SELECT COUNT(*) AS n FROM '.$p.'mmimail_message AS m LEFT JOIN '.$p."mmiexchanges_migration_map AS mm ON mm.source = '".self::SOURCE."' AND mm.fk_source = m.rowid LEFT JOIN ".$p.'mmiexchanges_exchange AS e ON e.rowid = mm.fk_exchange WHERE e.rowid IS NULL');
		$out['missing_exchange'] = $r ? (int) $this->db->fetch_object($r)->n : -1;
		$r = $this->db->query('SELECT COUNT(*) AS n FROM '.$p.'mmimail_body AS b INNER JOIN '.$p."mmiexchanges_migration_map AS mm ON mm.source = '".self::SOURCE."' AND mm.fk_source = b.fk_message LEFT JOIN ".$p."mmiexchanges_body AS eb ON eb.fk_exchange = mm.fk_exchange WHERE b.body_text IS NOT NULL AND b.body_text <> '' AND eb.fk_exchange IS NULL");
		$out['missing_body'] = $r ? (int) $this->db->fetch_object($r)->n : -1;
		$sql = 'SELECT COUNT(*) AS n FROM '.$p.'mmimail_message_link AS ml INNER JOIN '.$p."mmiexchanges_migration_map AS mm ON mm.source = '".self::SOURCE."' AND mm.fk_source = ml.fk_message";
		$sql .= ' LEFT JOIN '.$p.'mmiexchanges_link AS l ON l.fk_exchange = mm.fk_exchange AND l.element_type = ml.element_type AND l.fk_element = ml.fk_element AND l.origin = LOWER(ml.matched_by)';
		$sql .= ' WHERE l.rowid IS NULL';
		// RM4275 : un lien vers une cible disparue n'est volontairement pas reporté
		$sql = str_replace('SELECT COUNT(*) AS n', 'SELECT ml.element_type, ml.fk_element', $sql);
		$r = $this->db->query($sql);
		$miss = array();
		while ($r && ($o = $this->db->fetch_object($r))) {
			$miss[] = array('element_type' => $o->element_type, 'fk_element' => (int) $o->fk_element);
		}
		$f = MmiExchangeTargets::filterExisting($this->db, $miss);
		$out['missing_links'] = $r ? count($f['kept']) : -1;
		$out['orphan_links'] = count($f['dropped']);
		foreach (self::DETAIL_TABLES as $t) {
			if ($this->tableExists($t) && $this->columnExists($t, 'fk_exchange')) {
				$r = $this->db->query('SELECT COUNT(*) AS n FROM '.$p.$t.' AS d INNER JOIN '.$p."mmiexchanges_migration_map AS mm ON mm.source = '".self::SOURCE."' AND mm.fk_source = d.fk_message WHERE d.fk_exchange IS NULL OR d.fk_exchange <> mm.fk_exchange");
				$out['detail_unset'] += $r ? (int) $this->db->fetch_object($r)->n : 0;
			}
		}
		$r = $this->db->query('SELECT COUNT(*) AS n FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."'");
		$out['checked'] = $r ? (int) $this->db->fetch_object($r)->n : 0;

		return $out;
	}

	/**
	 * Retour arrière : supprime les échanges créés par la migration, remet fk_exchange à NULL dans les
	 * tables de mmimail, vide la correspondance. Les échanges seulement complétés restent.
	 *
	 * @return array Statistiques
	 */
	public function rollback()
	{
		$p = $this->p();
		$stats = array('exchanges_deleted' => 0, 'mapping_deleted' => 0, 'detail_reset' => 0);
		if (!$this->tableExists('mmiexchanges_migration_map')) {
			return $stats;
		}
		$r = $this->db->query('SELECT COUNT(*) AS n FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."' AND created = 1");
		$toDelete = $r ? (int) $this->db->fetch_object($r)->n : 0;
		$r = $this->db->query('SELECT COUNT(*) AS n FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."'");
		$mapping = $r ? (int) $this->db->fetch_object($r)->n : 0;
		if ($this->dryRun) {
			return array('exchanges_deleted' => $toDelete, 'mapping_deleted' => $mapping, 'detail_reset' => -1);
		}
		$this->db->begin();
		// 1. Tables de détail d'abord : la correspondance est encore complète (RM4275 : supprimer un
		//    échange efface en cascade sa ligne de correspondance)
		foreach (self::DETAIL_TABLES as $t) {
			if ($this->tableExists($t) && $this->columnExists($t, 'fk_exchange')) {
				$r = $this->db->query('UPDATE '.$p.$t.' SET fk_exchange = NULL WHERE fk_message IN (SELECT fk_source FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."')");
				$stats['detail_reset'] += $r ? (int) $this->db->affected_rows($r) : 0;
			}
		}
		// 2. Échanges créés par la migration, par lots d'identifiants (enfants supprimés explicitement :
		//    une base sans clés étrangères reste propre)
		$ids = array();
		$r = $this->db->query('SELECT fk_exchange FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."' AND created = 1");
		while ($r && ($o = $this->db->fetch_object($r))) {
			$ids[] = (int) $o->fk_exchange;
		}
		foreach (array_chunk($ids, 1000) as $chunk) {
			$in = implode(',', $chunk);
			foreach (array('mmiexchanges_link', 'mmiexchanges_participant', 'mmiexchanges_body') as $t) {
				$this->db->query('DELETE FROM '.$p.$t.' WHERE fk_exchange IN ('.$in.')');
			}
			$r = $this->db->query('DELETE FROM '.$p.'mmiexchanges_exchange WHERE rowid IN ('.$in.')');
			$stats['exchanges_deleted'] += $r ? (int) $this->db->affected_rows($r) : 0;
		}
		// 3. Correspondance restante (échanges seulement complétés, et celles d'avant les clés)
		$this->db->query('DELETE FROM '.$p."mmiexchanges_migration_map WHERE source = '".self::SOURCE."'");
		$stats['mapping_deleted'] = $mapping;
		// Fils vidés par la suppression
		$this->db->query('DELETE c FROM '.$p.'mmiexchanges_conversation AS c LEFT JOIN '.$p.'mmiexchanges_exchange AS e ON e.fk_conversation = c.rowid WHERE e.rowid IS NULL');
		$this->db->commit();

		return $stats;
	}
}
