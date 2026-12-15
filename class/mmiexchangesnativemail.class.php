<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangesnativemail.class.php
 * \ingroup mmiexchanges
 * \brief   Envois d'emails faits depuis Dolibarr (RM4071, D085) : chaque trigger natif `*_SENTBYMAIL`
 *          devient un échange (fournisseur `core`, référence = Message-ID). La trace dans l'agenda
 *          (événement AC_*_SENTBYMAIL du cœur) est gardée, sans le corps du message, et reliée à
 *          l'échange ; elle peut être coupée par le réglage MMIEXCHANGES_AGENDA_TRACE.
 *
 * L'événement d'agenda n'est jamais supprimé : d'autres modules s'en servent (les relances de
 * mmicrm repèrent un devis déjà relancé par son AC_PROPAL_SENTBYMAIL du jour). Seul son corps est
 * vidé, après vérification que le corps est bien enregistré dans l'échange.
 */
class MmiExchangesNativeMail
{
	/** Constante qui mémorise les traces coupées par le réglage, pour les rétablir à l'identique */
	const DISABLED_STORE = 'MMIEXCHANGES_AGENDA_TRACE_DISABLED';

	/** Note laissée dans l'événement d'agenda à la place du corps */
	const NOTE_PLACEHOLDER = 'MMIExchangesTraceNote';

	/**
	 * Type de lien mmiexchanges d'un élément Dolibarr.
	 *
	 * @param  string $element $object->element
	 * @return string
	 */
	public static function linkType($element)
	{
		$map = array('contact' => 'socpeople', 'project' => 'projet');

		return $map[$element] ?? (string) $element;
	}

	/**
	 * Adresses d'une liste « a@b.fr, Nom <c@d.fr> » (séparées par des virgules ou des points-virgules).
	 *
	 * @param  string $list Liste
	 * @return string[]
	 */
	public static function splitAddresses($list)
	{
		$out = array();
		foreach (preg_split('/[,;]+/', (string) $list) as $a) {
			$a = trim($a);
			if ($a !== '' && strpos($a, '@') !== false) {
				$out[] = $a;
			}
		}

		return $out;
	}

	/**
	 * Données de MmiExchange::record() pour un envoi natif, à partir de l'objet passé au trigger
	 * (champs posés par core/actions_sendmails.inc.php).
	 *
	 * @param  object $object       Objet du trigger (propal, commande, facture, societe, contact…)
	 * @param  User   $user         Expéditeur
	 * @param  int    $now          Date de l'envoi
	 * @param  int    $fkActioncomm Événement d'agenda de la trace, 0 si aucun
	 * @param  string $bodyOverride Corps à utiliser à la place de $object->actionmsg (null = actionmsg)
	 * @return array|null           null si ce n'est pas un envoi exploitable (pas de Message-ID)
	 */
	public static function buildData($object, $user, $now, $fkActioncomm = 0, $bodyOverride = null)
	{
		$msgid = trim((string) ($object->email_msgid ?? ''));
		if ($msgid === '') {
			return null;
		}
		$participants = array();
		if (!empty($object->email_from)) {
			$participants[] = array('role' => 'from', 'value' => (string) $object->email_from);
		}
		foreach (array('to' => 'email_to', 'cc' => 'email_tocc', 'bcc' => 'email_tobcc') as $role => $field) {
			foreach (self::splitAddresses($object->$field ?? '') as $a) {
				$participants[] = array('role' => $role, 'value' => $a);
			}
		}

		$links = array();
		$element = (string) ($object->element ?? '');
		if ($element !== '' && !empty($object->id)) {
			$links[] = array('element_type' => self::linkType($element), 'fk_element' => (int) $object->id, 'origin' => 'provider');
		}
		if (!empty($object->fk_project) && $element !== 'project') {
			$links[] = array('element_type' => 'projet', 'fk_element' => (int) $object->fk_project, 'origin' => 'provider');
		}
		$socid = (int) (!empty($object->socid) ? $object->socid : (!empty($object->fk_soc) ? $object->fk_soc : 0));
		if ($socid > 0 && $element !== 'societe') {
			$links[] = array('element_type' => 'societe', 'fk_element' => $socid, 'origin' => 'provider');
		}
		foreach ((array) ($object->sendtoid ?? array()) as $ctc) {
			if ((int) $ctc > 0) {
				$links[] = array('element_type' => 'socpeople', 'fk_element' => (int) $ctc, 'origin' => 'provider');
			}
		}

		$body = $bodyOverride !== null ? (string) $bodyOverride : (string) ($object->actionmsg ?? '');
		$bodyText = function_exists('dol_string_nohtmltag') ? dol_string_nohtmltag($body, 1) : trim(strip_tags($body));

		return array(
			'channel' => 'email',
			'direction' => 'out',
			'date' => (int) $now,
			'ext_ref' => $msgid,
			'provider' => 'core',
			'subject' => (string) ($object->email_subject ?? ''),
			'body_text' => $bodyText,
			'status' => 'sent',
			'category' => 'normal',
			'fk_user' => (int) ($user->id ?? 0),
			'has_attachments' => !empty($object->attachedfiles) ? 1 : 0,
			'fk_actioncomm' => (int) $fkActioncomm,
			'participants' => $participants,
			'links' => $links,
		);
	}

