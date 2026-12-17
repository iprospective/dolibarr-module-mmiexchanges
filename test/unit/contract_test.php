<?php
/* Test de contrat (sans base) de l'API figée de mmiexchanges (RM4242, API.md).
 * Verrouille signatures, constantes et règles de validation : un échec signifie une rupture de l'API
 * documentée, à traiter par une version majeure et une note aux fournisseurs (mmimail…).
 * php test/unit/contract_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
dol_include_once('/mmiexchanges/class/mmiexchangereader.class.php');

/** Signature d'une méthode : noms des paramètres, et défauts des paramètres facultatifs. */
function sig($class, $method)
{
	$out = array();
	foreach ((new ReflectionMethod($class, $method))->getParameters() as $p) {
		$out[] = $p->getName().($p->isOptional() ? '='.var_export($p->getDefaultValue(), true) : '');
	}
	return implode(', ', $out);
}

// Version
check('API_VERSION 1.x', version_compare(MmiExchange::API_VERSION, '1.0', '>=') && version_compare(MmiExchange::API_VERSION, '2.0', '<'));

// Signatures figées
$expected = array(
	array('MmiExchange', 'record', 'data, user, notrigger=0'),
	array('MmiExchange', 'addLink', 'id, elementType, fkElement, origin, user'),
	array('MmiExchange', 'removeLinks', 'id, origins, user'),
	array('MmiExchange', 'removeManualLink', 'id, elementType, fkElement, user'),
	array('MmiExchange', 'setStatus', 'id, status, user'),
	array('MmiExchange', 'fetchIdByExtRef', 'entity, channel, extRef'),
	array('MmiExchange', 'isValidOrigin', 'origin'),
	array('MmiExchangeAddress', 'normalize', "kind, value, country=''"),
	array('MmiExchangeAddress', 'resolve', "kind, value, displayName='', relink=false"),
	array('MmiExchangeReader', '__construct', 'db, user'),
	array('MmiExchangeReader', 'listFor', "elementType, fkElement, filters=array (\n), limit=50, offset=0"),
	array('MmiExchangeReader', 'lastFor', 'elementType, ids, direction=NULL'),
	array('MmiExchangeReader', 'existsSince', "elementType, fkElement, date, direction=NULL, filters=array (\n)"),
	array('MmiExchangeReader', 'countFor', 'elementType, ids, channel=NULL, since=NULL'),
);
foreach ($expected as $e) {
	list($c, $m, $s) = $e;
	$got = sig($c, $m);
	check('signature '.$c.'::'.$m.'('.str_replace("\n", '', $s).')', $got === $s);
}
check('normalize() et isValidOrigin() statiques', (new ReflectionMethod('MmiExchangeAddress', 'normalize'))->isStatic() && (new ReflectionMethod('MmiExchange', 'isValidOrigin'))->isStatic());

// Constantes
check('canaux', MmiExchange::CHANNELS === array('email', 'call', 'sms', 'whatsapp', 'other'));
check('sens', MmiExchange::DIRECTIONS === array('in', 'out'));
check('rôles', MmiExchange::ROLES === array('from', 'to', 'cc', 'bcc'));
check('catégories', MmiExchange::CATEGORIES === array('normal', 'auto', 'bulk'));
check('origine manuelle = manuel', MmiExchange::ORIGIN_MANUAL === 'manuel');
foreach (array('provider', 'manuel', 'sender', 'recipient', 'domain', 'thread', 'trackid', 'ref', 'reference', 'actioncomm', 'agenda', 'rule', 'test') as $o) {
	check('origine connue « '.$o.' » (matched_by de mmimail compris)', in_array($o, MmiExchange::ORIGINS, true) && MmiExchange::isValidOrigin($o));
}
check('hook des échanges privés', MmiExchangeReader::HOOK_CONTEXT === 'mmiexchangesreader');
check('limite de lecture 500', MmiExchangeReader::MAX_LIMIT === 500);

// Origines : tout jeton [a-z_]{1,16}, connu ou non
check('origine inconnue mais valide acceptée', MmiExchange::isValidOrigin('my_provider'));
foreach (array('', 'Manuel', 'sender-x', 'a b', str_repeat('a', 17), 'ré', null) as $bad) {
	check('origine refusée : '.var_export($bad, true), !MmiExchange::isValidOrigin($bad));
}
$err = '';
$base = array('channel' => 'email', 'direction' => 'in', 'date' => time(), 'ext_ref' => '<x@y>');
$d = MmiExchange::prepareData($base + array('links' => array(array('element_type' => 'propal', 'fk_element' => 3))), $err);
check('lien sans origine = provider', $d && $d['links'][0]['origin'] === 'provider');
$d = MmiExchange::prepareData($base + array('links' => array(array('element_type' => 'propal', 'fk_element' => 3, 'origin' => 'rule'))), $err);
check('origine mmimail « rule » reportée telle quelle', $d && $d['links'][0]['origin'] === 'rule');
$d = MmiExchange::prepareData($base + array('links' => array(array('element_type' => 'propal', 'fk_element' => 3, 'origin' => 'Bad-Origin'))), $err);
check('origine invalide : record() refuse (-1, « Bad origin »)', $d === false && strpos($err, 'Bad origin') === 0);

// Référence externe : chevrons retirés, casse conservée
check('ext_ref email : chevrons retirés, casse conservée', MmiExchange::normalizeExtRef('email', ' <AbC@Host.Example> ') === 'AbC@Host.Example');

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
