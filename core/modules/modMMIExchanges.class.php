<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \defgroup   mmiexchanges     Module MMIExchanges
 * \brief      Tables communes des échanges avec les clients (email, appel, SMS…), tous fournisseurs.
 * \file       mmiexchanges/core/modules/modMMIExchanges.class.php
 * \ingroup    mmiexchanges
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descripteur du module MMIExchanges (RM4069 ; CDC dolibarr-dev chapitres 60 à 64).
 */
class modMMIExchanges extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;
		$this->numero = 437830;
		$this->rights_class = 'mmiexchanges';
		$this->family = 'crm';
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'MMIExchangesDescription';
		$this->descriptionlong = 'MMIExchangesDescription';
		$this->editor_name = 'iProspective';
		$this->editor_url = 'https://www.iprospective.fr';
		$this->version = '0.1.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'logo@mmiexchanges';

		$this->module_parts = array(
			// Capture des envois natifs *_SENTBYMAIL (RM4071)
			'triggers' => 1,
			'hooks' => array(),
			'moduleforexternal' => 0,
		);

		$this->dirs = array();
		$this->config_page_url = array('setup.php@mmiexchanges');

		$this->hidden = false;
		$this->depends = array('modSociete', 'modMMICommon');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('mmiexchanges@mmiexchanges');
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(19, -3);

		$this->const = array();

		// Onglet « Échanges » (RM4070) : affiché selon le réglage MMIEXCHANGES_TAB_OBJECTS, masqué quand
		// mmimail porte encore le sien (sauf MMIEXCHANGES_TAB_WITH_MMIMAIL). Conditions évaluées à l'affichage.
		if (!class_exists('MmiExchangesTab')) {
			require_once __DIR__.'/../../class/mmiexchangestab.class.php';
		}
		$this->tabs = MmiExchangesTab::tabsForDescriptor();
		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// Droits (CDC chapitre 63 § 5)
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.'01';
		$this->rights[$r][1] = 'Voir les échanges des fiches que l\'on peut voir';
		$this->rights[$r][4] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.'02';
		$this->rights[$r][1] = 'Voir tous les échanges, y compris privés';
		$this->rights[$r][4] = 'readall';
		$r++;
		$this->rights[$r][0] = $this->numero.'03';
		$this->rights[$r][1] = 'Rattacher ou détacher un échange à la main';
		$this->rights[$r][4] = 'link';
		$r++;
		$this->rights[$r][0] = $this->numero.'04';
		$this->rights[$r][1] = 'Administrer les échanges (réglages, reprise)';
		$this->rights[$r][4] = 'admin';

		$this->menu = array();
	}

	/**
	 * Activation : tables, constantes par défaut (réglages du module), droits.
	 *
	 * @param  string $options Options
	 * @return int             1 si OK, <=0 sinon
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/mmiexchanges/sql/');
		if ($result < 0) {
			return -1;
		}

		// Valeurs par défaut des réglages : source unique core/parameters.inc.php.
		$arrayofparameters = array();
		require __DIR__.'/../parameters.inc.php';
		$lib = __DIR__.'/../../../mmicommon/lib/mmi_parameters.lib.php';
		if (is_file($lib)) {
			require_once $lib;
			$this->const = mmi_parameters_merge_const($this->const, $arrayofparameters);
		} else {
			// mmicommon sans le helper de paramètres : même résultat, écrit ici.
			foreach ($arrayofparameters as $name => $param) {
				if (isset($param['default']) && (!isset($param['type']) || $param['type'] !== 'separator')) {
					$this->const[] = array($name, 'chaine', (string) $param['default'], '', 0, 'current', 0);
				}
			}
		}

		// Domaines déclarés d'un tiers (RM4196) : rattachement par domaine des correspondants sans fiche.
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		$extrafields->addExtraField('mmiexchanges_domains', 'MMIExchangesDomains', 'varchar', 200, 255, 'thirdparty', 0, 0, '', '', 1, '', 1, 'MMIExchangesDomainsHelp', '', 0, 'mmiexchanges@mmiexchanges', 'isModEnabled("mmiexchanges")');

		$this->remove($options);

		$res = $this->_init(array(), $options);
		// Trace courte des envois (D085) : applique le réglage aux réglages natifs de l'agenda.
		if ($res > 0) {
			if (!class_exists('MmiExchangesNativeMail')) {
				require_once __DIR__.'/../../class/mmiexchangesnativemail.class.php';
			}
			MmiExchangesNativeMail::syncTraceSetting($this->db);
		}

		return $res;
	}

	/**
	 * Désactivation : les tables et les données restent.
	 *
	 * @param  string $options Options
	 * @return int             1 si OK
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
