<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangestab.class.php
 * \ingroup mmiexchanges
 * \brief   Onglet « Échanges » des fiches (RM4070) : description des fiches, conditions d'affichage,
 *          lecture des filtres. Aucune requête ici : la lecture passe par MmiExchangeReader.
 *
 * Coexistence avec mmimail : tant que mmimail n'écrit pas dans les tables communes (RM4072), il
 * porte son propre onglet « Échanges » (exchanges.php de mmimail). Pour ne pas afficher deux
 * onglets du même nom, celui de mmiexchanges est masqué quand mmimail est actif, sauf réglage
 * MMIEXCHANGES_TAB_WITH_MMIMAIL. Les lignes que mmimail fournit par le hook `addExchangeRows`
 * (contexte `mmiexchangestab`) s'affichent alors aussi dans cet onglet.
 */
class MmiExchangesTab
{
	/** Contexte du hook d'extension (même nom que le socle d'origine dans mmimail) */
	const HOOK_CONTEXT = 'mmiexchangestab';

	/** Taille de page par défaut */
	const PAGE_SIZE = 50;

	/**
	 * Fiches qui portent l'onglet : clé du réglage MMIEXCHANGES_TAB_OBJECTS => description.
	 * element : type de lien dans mmiexchanges_link ; tab : type d'onglet Dolibarr ;
	 * class/file/lib/head/banner/picto/label : en-tête standard ; feature/share/feature2/keyfield :
	 * arguments de restrictedArea().
	 */
	const OBJECTS = array(
		'thirdparty' => array(
			'element' => 'societe', 'tab' => 'thirdparty',
			'class' => 'Societe', 'file' => '/societe/class/societe.class.php',
			'lib' => '/core/lib/company.lib.php', 'head' => 'societe_prepare_head',
			'picto' => 'company', 'banner' => 'socid', 'label' => 'ThirdParty',
			'feature' => 'societe', 'share' => '&societe', 'feature2' => '', 'keyfield' => 'fk_soc',
		),
		'contact' => array(
			'element' => 'socpeople', 'tab' => 'contact',
			'class' => 'Contact', 'file' => '/contact/class/contact.class.php',
			'lib' => '/core/lib/contact.lib.php', 'head' => 'contact_prepare_head',
			'picto' => 'contact', 'banner' => 'id', 'label' => 'Contact',
			'feature' => 'contact', 'share' => 'socpeople&societe', 'feature2' => '', 'keyfield' => '',
		),
		'project' => array(
			'element' => 'projet', 'tab' => 'project',
			'class' => 'Project', 'file' => '/projet/class/project.class.php',
			'lib' => '/core/lib/project.lib.php', 'head' => 'project_prepare_head',
			'picto' => 'project', 'banner' => 'ref', 'label' => 'Project',
			'feature' => 'projet', 'share' => 'projet&project', 'feature2' => '', 'keyfield' => 'fk_soc',
		),
		'propal' => array(
			'element' => 'propal', 'tab' => 'propal',
			'class' => 'Propal', 'file' => '/comm/propal/class/propal.class.php',
			'lib' => '/core/lib/propal.lib.php', 'head' => 'propal_prepare_head',
			'picto' => 'propal', 'banner' => 'ref', 'label' => 'Proposal',
			'feature' => 'propal', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
		),
		'order' => array(
			'element' => 'commande', 'tab' => 'order',
			'class' => 'Commande', 'file' => '/commande/class/commande.class.php',
			'lib' => '/core/lib/order.lib.php', 'head' => 'commande_prepare_head',
			'picto' => 'order', 'banner' => 'ref', 'label' => 'Order',
			'feature' => 'commande', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
		),
		'invoice' => array(
			'element' => 'facture', 'tab' => 'invoice',
			'class' => 'Facture', 'file' => '/compta/facture/class/facture.class.php',
			'lib' => '/core/lib/invoice.lib.php', 'head' => 'facture_prepare_head',
			'picto' => 'bill', 'banner' => 'ref', 'label' => 'Bill',
			'feature' => 'facture', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
		),
	);

