<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangesagendaimport.class.php
 * \ingroup mmiexchanges
 * \brief   Reprise de l'historique de l'agenda vers les échanges (RM4073, D082) : inventaire, import
 *          (emails ; appels et SMS en option V2), purge des corps déjà repris (trace courte, D085).
 *
 * Utilisé par scripts/mmiexchanges_import_agenda.php. Les analyses de note sont des fonctions pures
 * (testées sans base). Les écritures passent par MmiExchange::record() (idempotent) et, pour la purge,
 * par MmiExchangesNativeMail::shortenTrace() (ActionComm::update natif, sans trigger) : l'événement
 * d'agenda reste (date, code, Message-ID, liens) — seul son texte part dans l'échange.
 */

require_once __DIR__.'/mmiexchange.class.php';
require_once __DIR__.'/mmiexchangesnativemail.class.php';

/**
 * Reprise de l'agenda.
 */
class MmiExchangesAgendaImport
{
	/** @var DoliDB */
	public $db;
	/** @var bool Ne rien écrire */
	public $dryRun = true;
	/** @var bool Déclencher EXCHANGE_CREATE (désactivé par défaut : historique, les automatismes n'ont pas à rejouer) */
	public $withTriggers = false;
	/** @var int Taille d'un lot */
	public $batch = 200;
	/** @var string Dernière erreur */
	public $error = '';

	/** Canaux et leurs codes d'agenda. call et sms : V2 (D084), sur option explicite. */
	const CHANNEL_V1 = array('email');
	const CHANNEL_V2 = array('call', 'sms');

	/** Origine des liens posés par la reprise (CDC chapitre 62 § 1). */
	const LINK_ORIGIN = 'agenda';
	const PROVIDER = 'agenda';

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ──────────────────────────── analyses pures ────────────────────────────

	/**
	 * Condition SQL des événements d'un canal (alias a).
	 *
	 * @param  string $channel email|call|sms
	 * @param  string $a       Alias
	 * @return string
	 */
	public static function whereChannel($channel, $a = 'a')
	{
		switch ($channel) {
			case 'email':
				return '('.$a.".code LIKE 'AC\\_%SENTBYMAIL' OR ".$a.".code LIKE 'AC\\_EMAIL%')";
			case 'call':
				return $a.".code = 'AC_TEL'";
			case 'sms':
				return $a.".code = 'AC_SMS'";
		}

		return '0 = 1';
	}

	/**
	 * Sépare une note d'agenda en en-têtes et corps. Formats rencontrés :
	 * - anciens envois Dolibarr : « Auteur: … / Émetteur: … / Destinataire(s): … / Objet du mail: … /
	 *   Corps du message: » puis le corps (HTML, lignes séparées par <br>) ;
	 * - relances mmicrm : « Email sent by X <a> to b / Email subject: … / Email body: » puis le corps ;
	 * - Dolibarr 19 : le corps seul (en-têtes dans les colonnes email_*).
	 *
	 * @param  string $note Note brute
	 * @return array        array('headers' => array(from, to, cc, bcc, subject), 'body' => string HTML/texte)
	 */
	public static function splitNote($note)
	{
		$note = (string) $note;
		$headers = array('from' => '', 'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '');
		$marker = '/(?:^|<br\s*\/?>|\n)\s*(?:Corps du message|Email body|E-mail body|Message body|Texte du message)\s*:\s*(?:<br\s*\/?>)?\s*/iu';
		if (!preg_match($marker, $note, $m, PREG_OFFSET_CAPTURE)) {
			return array('headers' => $headers, 'body' => $note);
		}
		$head = substr($note, 0, $m[0][1]);
		$body = substr($note, $m[0][1] + strlen($m[0][0]));

		$text = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $head)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			// « Email sent by X <a> to b » / « E-mail envoyé par X à b »
			if (preg_match('/^(?:E-?mail sent by|E-?mail envoy[ée] par)\s+(.+?)\s+(?:to|à)\s+(.+)$/iu', $line, $mm)) {
				$headers['from'] = trim($mm[1]);
				$headers['to'] = trim($mm[2]);
				continue;
			}
			if (!preg_match('/^([^:]{2,40}?)\s*:\s*(.*)$/u', $line, $mm)) {
				continue;
			}
			$key = self::headerKey($mm[1]);
			if ($key !== '' && $headers[$key] === '') {
				$headers[$key] = trim($mm[2]);
			}
		}

