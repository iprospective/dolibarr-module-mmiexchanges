<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/core/triggers/interface_99_modMMIExchanges_MMIExchangesTriggers.class.php
 * \ingroup mmiexchanges
 * \brief   Triggers de mmiexchanges : capture des envois d'emails faits depuis Dolibarr (RM4071).
 *          Priorité 99 : passe après le trigger de l'agenda (50), qui a déjà créé la trace.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Triggers du module mmiexchanges.
 */
class InterfaceMMIExchangesTriggers extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'crm';
		$this->description = 'MMI Exchanges triggers (envois natifs, rattachements recalculés)';
		// Chaîne : la constante VERSIONS n'existe qu'à partir de Dolibarr 20.
		$this->version = 'dolibarr';
		$this->picto = 'logo@mmiexchanges';
	}

	/**
	 * @param string    $action Code du trigger
	 * @param Object    $object Objet concerné
	 * @param User      $user   Utilisateur
	 * @param Translate $langs  Traductions
	 * @param Conf      $conf   Configuration
	 * @return int              <0 si KO, 0 si rien fait, >0 si OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('mmiexchanges')) {
			return 0;
		}
		// Tout envoi natif : PROPAL_SENTBYMAIL, ORDER_SENTBYMAIL, BILL_SENTBYMAIL, COMPANY_SENTBYMAIL…
		if (substr($action, -11) === '_SENTBYMAIL' && is_object($object) && !empty($object->email_msgid)) {
			if (!class_exists('MmiExchangesNativeMail')) {
				dol_include_once('/mmiexchanges/class/mmiexchangesnativemail.class.php');
			}
			// Une erreur de capture ne doit jamais bloquer l'envoi (déjà parti) : journalisée, pas remontée.
			try {
				MmiExchangesNativeMail::capture($this->db, $action, $object, $user);
			} catch (\Throwable $e) {
				dol_syslog('mmiexchanges '.$action.' : '.get_class($e).' '.$e->getMessage(), LOG_ERR);
			}
			return 0;
		}

		// Une fiche ou un document supprimé : tous ses liens d'échanges partent, quelle que soit leur
		// origine, et quel que soit le réglage de recalcul (intégrité, RM4275). Jamais bloquant.
		if (!class_exists('MmiExchangeTargets')) {
			dol_include_once('/mmiexchanges/class/mmiexchangetargets.class.php');
		}
		$deleted = MmiExchangeTargets::typeForDeleteTrigger($action);
		if ($deleted !== '' && is_object($object) && !empty($object->id)) {
			if (!class_exists('MmiExchangeRelink')) {
				dol_include_once('/mmiexchanges/class/mmiexchangerelink.class.php');
			}
			try {
				$relink = new MmiExchangeRelink($this->db);
				$relink->forgetRecord($deleted, (int) $object->id);
			} catch (\Throwable $e) {
				dol_syslog('mmiexchanges '.$action.' : '.get_class($e).' '.$e->getMessage(), LOG_ERR);
			}

			return 0;
		}

		// Une fiche change : ses rattachements sont recalculés (RM4196). Jamais bloquant.
		$records = array(
			'COMPANY_CREATE' => 'societe', 'COMPANY_MODIFY' => 'societe',
			'CONTACT_CREATE' => 'socpeople', 'CONTACT_MODIFY' => 'socpeople',
			'USER_CREATE' => 'user', 'USER_MODIFY' => 'user',
		);
		if (isset($records[$action]) && is_object($object) && !empty($object->id)
			&& getDolGlobalInt('MMIEXCHANGES_RELINK_ON_CHANGE', 1)) {
			if (!class_exists('MmiExchangeRelink')) {
				dol_include_once('/mmiexchanges/class/mmiexchangerelink.class.php');
			}
			try {
				$relink = new MmiExchangeRelink($this->db);
				$relink->relinkRecord($records[$action], (int) $object->id, MmiExchangeRelink::collectValues($records[$action], $object), (int) $user->id);
			} catch (\Throwable $e) {
				dol_syslog('mmiexchanges '.$action.' : '.get_class($e).' '.$e->getMessage(), LOG_ERR);
			}

			return 0;
		}

		return 0;
	}
}
