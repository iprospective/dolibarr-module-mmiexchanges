<?php
/* Test d'intégration de l'onglet « Échanges » (RM4070), sur une base Dolibarr de DÉVELOPPEMENT.
 * Vérifie avec le vrai verifCond() les conditions d'affichage des onglets, les cibles de rattachement
 * (droits), le rattachement et le détachement manuels, les liens affichés, puis supprime tout ce qu'il
 * a créé et désactive le module s'il ne l'était pas. N'envoie rien.
 *
 * php8.3 test/integration/tab_test.php [--host=<HTTP_HOST du conf.php>]
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('host::'));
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

$langs = new Translate('', $conf);
$langs->setDefaultLang('fr_FR');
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

$wasActive = (bool) getDolGlobalInt('MAIN_MODULE_MMIEXCHANGES');
$act = activateModule('modMMIExchanges', 1, 1);
check('module actif', empty($act['errors']));
$conf->modules['mmiexchanges'] = 'mmiexchanges';
if (!isset($conf->mmiexchanges) || !is_object($conf->mmiexchanges)) {
	$conf->mmiexchanges = new stdClass();
}
$conf->mmiexchanges->enabled = 1;
// Droits rechargés : ceux du module viennent d'être créés par l'activation.
$admin->clearrights();
$admin->getrights();
require_once dirname(__DIR__, 2).'/class/mmiexchange.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangereader.class.php';
if (!class_exists('MmiExchangesTab')) {
	require_once dirname(__DIR__, 2).'/class/mmiexchangestab.class.php';
}

// ── Conditions d'affichage, évaluées par le cœur (verifCond) ──────────────────
$saved = array();
foreach (array('MMIEXCHANGES_TAB_OBJECTS', 'MMIEXCHANGES_TAB_WITH_MMIMAIL') as $k) {
	$saved[$k] = $conf->global->$k ?? null;
}
$mmimailOn = isModEnabled('mmimail');
$conf->global->MMIEXCHANGES_TAB_OBJECTS = 'thirdparty,propal';
$conf->global->MMIEXCHANGES_TAB_WITH_MMIMAIL = 1;
$GLOBALS['user'] = $admin;
check('verifCond : onglet tiers affiché (réglage, droit)', verifCond(MmiExchangesTab::tabCondition('thirdparty')));
if (!verifCond(MmiExchangesTab::tabCondition('thirdparty'))) {
	echo '    dol_eval : '.var_export(dol_eval(MmiExchangesTab::tabCondition('thirdparty'), 1, 0, '1'), true).' droit='.var_export($admin->hasRight('mmiexchanges', 'read'), true)."\n";
}
check('verifCond : onglet contact masqué (absent du réglage)', !verifCond(MmiExchangesTab::tabCondition('contact')));
$conf->global->MMIEXCHANGES_TAB_WITH_MMIMAIL = 0;
check('verifCond : avec mmimail '.($mmimailOn ? 'actif, onglet masqué' : 'inactif, onglet affiché'),
	verifCond(MmiExchangesTab::tabCondition('thirdparty')) === !$mmimailOn);
foreach ($saved as $k => $v) {
	$conf->global->$k = $v;
}

// ── Données : tiers, contact, deux devis (cibles), un échange ─────────────────
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
$tag = 'rm4070-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$soc = new Societe($db);
$soc->name = 'TEST TAB '.$tag;
$soc->email = 'tab-'.$tag.'@exemple.test';
$soc->client = 0;
$idS = $soc->create($admin);
$ctc = new Contact($db);
$ctc->lastname = 'Contact '.$tag;
$ctc->email = 'ct-'.$tag.'@exemple.test';
$ctc->socid = $idS;
$idC = $ctc->create($admin);
$propals = array();
foreach (array(1, 2) as $n) {
	$p = new Propal($db);
	$p->socid = $idS;
	$p->date = dol_now();
	$p->duree_validite = 15;
	$propals[$n] = $p->create($admin) > 0 ? $p->id : 0;
	if (!$propals[$n]) {
		echo '    devis : '.$p->error.' '.implode(' ', (array) $p->errors)."\n";
	}
}
check('tiers, contact et 2 devis créés', $idS > 0 && $idC > 0 && $propals[1] > 0 && $propals[2] > 0);

$x = new MmiExchange($db);
$idE = $x->record(array('channel' => 'email', 'direction' => 'in', 'date' => dol_now() - 3600, 'ext_ref' => '<'.$tag.'@exemple.test>',
	'provider' => 'test', 'subject' => 'Question '.$tag, 'body_text' => 'corps',
	'participants' => array(array('role' => 'from', 'value' => $soc->email))), $admin);
check('échange enregistré, rattaché au tiers par l\'adresse', $idE > 0);

$reader = new MmiExchangeReader($db, $admin);
$rows = $reader->listFor('societe', $idS);
check('onglet tiers : l\'échange est listé', count($rows) === 1 && $rows[0]['id'] === $idE);

// ── Cibles de rattachement ───────────────────────────────────────────────────
$targets = MmiExchangesTab::attachTargets($db, $reader, $idS);
check('cibles : les 2 devis et le contact du tiers', isset($targets['propal'][$propals[1]], $targets['propal'][$propals[2]], $targets['socpeople'][$idC]));
check('cibles : aucun tiers étranger', empty(array_diff(array_keys($targets['propal'] ?? array()), $propals)));

// ── Rattacher à la main, puis détacher ───────────────────────────────────────
check('rattacher au devis 1 (manuel)', $x->addLink($idE, 'propal', $propals[1], MmiExchange::ORIGIN_MANUAL, $admin) === 1);
check('rattacher deux fois : déjà présent', $x->addLink($idE, 'propal', $propals[1], MmiExchange::ORIGIN_MANUAL, $admin) === 0);
check('onglet devis 1 : l\'échange y apparaît', count($reader->listFor('propal', $propals[1])) === 1);
check('onglet devis 2 : rien', count($reader->listFor('propal', $propals[2])) === 0);
$links = MmiExchangesTab::linksFor($db, array($idE));
$origins = array();
foreach ($links[$idE] ?? array() as $l) {
	$origins[$l['element_type'].':'.$l['fk_element']] = $l['origin'];
}
check('liens affichés : tiers (correspondant) et devis 1 (manuel)', ($origins['societe:'.$idS] ?? '') === 'sender' && ($origins['propal:'.$propals[1]] ?? '') === 'manuel');
check('détacher le tiers : refusé (lien non manuel)', $x->removeManualLink($idE, 'societe', $idS, $admin) === 0);
check('détacher le devis 1 : fait', $x->removeManualLink($idE, 'propal', $propals[1], $admin) === 1);
check('onglet devis 1 : plus rien', count($reader->listFor('propal', $propals[1])) === 0);
check('onglet tiers : toujours là', count($reader->listFor('societe', $idS)) === 1);

// ── Nettoyage ────────────────────────────────────────────────────────────────
$p = $db->prefix();
$db->query("DELETE FROM {$p}mmiexchanges_link WHERE fk_exchange = ".((int) $idE));
$db->query("DELETE FROM {$p}mmiexchanges_participant WHERE fk_exchange = ".((int) $idE));
$db->query("DELETE FROM {$p}mmiexchanges_body WHERE fk_exchange = ".((int) $idE));
$db->query("DELETE FROM {$p}mmiexchanges_exchange WHERE rowid = ".((int) $idE));
$addr = "value IN ('".$db->escape($soc->email)."', '".$db->escape($ctc->email)."')";
$db->query("DELETE FROM {$p}mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM {$p}mmiexchanges_address WHERE $addr) AS t)");
$db->query("DELETE FROM {$p}mmiexchanges_address WHERE $addr");
foreach ($propals as $pid) {
	if ($pid > 0) {
		$pp = new Propal($db);
		$pp->fetch($pid);
		$pp->delete($admin);
	}
}
$ctc->delete($admin);
$soc->delete($idS, $admin);
$left = $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}mmiexchanges_exchange WHERE ext_ref LIKE '%".$db->escape($tag)."%'"))->n
	+ $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}societe WHERE nom LIKE '%".$db->escape($tag)."'"))->n
	+ $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}propal WHERE fk_soc = ".((int) $idS)))->n;
check('nettoyage : plus aucune trace', (int) $left === 0);
if (!$wasActive) {
	unActivateModule('modMMIExchanges');
}

echo $fails ? "$fails échec(s)\n" : "Tout est vert\n";
exit($fails ? 1 : 0);
