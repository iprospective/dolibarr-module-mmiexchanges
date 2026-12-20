<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangetargets.class.php
 * \ingroup mmiexchanges
 * \brief   Fiches et documents Dolibarr auxquels un échange se rattache (RM4275) : table de chacun,
 *          trigger de suppression, existence. Un lien est polymorphe (element_type + fk_element) :
 *          aucune clé étrangère ne peut le protéger, ce sont les triggers et la purge qui le font.
 */

/**
 * Cibles des liens d'échanges
 */
class MmiExchangeTargets
{
	/** element_type => table Dolibarr (sans préfixe) */
	const TABLES = array(
		'societe'           => 'societe',
		'socpeople'         => 'socpeople',
		'user'              => 'user',
		'projet'            => 'projet',
		'propal'            => 'propal',
		'commande'          => 'commande',
		'facture'           => 'facture',
		'order_supplier'    => 'commande_fournisseur',
		'invoice_supplier'  => 'facture_fourn',
		'supplier_proposal' => 'supplier_proposal',
		'shipping'          => 'expedition',
		'ticket'            => 'ticket',
		'contrat'           => 'contrat',
		'fichinter'         => 'fichinter',
	);

	/** Trigger de suppression => element_type des liens à retirer */
	const DELETE_TRIGGERS = array(
		'COMPANY_DELETE'           => 'societe',
		'CONTACT_DELETE'           => 'socpeople',
		'USER_DELETE'              => 'user',
		'PROJECT_DELETE'           => 'projet',
		'PROPAL_DELETE'            => 'propal',
		'ORDER_DELETE'             => 'commande',
		'BILL_DELETE'              => 'facture',
		'ORDER_SUPPLIER_DELETE'    => 'order_supplier',
		'BILL_SUPPLIER_DELETE'     => 'invoice_supplier',
		'PROPOSAL_SUPPLIER_DELETE' => 'supplier_proposal',
		'SHIPPING_DELETE'          => 'shipping',
		'TICKET_DELETE'            => 'ticket',
		'CONTRACT_DELETE'          => 'contrat',
		'FICHINTER_DELETE'         => 'fichinter',
	);

	/**
	 * element_type touché par un trigger de suppression, ou '' s'il ne nous concerne pas.
	 *
	 * @param  string $action Code du trigger
	 * @return string
	 */
	public static function typeForDeleteTrigger($action)
	{
		return self::DELETE_TRIGGERS[$action] ?? '';
	}

	/**
	 * Parmi des liens, ceux dont la cible existe encore. Un type inconnu (pas dans TABLES) est gardé :
	 * on ne sait pas vérifier, on ne jette rien. Une requête par type présent.
	 *
	 * @param  DoliDB $db    Base
	 * @param  array  $links Liens : array('element_type' => …, 'fk_element' => …) (+ autres clés gardées)
	 * @return array         array('kept' => liens, 'dropped' => liens écartés)
	 */
	public static function filterExisting($db, array $links)
	{
		$exists = self::existingKeys($db, $links);
		$kept = array();
		$dropped = array();
		foreach ($links as $l) {
			$type = (string) ($l['element_type'] ?? '');
			if (!isset(self::TABLES[$type]) || isset($exists[$type.':'.(int) ($l['fk_element'] ?? 0)])) {
				$kept[] = $l;
			} else {
				$dropped[] = $l;
			}
		}

		return array('kept' => $kept, 'dropped' => $dropped);
	}

	/**
	 * Clés « type:id » des cibles existantes parmi des liens (types connus seulement).
	 *
	 * @param  DoliDB $db    Base
	 * @param  array  $links Liens
	 * @return array         'type:id' => true
	 */
	public static function existingKeys($db, array $links)
	{
		$byType = array();
		foreach ($links as $l) {
			$type = (string) ($l['element_type'] ?? '');
			$id = (int) ($l['fk_element'] ?? 0);
			if (isset(self::TABLES[$type]) && $id > 0) {
				$byType[$type][$id] = $id;
			}
		}
		$out = array();
		foreach ($byType as $type => $ids) {
			foreach (array_chunk(array_values($ids), 1000) as $chunk) {
				$resql = $db->query('SELECT rowid FROM '.$db->prefix().self::TABLES[$type].' WHERE rowid IN ('.implode(',', $chunk).')');
				if (!$resql) {
					// Table absente (module non installé) : on ne sait pas vérifier, on garde tout
					foreach ($chunk as $id) {
						$out[$type.':'.$id] = true;
					}
					continue;
				}
				while ($o = $db->fetch_object($resql)) {
					$out[$type.':'.(int) $o->rowid] = true;
				}
			}
		}

		return $out;
	}
}
