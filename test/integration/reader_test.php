<?php
/* Test d'intégration des lectures (RM4074), sur une base Dolibarr de DÉVELOPPEMENT.
 * Crée deux tiers, un contact, un utilisateur limité, des échanges (MmiExchange::record), vérifie les
 * lectures et les droits, mesure les plans (EXPLAIN), puis supprime tout ce qu'il a créé et désactive
 * le module s'il ne l'était pas. N'envoie rien.
 *
 * php8.3 test/integration/reader_test.php [--host=<HTTP_HOST du conf.php>] [--explain]
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('host::', 'explain'));
define('NOSESSION', '1');
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
define('NOLOGIN', 1);
$_SERVER['HTTP_HOST'] = $opts['host'] ?? 'localhost';
require dirname(__DIR__, 4).'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/translate.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';

$langs = new Translate('', $conf);
$langs->setDefaultLang('fr_FR');
$hookmanager = new HookManager($db);
$admin = new User($db);
$res = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
$admin->fetch((int) $db->fetch_object($res)->rowid);
$admin->getrights();
$user = $admin;

$fails = 0;
function check($label, $condition)
{
	global $fails;
	echo ($condition ? 'OK  ' : 'KO  ').$label."\n";
	if (!$condition) {
		$fails++;
	}
}

// Module et classes (celles de ce dépôt, pas d'une autre copie)
$wasActive = (bool) getDolGlobalInt('MAIN_MODULE_MMIEXCHANGES');
$act = activateModule('modMMIExchanges', 1, 1);
check('module actif', empty($act['errors']));
// Le $conf de ce processus a été chargé avant l'activation : on le complète comme le ferait la page suivante.
$conf->modules['mmiexchanges'] = 'mmiexchanges';
if (!isset($conf->mmiexchanges) || !is_object($conf->mmiexchanges)) {
	$conf->mmiexchanges = new stdClass();
}
$conf->mmiexchanges->enabled = 1;
require_once dirname(__DIR__, 2).'/class/mmiexchange.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangereader.class.php';

// Données : tiers A (avec contact) et tiers B, utilisateur limité commercial de A seulement
$tag = 'rm4074-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$socA = new Societe($db);
$socA->name = 'TEST A '.$tag;
$socA->email = 'a-'.$tag.'@exemple.test';
$socA->client = 0;
$idA = $socA->create($admin);
$socB = new Societe($db);
$socB->name = 'TEST B '.$tag;
$socB->email = 'b-'.$tag.'@exemple.test';
$socB->client = 0;
$idB = $socB->create($admin);
$ctc = new Contact($db);
$ctc->lastname = 'Contact '.$tag;
$ctc->email = 'c-'.$tag.'@exemple.test';
$ctc->socid = $idA;
$idC = $ctc->create($admin);
check('tiers A, tiers B, contact de A créés', $idA > 0 && $idB > 0 && $idC > 0);

$lim = new User($db);
$lim->login = 'test'.str_replace('-', '', $tag);
$lim->lastname = 'Limité '.$tag;
$lim->email = 'u-'.$tag.'@exemple.test';
$idU = $lim->create($admin);
check('utilisateur limité créé', $idU > 0);
$lim->addrights(0, 'mmiexchanges', 'read');
$lim->addrights(0, 'societe', 'lire');
$lim->addrights(0, 'societe', 'contact');
$db->query('INSERT INTO '.$db->prefix().'societe_commerciaux (fk_soc, fk_user) VALUES ('.((int) $idA).', '.((int) $idU).')');
$lim = new User($db);
$lim->fetch($idU);
$lim->getrights();
check('utilisateur limité : read sans readall ni « voir tous les tiers »',
	$lim->hasRight('mmiexchanges', 'read') && !$lim->hasRight('mmiexchanges', 'readall') && !$lim->hasRight('societe', 'client', 'voir'));

// Échanges : A (3, dont 1 privé et 1 sortant), contact de A (1 SMS), B (1)
$now = dol_now();
$ids = array();
$mk = function ($ref, $channel, $dir, $age, $to, $private = 0, $cat = 'normal') use ($admin, $db, &$ids, $now) {
	$x = new MmiExchange($db);
	$id = $x->record(array('channel' => $channel, 'direction' => $dir, 'date' => $now - $age, 'ext_ref' => $ref,
		'provider' => 'test', 'subject' => 'S '.$ref, 'body_text' => 'corps', 'is_private' => $private, 'category' => $cat,
		'participants' => array(array('role' => $dir === 'in' ? 'from' : 'to', 'value' => $to))), $admin);
	$ids[$ref] = $id;
	return $id;
};
$mk('a1-'.$tag, 'email', 'in', 5 * 86400, $socA->email);
$mk('a2-'.$tag, 'email', 'out', 3 * 86400, $socA->email);
$mk('a3-'.$tag, 'email', 'in', 2 * 86400, $socA->email, 1);
$mk('c1-'.$tag, 'sms', 'in', 1 * 86400, $ctc->email);
$mk('b1-'.$tag, 'email', 'in', 4 * 86400, $socB->email);
$mk('a4-'.$tag, 'email', 'in', 6 * 86400, $socA->email, 0, 'auto');
check('6 échanges enregistrés', count(array_filter($ids)) === 6);

// Lectures en administrateur (readall)
$r = new MmiExchangeReader($db, $admin);
$list = $r->listFor('societe', $idA);
$refs = array_map(function ($l) {
	return explode('-', $l['ext_ref'])[0];
}, $list);
check('listFor tiers A : A + contact, privé compris, du plus récent au plus ancien', $refs === array('c1', 'a3', 'a2', 'a1', 'a4'));
check('listFor filtre canal sms', count($r->listFor('societe', $idA, array('channel' => 'sms'))) === 1);
check('listFor filtre sens sortant', count($r->listFor('societe', $idA, array('direction' => 'out'))) === 1);
check('listFor filtre catégorie normal', count($r->listFor('societe', $idA, array('category' => 'normal'))) === 4);
check('listFor limite et décalage', count($r->listFor('societe', $idA, array(), 2)) === 2 && explode('-', $r->listFor('societe', $idA, array(), 1, 1)[0]['ext_ref'])[0] === 'a3');
check('listFor contact seul', count($r->listFor('socpeople', $idC)) === 1);

$last = $r->lastFor('societe', array($idA, $idB, 999999999));
check('lastFor multi-fiches : A et B, fiche inconnue absente', isset($last[$idA], $last[$idB]) && !isset($last[999999999]));
check('lastFor A = a3 (le plus récent lié au tiers)', $last[$idA]['fk_exchange'] === $ids['a3-'.$tag] && $last[$idA]['direction'] === 'in');
$lastOut = $r->lastFor('societe', array($idA, $idB), 'out');
check('lastFor sortant : A seul', isset($lastOut[$idA]) && !isset($lastOut[$idB]) && $lastOut[$idA]['fk_exchange'] === $ids['a2-'.$tag]);

check('existsSince : entrant depuis 2,5 j sur A (inclut le contact)', $r->existsSince('societe', $idA, $now - (int) (2.5 * 86400), 'in'));
check('existsSince : sortant depuis 2 j sur A = non', !$r->existsSince('societe', $idA, $now - 2 * 86400, 'out'));
check('existsSince : B depuis 1 j = non', !$r->existsSince('societe', $idB, $now - 86400));

$cnt = $r->countFor('societe', array($idA, $idB));
check('countFor : A 4 (a1 a2 a3 a4), B 1', ($cnt[$idA] ?? 0) === 4 && ($cnt[$idB] ?? 0) === 1);
$cnt = $r->countFor('societe', array($idA), 'email', $now - 4 * 86400);
check('countFor canal + depuis : A 2 (a2, a3)', ($cnt[$idA] ?? 0) === 2);

// Lectures en utilisateur limité (read, commercial de A seulement)
$rl = new MmiExchangeReader($db, $lim);
$refs = array_map(function ($l) {
	return explode('-', $l['ext_ref'])[0];
}, $rl->listFor('societe', $idA));
check('limité : tiers A visible, sans l\'échange privé', $refs === array('c1', 'a2', 'a1', 'a4'));
check('limité : tiers B (pas son client) invisible', $rl->listFor('societe', $idB) === array());
$last = $rl->lastFor('societe', array($idA, $idB));
check('limité : lastFor A = a2 (privé écarté), B absent', isset($last[$idA]) && $last[$idA]['fk_exchange'] === $ids['a2-'.$tag] && !isset($last[$idB]));
$cnt = $rl->countFor('societe', array($idA, $idB));
check('limité : countFor A 3 (privé non compté), B absent', ($cnt[$idA] ?? 0) === 3 && !isset($cnt[$idB]));
check('limité : projet sans droit projet = rien', $rl->listFor('projet', 1) === array());

// Autorisation fournisseur d'un privé (hook canReadExchanges)
class ActionsTestReader
{
	public $results = array();
	public static $allow = array();

	public function canReadExchanges($parameters, &$object, &$action, $hookmanager)
	{
		$this->results = array('allowed' => array_values(array_intersect(array_keys($parameters['exchanges']), self::$allow)));
		return 0;
	}
}
ActionsTestReader::$allow = array($ids['a3-'.$tag]);
$hookmanager->initHooks(array(MmiExchangeReader::HOOK_CONTEXT));
$hookmanager->hooks[MmiExchangeReader::HOOK_CONTEXT]['testreader'] = new ActionsTestReader();
$refs = array_map(function ($l) {
	return explode('-', $l['ext_ref'])[0];
}, $rl->listFor('societe', $idA));
check('limité + fournisseur qui autorise a3 : privé visible', $refs === array('c1', 'a3', 'a2', 'a1', 'a4'));
$last = $rl->lastFor('societe', array($idA));
check('limité + fournisseur : lastFor A = a3', $last[$idA]['fk_exchange'] === $ids['a3-'.$tag]);
ActionsTestReader::$allow = array();
$last = $rl->lastFor('societe', array($idA));
check('limité + fournisseur qui refuse : lastFor A = a2', $last[$idA]['fk_exchange'] === $ids['a2-'.$tag]);
unset($hookmanager->hooks[MmiExchangeReader::HOOK_CONTEXT]['testreader']);

// Sans droit read : rien
$none = new User($db);
$none->fetch($idU);
$db->query('DELETE FROM '.$db->prefix().'user_rights WHERE fk_user = '.((int) $idU)." AND fk_id IN (SELECT id FROM ".$db->prefix()."rights_def WHERE module = 'mmiexchanges')");
$none->clearrights();
$none->getrights();
check('sans droit read : aucune lecture', (new MmiExchangeReader($db, $none))->listFor('societe', $idA) === array());

// Plans
if (isset($opts['explain'])) {
	$p = $db->prefix();
	$plans = array(
		'listFor' => "SELECT e.rowid FROM {$p}mmiexchanges_exchange AS e WHERE e.rowid IN (SELECT l.fk_exchange FROM {$p}mmiexchanges_link AS l WHERE (l.element_type = 'societe' AND l.fk_element = $idA)) AND e.entity = 1 ORDER BY e.date_exchange DESC LIMIT 50",
		'lastFor' => "SELECT l.fk_element, l.fk_exchange FROM {$p}mmiexchanges_link AS l WHERE l.element_type = 'societe' AND l.fk_element IN ($idA,$idB) ORDER BY l.fk_element, l.date_exchange DESC LIMIT 10000",
		'existsSince' => "SELECT e.rowid FROM {$p}mmiexchanges_exchange AS e WHERE e.rowid IN (SELECT l.fk_exchange FROM {$p}mmiexchanges_link AS l WHERE (l.element_type = 'societe' AND l.fk_element = $idA) AND l.direction IN ('in') AND l.date_exchange > '2026-01-01') LIMIT 1",
		'countFor' => "SELECT l.fk_element, COUNT(DISTINCT l.fk_exchange) FROM {$p}mmiexchanges_link AS l INNER JOIN {$p}mmiexchanges_exchange AS e ON e.rowid = l.fk_exchange WHERE l.element_type = 'societe' AND l.fk_element IN ($idA,$idB) AND e.is_private = 0 GROUP BY l.fk_element",
	);
	foreach ($plans as $name => $sql) {
		$resql = $db->query('EXPLAIN '.$sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			echo '    EXPLAIN '.$name.' : table='.$o->table.' type='.$o->type.' key='.($o->key ?: '-').' rows='.$o->rows.' extra='.($o->Extra ?: '-')."\n";
		}
	}
}

// Nettoyage
$list = implode(',', array_filter($ids));
$p = $db->prefix();
$db->query("DELETE FROM {$p}mmiexchanges_link WHERE fk_exchange IN ($list)");
$db->query("DELETE FROM {$p}mmiexchanges_participant WHERE fk_exchange IN ($list)");
$db->query("DELETE FROM {$p}mmiexchanges_body WHERE fk_exchange IN ($list)");
$db->query("DELETE FROM {$p}mmiexchanges_exchange WHERE rowid IN ($list)");
$addr = "value IN ('".$db->escape($socA->email)."', '".$db->escape($socB->email)."', '".$db->escape($ctc->email)."')";
$db->query("DELETE FROM {$p}mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM {$p}mmiexchanges_address WHERE $addr) AS t)");
$db->query("DELETE FROM {$p}mmiexchanges_address WHERE $addr");
$db->query("DELETE FROM {$p}societe_commerciaux WHERE fk_user = ".((int) $idU));
$uDel = new User($db);
$uDel->fetch($idU);
$uDel->delete($admin);
$ctc->delete($admin);
$socA->delete($idA, $admin);
$socB->delete($idB, $admin);
$left = $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}mmiexchanges_exchange WHERE ext_ref LIKE '%".$db->escape($tag)."'"))->n
	+ $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}societe WHERE nom LIKE '%".$db->escape($tag)."'"))->n
	+ $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}user WHERE rowid = ".((int) $idU)))->n;
check('nettoyage : plus aucune trace', (int) $left === 0);
if (!$wasActive) {
	unActivateModule('modMMIExchanges');
}

echo $fails ? "$fails échec(s)\n" : "Tout est vert\n";
exit($fails ? 1 : 0);