	/**
	 * Enregistre l'échange d'un envoi natif et allège la trace d'agenda. Appelé par le trigger du module.
	 *
	 * @param  DoliDB $db     Base
	 * @param  string $action Code du trigger (ex. PROPAL_SENTBYMAIL)
	 * @param  object $object Objet du trigger
	 * @param  User   $user   Utilisateur
	 * @return int            id de l'échange, 0 si rien à faire, <0 si erreur
	 */
	public static function capture($db, $action, $object, $user)
	{
		if (!class_exists('MmiExchange')) {
			dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
		}

		$fkActioncomm = self::findTrace($db, $action, (string) ($object->email_msgid ?? ''));
		// Le trigger de l'agenda (passé avant) a déjà vidé $object->actionmsg après avoir créé l'événement :
		// le corps est alors celui de l'événement. Sans trace (réglage coupé), actionmsg est intact.
		$body = null;
		if (empty($object->actionmsg) && $fkActioncomm > 0) {
			$res = $db->query('SELECT note FROM '.$db->prefix().'actioncomm WHERE id = '.((int) $fkActioncomm));
			$obj = $res ? $db->fetch_object($res) : null;
			$body = $obj ? (string) $obj->note : '';
		}
		$data = self::buildData($object, $user, dol_now(), $fkActioncomm, $body);
		if ($data === null) {
			return 0;
		}
		$exchange = new MmiExchange($db);
		$id = $exchange->record($data, $user);
		if ($id <= 0) {
			dol_syslog('MmiExchangesNativeMail::capture '.$action.' : '.$exchange->error, LOG_WARNING);
			return -1;
		}
		// L'événement existe (trace active, ou réglage passé à « non » mais pas encore appliqué) : il ne
		// garde jamais le corps, qui est dans l'échange.
		if ($fkActioncomm > 0) {
			self::shortenTrace($db, $fkActioncomm, $id, $user);
		}
		// Réglage « trace » changé par l'interrupteur ajax de la configuration : appliqué ici au plus tard.
		if (!getDolGlobalInt('MMIEXCHANGES_AGENDA_TRACE', 1)) {
			self::syncTraceSetting($db);
		}

		return $id;
	}

	/**
	 * Événement d'agenda créé par le cœur pour cet envoi (même Message-ID, même code), ou 0.
	 * Le trigger de l'agenda (priorité 50) passe avant celui du module (99) : l'événement existe déjà.
	 *
	 * @param  DoliDB $db     Base
	 * @param  string $action Code du trigger
	 * @param  string $msgid  Message-ID
	 * @return int
	 */
	public static function findTrace($db, $action, $msgid)
	{
		if ($msgid === '') {
			return 0;
		}
		$sql = 'SELECT id FROM '.$db->prefix()."actioncomm WHERE email_msgid = '".$db->escape($msgid)."'";
		$sql .= " AND code = '".$db->escape('AC_'.$action)."' ORDER BY id DESC";
		$sql .= $db->plimit(1, 0);
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? (int) $obj->id : 0;
	}