	/**
	 * Objets vers lesquels on peut rattacher un échange à la main, depuis le tiers de l'échange :
	 * element => table, colonne de référence.
	 */
	const ATTACH_TARGETS = array(
		'projet' => array('table' => 'projet', 'ref' => 'ref', 'label' => 'Project'),
		'propal' => array('table' => 'propal', 'ref' => 'ref', 'label' => 'Proposal'),
		'commande' => array('table' => 'commande', 'ref' => 'ref', 'label' => 'Order'),
		'facture' => array('table' => 'facture', 'ref' => 'ref', 'label' => 'Bill'),
		'socpeople' => array('table' => 'socpeople', 'ref' => 'lastname', 'label' => 'Contact'),
	);

	/** Pictogrammes des canaux */
	const CHANNEL_ICONS = array('email' => '✉', 'call' => '📞', 'sms' => '💬', 'whatsapp' => '🟢', 'other' => '•');

	/**
	 * Clé de réglage (thirdparty, contact…) d'un type d'élément (societe, socpeople…), ou ''.
	 *
	 * @param  string $element Type d'élément
	 * @return string
	 */
	public static function keyOfElement($element)
	{
		foreach (self::OBJECTS as $key => $def) {
			if ($def['element'] === $element) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * Clés des fiches qui affichent l'onglet, lues dans le réglage (liste séparée par des virgules).
	 *
	 * @param  string $setting Valeur de MMIEXCHANGES_TAB_OBJECTS
	 * @return string[]
	 */
	public static function enabledKeys($setting)
	{
		$keys = array();
		foreach (preg_split('/[\s,;]+/', (string) $setting) as $k) {
			$k = strtolower(trim($k));
			if ($k !== '' && isset(self::OBJECTS[$k]) && !in_array($k, $keys, true)) {
				$keys[] = $k;
			}
		}

		return $keys;
	}

	/**
	 * Condition d'affichage de l'onglet d'une fiche, évaluée par Dolibarr (verifCond, chaîne simple) :
	 * droit de lecture, fiche cochée dans le réglage, et pas de double onglet avec mmimail.
	 *
	 * @param  string $key Clé de fiche (thirdparty, contact…)
	 * @return string
	 */
	public static function tabCondition($key)
	{
		return '$user->hasRight("mmiexchanges", "read")'
			// dol_eval (mode 1) refuse le point, les crochets et « ( » qui ne suit pas un nom de fonction :
			// d'où in_array + explode plutôt qu'une regex ou une concaténation.
			.' && in_array("'.$key.'", explode(",", str_replace(" ", "", getDolGlobalString("MMIEXCHANGES_TAB_OBJECTS"))))'
			.' && (getDolGlobalInt("MMIEXCHANGES_TAB_WITH_MMIMAIL") || !isModEnabled("mmimail"))';
	}

	/**
	 * Déclarations d'onglets pour le descripteur du module.
	 *
	 * @return array
	 */
	public static function tabsForDescriptor()
	{
		$tabs = array();
		foreach (self::OBJECTS as $key => $def) {
			$tabs[] = array('data' => $def['tab'].':+mmiexchanges:MMIExchangesTabTitle:mmiexchanges@mmiexchanges:'
				.self::tabCondition($key)
				.':/mmiexchanges/exchanges.php?objecttype='.$def['element'].'&id=__ID__');
		}

		return $tabs;
	}

	/**
	 * Filtres de l'onglet à partir des paramètres de la requête (valeurs déjà lues par GETPOST).
	 *
	 * @param  array $in 'channel', 'direction', 'category', 'date_from', 'date_to' (timestamps ou '')
	 * @return array     Filtres pour MmiExchangeReader::listFor()
	 */
	public static function filtersFromInput(array $in)
	{
		$filters = array();
		foreach (array('channel' => MmiExchange::CHANNELS, 'direction' => MmiExchange::DIRECTIONS, 'category' => MmiExchange::CATEGORIES) as $k => $allowed) {
			if (!empty($in[$k]) && in_array($in[$k], $allowed, true)) {
				$filters[$k] = $in[$k];
			}
		}
		foreach (array('date_from', 'date_to') as $k) {
			if (!empty($in[$k]) && is_numeric($in[$k]) && (int) $in[$k] > 0) {
				$filters[$k] = (int) $in[$k];
			}
		}

		return $filters;
	}

	/**
	 * Liens des échanges affichés, en une requête : fk_exchange => liste (element_type, fk_element, origin).
	 *
	 * @param  DoliDB $db  Base
	 * @param  int[]  $ids Échanges
	 * @return array
	 */
	public static function linksFor($db, array $ids)
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));
		$out = array();
		if (!$ids) {
			return $out;
		}
		$sql = 'SELECT fk_exchange, element_type, fk_element, origin FROM '.$db->prefix().'mmiexchanges_link';
		$sql .= ' WHERE fk_exchange IN ('.implode(',', $ids).') ORDER BY fk_exchange, element_type, fk_element';
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$out[(int) $obj->fk_exchange][] = array('element_type' => $obj->element_type, 'fk_element' => (int) $obj->fk_element, 'origin' => $obj->origin);
		}

		return $out;
	}

	/**
	 * Objets d'un tiers vers lesquels rattacher un échange à la main (projets, devis, commandes,
	 * factures, contacts), filtrés par les droits de l'utilisateur (MmiExchangeReader::allowedIds).
	 *
	 * @param  DoliDB            $db     Base
	 * @param  MmiExchangeReader $reader Lecteur (droits)
	 * @param  int               $socId  Tiers
	 * @param  int               $max    Nombre maximal par type
	 * @return array                     element => array(id => libellé)
	 */
	public static function attachTargets($db, $reader, $socId, $max = 50)
	{
		$out = array();
		$socId = (int) $socId;
		if ($socId <= 0) {
			return $out;
		}
		foreach (self::ATTACH_TARGETS as $element => $def) {
			$cols = $element === 'socpeople' ? 't.rowid, t.lastname, t.firstname' : 't.rowid, t.'.$def['ref'];
			$sql = 'SELECT '.$cols.' FROM '.$db->prefix().$def['table'].' AS t WHERE t.fk_soc = '.$socId;
			$sql .= ' ORDER BY t.rowid DESC'.$db->plimit((int) $max, 0);
			$resql = $db->query($sql);
			$labels = array();
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$labels[(int) $obj->rowid] = $element === 'socpeople' ? trim($obj->firstname.' '.$obj->lastname) : $obj->{$def['ref']};
			}
			$allowed = $labels ? $reader->allowedIds($element, array_keys($labels)) : array();
			foreach ($labels as $id => $label) {
				if (in_array($id, $allowed, true)) {
					$out[$element][$id] = $label;
				}
			}
		}

		return $out;
	}

	/**
	 * Fusionne les lignes des échanges et celles du hook `addExchangeRows`, du plus récent au plus ancien.
	 *
	 * @param  array $exchanges Lignes de MmiExchangeReader::listFor() (clé date_exchange)
	 * @param  array $hookRows  Lignes du hook (clé date)
	 * @return array            Lignes avec 'kind' = 'exchange' ou 'hook' et 'ts'
	 */
	public static function mergeRows(array $exchanges, array $hookRows)
	{
		$rows = array();
		foreach ($exchanges as $r) {
			$r['kind'] = 'exchange';
			$r['ts'] = (int) ($r['date_exchange'] ?? 0);
			$rows[] = $r;
		}
		foreach ($hookRows as $r) {
			if (!is_array($r) || empty($r['date'])) {
				continue;
			}
			$r['kind'] = 'hook';
			$r['ts'] = (int) $r['date'];
			$rows[] = $r;
		}
		usort($rows, function ($a, $b) {
			return $b['ts'] <=> $a['ts'];
		});

		return $rows;
	}
}
