<?php
/* Tests unitaires (sans base) des cibles des liens d'échanges (RM4275).
 * php test/unit/targets_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchangetargets.class.php');

/** Base factice : la table « commande » contient 1 et 2 ; « ticket » n'existe pas. */
class FakeTargetsDb
{
	public $queries = array();
	private $rows = array();
	public function prefix()
	{
		return 'llx_';
	}
	public function query($sql)
	{
		$this->queries[] = $sql;
		if (strpos($sql, 'llx_ticket ') !== false) {
			return false;
		}
		$have = strpos($sql, 'llx_commande ') !== false ? array(1, 2) : (strpos($sql, 'llx_socpeople ') !== false ? array(7) : array());
		preg_match('/IN \(([0-9,]+)\)/', $sql, $m);
		$this->rows = array();
		foreach (explode(',', $m[1]) as $id) {
			if (in_array((int) $id, $have, true)) {
				$this->rows[] = (object) array('rowid' => (int) $id);
			}
		}
		return true;
	}
	public function fetch_object($r)
	{
		return array_shift($this->rows) ?: null;
	}
}

$T = 'MmiExchangeTargets';
check('trigger de suppression d\'un document', $T::typeForDeleteTrigger('ORDER_DELETE') === 'commande');
check('trigger de suppression d\'une commande fournisseur', $T::typeForDeleteTrigger('ORDER_SUPPLIER_DELETE') === 'order_supplier');
check('trigger hors sujet', $T::typeForDeleteTrigger('ORDER_VALIDATE') === '');
check('chaque trigger vise un type connu', !array_diff(array_values($T::DELETE_TRIGGERS), array_keys($T::TABLES)));
foreach (array('PROPAL_DELETE', 'ORDER_DELETE', 'BILL_DELETE', 'ORDER_SUPPLIER_DELETE', 'SHIPPING_DELETE', 'TICKET_DELETE', 'PROJECT_DELETE', 'COMPANY_DELETE', 'CONTACT_DELETE', 'USER_DELETE') as $a) {
	check('couvert : '.$a, $T::typeForDeleteTrigger($a) !== '');
}

$db = new FakeTargetsDb();
$links = array(
	array('element_type' => 'commande', 'fk_element' => 1, 'origin' => 'manuel'),
	array('element_type' => 'commande', 'fk_element' => 3, 'origin' => 'provider'),
	array('element_type' => 'socpeople', 'fk_element' => 7),
	array('element_type' => 'socpeople', 'fk_element' => 8),
	array('element_type' => 'ticket', 'fk_element' => 5),
	array('element_type' => 'inconnu', 'fk_element' => 9),
);
$f = $T::filterExisting($db, $links);
check('cibles existantes gardées', count($f['kept']) === 4);
check('orphelins écartés : commande 3, contact 8', count($f['dropped']) === 2 && $f['dropped'][0]['fk_element'] === 3 && $f['dropped'][1]['fk_element'] === 8);
check('table absente : on garde (on ne sait pas juger)', in_array(array('element_type' => 'ticket', 'fk_element' => 5), $f['kept'], true));
check('type inconnu : gardé', in_array(array('element_type' => 'inconnu', 'fk_element' => 9), $f['kept'], true));
check('autres clés du lien conservées', $f['kept'][0]['origin'] === 'manuel');
check('une requête par type vérifiable', count($db->queries) === 3);

$trig = file_get_contents(dirname(__DIR__, 2).'/core/triggers/interface_99_modMMIExchanges_MMIExchangesTriggers.class.php');
check('trigger : suppression non soumise au réglage de recalcul', strpos($trig, 'typeForDeleteTrigger') < strpos($trig, 'MMIEXCHANGES_RELINK_ON_CHANGE'));
$rel = file_get_contents(dirname(__DIR__, 2).'/class/mmiexchangerelink.class.php');
preg_match('/function forgetRecord.*?\n\t}/s', $rel, $m);
check('forgetRecord : toutes origines (plus de filtre DERIVED_ORIGINS)', strpos($m[0], 'DERIVED_ORIGINS') === false);

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