	/**
	 * Trace courte : vide le corps de l'événement d'agenda (méthode native ActionComm::update, sans
	 * trigger), seulement si le corps de l'échange est bien enregistré. L'événement reste (date, objet,
	 * code, Message-ID, liens) : seul le texte part dans l'échange.
	 *
	 * @param  DoliDB $db           Base
	 * @param  int    $fkActioncomm Événement
	 * @param  int    $fkExchange   Échange
	 * @param  User   $user         Utilisateur
	 * @return int                  1 si allégé, 0 si laissé tel quel, <0 si erreur
	 */
	public static function shortenTrace($db, $fkActioncomm, $fkExchange, $user)
	{
		global $langs;

		$resql = $db->query('SELECT LENGTH(body_text) AS n FROM '.$db->prefix().'mmiexchanges_body WHERE fk_exchange = '.((int) $fkExchange));
		$obj = $resql ? $db->fetch_object($resql) : null;
		require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
		$ac = new ActionComm($db);
		if ($ac->fetch($fkActioncomm) <= 0) {
			return -1;
		}
		// Corps absent de l'échange (message vide…) : on ne touche à rien, rien ne se perd.
		if (!$obj || (int) $obj->n <= 0) {
			return trim(strip_tags((string) $ac->note_private)) === '' ? 1 : 0;
		}
		if (is_object($langs)) {
			$langs->load('mmiexchanges@mmiexchanges');
		}
		$note = is_object($langs) ? $langs->transnoentities(self::NOTE_PLACEHOLDER, (int) $fkExchange) : self::NOTE_PLACEHOLDER;
		if ($note === self::NOTE_PLACEHOLDER) {
			// Fichier de langue absent : la trace renvoie quand même vers l'échange.
			$note = 'Contenu de l\'email dans l\'onglet Échanges (échange n° '.((int) $fkExchange).').';
		}
		$ac->note_private = $note;
		$res = $ac->update($user, 1);

		return $res > 0 ? 1 : -1;
	}

	/**
	 * Codes des traces d'envoi de l'agenda (c_action_trigger : *_SENTBYMAIL).
	 *
	 * @param  DoliDB $db Base
	 * @return string[]   Codes de trigger (PROPAL_SENTBYMAIL…)
	 */
	public static function traceCodes($db)
	{
		$codes = array();
		$resql = $db->query('SELECT code FROM '.$db->prefix()."c_action_trigger WHERE code LIKE '%\\_SENTBYMAIL' ORDER BY code");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$codes[] = $obj->code;
		}

		return $codes;
	}

	/**
	 * Applique le réglage MMIEXCHANGES_AGENDA_TRACE aux réglages natifs de l'agenda :
	 * - à non : les MAIN_AGENDA_ACTIONAUTO_*_SENTBYMAIL actifs sont coupés et mémorisés ;
	 * - à oui : ceux qu'on avait coupés sont rétablis (et seulement ceux-là).
	 * Idempotent ; appelé par la page de configuration et à l'activation du module.
	 *
	 * @param  DoliDB $db Base
	 * @return int        Nombre de réglages natifs modifiés
	 */
	public static function syncTraceSetting($db)
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$on = getDolGlobalInt('MMIEXCHANGES_AGENDA_TRACE', 1) > 0;
		$stored = array_filter(explode(',', getDolGlobalString(self::DISABLED_STORE)));
		$n = 0;
		if (!$on) {
			foreach (self::traceCodes($db) as $code) {
				$const = 'MAIN_AGENDA_ACTIONAUTO_'.$code;
				if (getDolGlobalString($const)) {
					dolibarr_del_const($db, $const, $conf->entity);
					$stored[] = $code;
					$n++;
				}
			}
			dolibarr_set_const($db, self::DISABLED_STORE, implode(',', array_unique($stored)), 'chaine', 0, '', $conf->entity);
		} elseif ($stored) {
			foreach ($stored as $code) {
				dolibarr_set_const($db, 'MAIN_AGENDA_ACTIONAUTO_'.$code, '1', 'chaine', 0, '', $conf->entity);
				$n++;
			}
			dolibarr_del_const($db, self::DISABLED_STORE, $conf->entity);
		}

		return $n;
	}
}