		return array('headers' => $headers, 'body' => $body);
	}

	/**
	 * Clé normalisée d'une ligne d'en-tête de note, '' si inconnue.
	 *
	 * @param  string $label Libellé (« Émetteur », « Destinataire(s) »…)
	 * @return string        from|to|cc|bcc|subject|''
	 */
	public static function headerKey($label)
	{
		$l = mb_strtolower(trim((string) $label), 'UTF-8');
		$map = array(
			'from' => array('émetteur', 'emetteur', 'expéditeur', 'expediteur', 'de', 'from', 'sender', 'mailfrom'),
			'to' => array('destinataire(s)', 'destinataire', 'destinataires', 'adressé à', 'adresse a', 'to', 'recipient(s)', 'recipient', 'mailto'),
			'cc' => array('copie à', 'copie a', 'cc', 'mailcc'),
			'bcc' => array('copie cachée à', 'copie cachee a', 'bcc', 'cci', 'mailccc'),
			'subject' => array('objet du mail', 'objet', 'sujet', 'subject', 'email subject', 'e-mail subject', 'email topic', 'mailtopic'),
		);
		foreach ($map as $key => $labels) {
			if (in_array($l, $labels, true)) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * Corps texte d'une note : HTML retiré, entités décodées, bloc d'en-têtes techniques final retiré
	 * (« ----- » suivi d'en-têtes « Clé: valeur », laissé par certains collecteurs).
	 *
	 * @param  string $body Corps (HTML ou texte)
	 * @return string
	 */
	public static function bodyText($body)
	{
		$body = (string) $body;
		// Styles et scripts ne sont pas du texte.
		$body = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $body);
		$body = preg_replace('/<br\s*\/?>/i', "\n", $body);
		$body = preg_replace('#</(p|div|tr|li|h[1-6])>#i', "\n", $body);
		$text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace("\xC2\xA0", ' ', $text);
		$lines = preg_split('/\r\n|\r|\n/', $text);
		// Bloc d'en-têtes final : une ligne de tirets suivie d'au moins 2 lignes « Clé: valeur ».
		for ($i = count($lines) - 1; $i >= 0; $i--) {
			if (preg_match('/^\s*-{5,}\s*$/', $lines[$i])) {
				$after = array_filter(array_slice($lines, $i + 1), function ($l) {
					return trim($l) !== '';
				});
				$hdr = array_filter($after, function ($l) {
					return preg_match('/^[A-Za-z][A-Za-z0-9-]{1,40}:\s/', trim($l));
				});
				if (count($hdr) >= 2 && count($hdr) >= (int) ceil(count($after) * 0.6)) {
					$lines = array_slice($lines, 0, $i);
				}
				break;
			}
		}
		$out = array();
		$blank = 0;
		foreach ($lines as $l) {
			$l = rtrim(preg_replace('/[ \t]+/', ' ', $l));
			if (trim($l) === '') {
				if (++$blank > 1) {
					continue;
				}
			} else {
				$blank = 0;
			}
			$out[] = trim($l);
		}

		return trim(implode("\n", $out));
	}

	/**
	 * Sens d'un événement d'agenda (appel, SMS, email).
	 *
	 * @param  string $channel Canal
	 * @param  string $code    Code d'agenda
	 * @param  string $label   Libellé
	 * @return string          in|out
	 */
	public static function direction($channel, $code, $label)
	{
		$code = (string) $code;
		$label = mb_strtolower((string) $label, 'UTF-8');
		if ($channel === 'email') {
			return (stripos($code, '_IN') !== false || stripos($code, 'EMAIL_IN') !== false) ? 'in' : 'out';
		}
		if (preg_match('/entrant|incoming|inbound|re[çc]u|received|manqu|missed/u', $label)) {
			return 'in';
		}

		return 'out';
	}

	/**
	 * Référence externe d'un événement : Message-ID d'un email, identifiant Wildix d'un appel, sinon une
	 * clé de repli stable « agenda:<entité>:<id> » (relancer la reprise retombe sur le même échange).
	 *
	 * @param  string $channel Canal
	 * @param  object $obj     Ligne d'actioncomm (id, entity, email_msgid, wildx_id éventuel)
	 * @return string
	 */
	public static function extRef($channel, $obj)
	{
		if ($channel === 'email') {
			$msgid = trim((string) ($obj->email_msgid ?? ''), "<> \t\r\n");
			if ($msgid !== '') {
				return $msgid;
			}
		}
		if ($channel === 'call' && !empty($obj->wildx_id)) {
			return 'wildx:'.trim((string) $obj->wildx_id);
		}

		return 'agenda:'.((int) ($obj->entity ?? 1)).':'.((int) $obj->id);
	}

	/**
	 * Type de lien mmiexchanges d'un elementtype d'agenda ('' si inconnu : mieux vaut pas de lien
	 * qu'un lien faux).
	 *
	 * @param  string $elementtype actioncomm.elementtype
	 * @return string
	 */
	public static function elementType($elementtype)
	{
		$e = strtolower(trim((string) $elementtype));
		if (strpos($e, '@') !== false) {
			$e = substr($e, 0, strpos($e, '@'));
		}
		$map = array(
			'propal' => 'propal', 'propale' => 'propal',
			'commande' => 'commande', 'order' => 'commande',
			'facture' => 'facture', 'invoice' => 'facture',
			'order_supplier' => 'order_supplier', 'commande_fournisseur' => 'order_supplier',
			'invoice_supplier' => 'invoice_supplier', 'facture_fourn' => 'invoice_supplier',
			'supplier_proposal' => 'supplier_proposal',
			'shipping' => 'shipping', 'expedition' => 'shipping',
			'contrat' => 'contrat', 'contract' => 'contrat',
			'ticket' => 'ticket', 'fichinter' => 'fichinter',
			'societe' => 'societe', 'thirdparty' => 'societe',
			'socpeople' => 'socpeople', 'contact' => 'socpeople',
			'projet' => 'projet', 'project' => 'projet',
			'user' => 'user',
		);

		return $map[$e] ?? '';
	}

	/**
	 * Données de MmiExchange::record() pour une ligne d'agenda. PURE.
	 *
	 * @param  string $channel Canal
	 * @param  object $obj     Ligne d'actioncomm
	 * @return array
	 */
	public static function buildData($channel, $obj)
	{
		$code = (string) ($obj->code ?? '');
		$label = (string) ($obj->label ?? '');
		$data = array(
			'channel' => $channel,
			'direction' => self::direction($channel, $code, $label),
			'date' => !empty($obj->datep) ? (is_numeric($obj->datep) ? (int) $obj->datep : (int) strtotime((string) $obj->datep)) : 0,
			'provider' => self::PROVIDER,
			'status' => '',
			'category' => 'normal',
			'fk_user' => (int) (!empty($obj->fk_user_action) ? $obj->fk_user_action : ($obj->fk_user_author ?? 0)),
			'fk_actioncomm' => (int) $obj->id,
			'entity' => (int) ($obj->entity ?? 1),
			'participants' => array(),
			'links' => array(),
		);

		if ($channel === 'email') {
			$split = self::splitNote((string) ($obj->note ?? ''));
			$h = $split['headers'];
			$from = (string) ($obj->email_from ?? '') !== '' ? (string) $obj->email_from : ((string) ($obj->email_sender ?? '') !== '' ? (string) $obj->email_sender : $h['from']);
			$to = (string) ($obj->email_to ?? '') !== '' ? (string) $obj->email_to : $h['to'];
			$cc = (string) ($obj->email_tocc ?? '') !== '' ? (string) $obj->email_tocc : $h['cc'];
			$bcc = (string) ($obj->email_tobcc ?? '') !== '' ? (string) $obj->email_tobcc : $h['bcc'];
			$subject = (string) ($obj->email_subject ?? '') !== '' ? (string) $obj->email_subject : $h['subject'];
			if ($subject === '') {
				$subject = $label;
			}
			$fromList = MmiExchangesNativeMail::splitAddresses(html_entity_decode($from, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($fromList) {
				$data['participants'][] = array('role' => 'from', 'value' => $fromList[0]);
			}
			foreach (array('to' => $to, 'cc' => $cc, 'bcc' => $bcc) as $role => $list) {
				foreach (MmiExchangesNativeMail::splitAddresses(html_entity_decode($list, ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $a) {
					$data['participants'][] = array('role' => $role, 'value' => $a);
				}
			}
			$data['subject'] = trim(html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$data['body_text'] = self::bodyText($split['body']);
			$data['status'] = $data['direction'] === 'out' ? 'sent' : 'received';
		} else {
			// Appels et SMS (V2) : pas de corps à purger ; numéro du correspondant s'il est dans le libellé.
			$data['subject'] = $label;
			if (preg_match('/(\+?\d[\d .\-]{7,}\d)/', $label.' '.((string) ($obj->note ?? '')), $mm)) {
				$data['participants'][] = array('role' => $data['direction'] === 'in' ? 'from' : 'to', 'kind' => 'phone', 'value' => $mm[1]);
			}
			if ($channel === 'sms') {
				$data['body_text'] = self::bodyText((string) ($obj->note ?? ''));
			}
			if (!empty($obj->durationp)) {
				$data['duration'] = (int) $obj->durationp;
			}
			$data['status'] = $channel === 'call' ? '' : ($data['direction'] === 'out' ? 'sent' : 'received');
		}
		$data['ext_ref'] = self::extRef($channel, $obj);

		foreach (array('societe' => 'fk_soc', 'socpeople' => 'fk_contact', 'projet' => 'fk_project') as $type => $field) {
			if (!empty($obj->$field)) {
				$data['links'][] = array('element_type' => $type, 'fk_element' => (int) $obj->$field, 'origin' => self::LINK_ORIGIN);
			}
		}
		if (!empty($obj->fk_element) && !empty($obj->elementtype)) {
			$type = self::elementType($obj->elementtype);
			if ($type !== '' && !in_array($type.':'.((int) $obj->fk_element), array_map(function ($l) {
				return $l['element_type'].':'.$l['fk_element'];
			}, $data['links']), true)) {
				$data['links'][] = array('element_type' => $type, 'fk_element' => (int) $obj->fk_element, 'origin' => self::LINK_ORIGIN);
			}
		}

		return $data;
	}

	// ──────────────────────────── base ────────────────────────────

	/**
	 * Condition « pas encore repris » : aucun échange ne pointe sur l'événement ni ne porte son
	 * Message-ID (cas d'un envoi déjà capturé par RM4071 ou d'une copie IMAP).
	 *
	 * @param  string $a Alias actioncomm
	 * @return string
	 */
	private function whereNotImported($a = 'a')
	{
		$p = $this->db->prefix();
		$w = 'NOT EXISTS (SELECT 1 FROM '.$p.'mmiexchanges_exchange x WHERE x.fk_actioncomm = '.$a.'.id)';
		$w .= ' AND NOT ('.$a.".email_msgid IS NOT NULL AND ".$a.".email_msgid <> '' AND EXISTS (SELECT 1 FROM ".$p."mmiexchanges_exchange y"
			." WHERE y.channel = 'email' AND y.entity = ".$a.'.entity'
			." AND y.ext_ref = TRIM(BOTH '>' FROM TRIM(BOTH '<' FROM TRIM(".$a.'.email_msgid)))))';

		return $w;
	}

	/**
	 * Inventaire : par canal et par année, événements, déjà repris, à reprendre, taille des notes,
	 * notes purgeables (emails repris dont la note n'est pas encore vidée).
	 *
	 * @param  string[] $channels Canaux
	 * @return array              [canal][année] => compteurs
	 */
	public function survey(array $channels)
	{
		$p = $this->db->prefix();
		$out = array();
		foreach ($channels as $ch) {
			$sql = 'SELECT YEAR(a.datep) AS y, COUNT(*) AS n, COALESCE(SUM(LENGTH(COALESCE(a.note, \'\'))), 0) AS bytes,';
			$sql .= ' SUM(CASE WHEN '.$this->whereNotImported('a').' THEN 1 ELSE 0 END) AS todo';
			$sql .= ' FROM '.$p.'actioncomm a WHERE '.self::whereChannel($ch, 'a').' AND a.entity IN ('.getEntity('agenda').')';
			$sql .= ' GROUP BY YEAR(a.datep) ORDER BY y';
			$resql = $this->db->query($sql);
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$out[$ch][(int) $o->y] = array('events' => (int) $o->n, 'imported' => (int) $o->n - (int) $o->todo,
					'to_import' => (int) $o->todo, 'notes_bytes' => (int) $o->bytes, 'purgeable' => 0);
			}
			if ($ch === 'email') {
				$sql = 'SELECT YEAR(a.datep) AS y, COUNT(*) AS n FROM '.$p.'actioncomm a';
				$sql .= ' INNER JOIN '.$p.'mmiexchanges_exchange x ON x.fk_actioncomm = a.id';
				$sql .= ' INNER JOIN '.$p.'mmiexchanges_body b ON b.fk_exchange = x.rowid AND LENGTH(b.body_text) > 0';
				$sql .= ' WHERE '.self::whereChannel('email', 'a')." AND a.note IS NOT NULL AND a.note <> '' AND ".$this->notPlaceholder('a');
				$sql .= ' GROUP BY YEAR(a.datep)';
				$resql = $this->db->query($sql);
				while ($resql && ($o = $this->db->fetch_object($resql))) {
					$out['email'][(int) $o->y]['purgeable'] = (int) $o->n;
				}
			}
		}

		return $out;
	}

	/**
	 * Condition SQL : la note n'est pas déjà la trace courte.
	 *
	 * @param  string $a Alias
	 * @return string
	 */
	private function notPlaceholder($a = 'a')
	{
		// Textes de MMIExchangesTraceNote (fr, en) : une note déjà vidée n'est ni recomptée ni revidée.
		return '('.$a.".note NOT LIKE '%(".$this->db->escape('échange n°')." %' AND ".$a.".note NOT LIKE '%(exchange #%')";
	}

	/**
	 * Importe un lot d'événements d'un canal (ordre croissant d'id, reprenable).
	 *
	 * @param  string $channel Canal
	 * @param  User   $user    Utilisateur pour record()
	 * @param  array  $filters since, until (Y-m-d), after_id
	 * @param  int    $limit   Nombre maximal d'événements (0 = tous)
	 * @return array           {read, recorded, created, merged, failed, last_id, errors[]}
	 */
	public function import($channel, User $user, array $filters = array(), $limit = 0)
	{
		$p = $this->db->prefix();
		$stats = array('read' => 0, 'recorded' => 0, 'created' => 0, 'merged' => 0, 'failed' => 0, 'last_id' => (int) ($filters['after_id'] ?? 0), 'errors' => array());
		$hasWildx = $channel === 'call' && $this->columnExists('actioncomm_extrafields', 'wildx_id');
		while (true) {
			$size = $this->batch;
			if ($limit > 0) {
				$size = min($size, $limit - $stats['read']);
				if ($size <= 0) {
					break;
				}
			}
			$sql = 'SELECT a.id, a.entity, a.code, a.label, a.datep, a.durationp, a.note, a.fk_soc, a.fk_contact, a.fk_project,';
			$sql .= ' a.fk_element, a.elementtype, a.fk_user_action, a.fk_user_author,';
			$sql .= ' a.email_msgid, a.email_from, a.email_sender, a.email_to, a.email_tocc, a.email_tobcc, a.email_subject';
			$sql .= $hasWildx ? ', ef.wildx_id' : '';
			$sql .= ' FROM '.$p.'actioncomm a';
			$sql .= $hasWildx ? ' LEFT JOIN '.$p.'actioncomm_extrafields ef ON ef.fk_object = a.id' : '';
			$sql .= ' WHERE '.self::whereChannel($channel, 'a').' AND a.entity IN ('.getEntity('agenda').')';
			$sql .= ' AND a.id > '.((int) $stats['last_id']);
			if (!empty($filters['since'])) {
				$sql .= " AND a.datep >= '".$this->db->escape($filters['since'])."'";
			}
			if (!empty($filters['until'])) {
				$sql .= " AND a.datep < '".$this->db->escape($filters['until'])."'";
			}
			$sql .= ' AND '.$this->whereNotImported('a');
			$sql .= ' ORDER BY a.id ASC'.$this->db->plimit($size, 0);
			$resql = $this->db->query($sql);
			if (!$resql) {
				$stats['errors'][] = $this->db->lasterror();
				break;
			}
			$rows = array();
			while ($o = $this->db->fetch_object($resql)) {
				$rows[] = $o;
			}
			$this->db->free($resql);
			if (!$rows) {
				break;
			}
			foreach ($rows as $o) {
				$stats['read']++;
				$stats['last_id'] = (int) $o->id;
				$data = self::buildData($channel, $o);
				if ($this->dryRun) {
					$stats['recorded']++;
					continue;
				}
				$ex = new MmiExchange($this->db);
				$ex->deferCounters = true;		// compteurs recalculés une fois à la fin (perf)
				$id = $ex->record($data, $user, $this->withTriggers ? 0 : 1);
				if ($id > 0) {
					$stats['recorded']++;
					$stats[$ex->created ? 'created' : 'merged']++;
				} else {
					$stats['failed']++;
					if (count($stats['errors']) < 20) {
						$stats['errors'][] = 'actioncomm '.$o->id.' : '.$ex->error;
					}
				}
			}
			if (count($rows) < $size) {
				break;
			}
			// En essai à blanc, rien n'est écrit : on avance par id (sinon on relirait le même lot).
		}
		// Mode lot : compteurs des correspondants et des fils recalculés une fois (perf, RM4243)
		if (!$this->dryRun && $stats['recorded'] > 0) {
			$stats['recount'] = MmiExchange::recountAll($this->db);
		}

		return $stats;
	}

	/**
	 * Vide le corps des emails d'agenda déjà repris et vérifiés (trace courte, D085). Ne touche jamais un
	 * événement non repris, ni un événement qui n'est pas un email, ni un échange sans corps.
	 *
	 * @param  User  $user    Utilisateur
	 * @param  int   $limit   Nombre maximal (0 = tous)
	 * @param  int   $afterId Ne traiter que les événements d'id supérieur (reprise)
	 * @return array          {read, purged, skipped, freed_bytes, failed, last_id}
	 */
	public function purgeNotes(User $user, $limit = 0, $afterId = 0)
	{
		$p = $this->db->prefix();
		$stats = array('read' => 0, 'purged' => 0, 'skipped' => 0, 'freed_bytes' => 0, 'failed' => 0, 'last_id' => (int) $afterId);
		$lastId = (int) $afterId;
		while (true) {
			$size = $this->batch;
			if ($limit > 0) {
				$size = min($size, $limit - $stats['read']);
				if ($size <= 0) {
					break;
				}
			}
			$sql = 'SELECT a.id, LENGTH(a.note) AS notelen, x.rowid AS fk_exchange, LENGTH(b.body_text) AS bodylen';
			$sql .= ' FROM '.$p.'actioncomm a';
			$sql .= ' INNER JOIN '.$p.'mmiexchanges_exchange x ON x.fk_actioncomm = a.id AND x.channel = \'email\'';
			$sql .= ' LEFT JOIN '.$p.'mmiexchanges_body b ON b.fk_exchange = x.rowid';
			$sql .= ' WHERE '.self::whereChannel('email', 'a')." AND a.note IS NOT NULL AND a.note <> ''";
			$sql .= " AND ".$this->notPlaceholder('a');
			$sql .= ' AND a.id > '.((int) $lastId).' ORDER BY a.id ASC'.$this->db->plimit($size, 0);
			$resql = $this->db->query($sql);
			if (!$resql) {
				$stats['failed']++;
				break;
			}
			$rows = array();
			while ($o = $this->db->fetch_object($resql)) {
				$rows[] = $o;
			}
			$this->db->free($resql);
			if (!$rows) {
				break;
			}
			foreach ($rows as $o) {
				$stats['read']++;
				$lastId = (int) $o->id;
				$stats['last_id'] = $lastId;
				// Note pleine en face d'un corps vide : on ne touche à rien.
				if ((int) $o->bodylen <= 0) {
					$stats['skipped']++;
					continue;
				}
				if ($this->dryRun) {
					$stats['purged']++;
					$stats['freed_bytes'] += (int) $o->notelen;
					continue;
				}
				$r = MmiExchangesNativeMail::shortenTrace($this->db, (int) $o->id, (int) $o->fk_exchange, $user);
				if ($r > 0) {
					$stats['purged']++;
					$stats['freed_bytes'] += (int) $o->notelen;
				} elseif ($r === 0) {
					$stats['skipped']++;
				} else {
					$stats['failed']++;
				}
			}
			if (count($rows) < $size) {
				break;
			}
		}

		return $stats;
	}

	/**
	 * @param  string $table  Table sans préfixe
	 * @param  string $column Colonne
	 * @return bool
	 */
	private function columnExists($table, $column)
	{
		$resql = $this->db->query('SHOW COLUMNS FROM '.$this->db->prefix().$table." LIKE '".$this->db->escape($column)."'");

		return $resql && $this->db->num_rows($resql) > 0;
	}
}
