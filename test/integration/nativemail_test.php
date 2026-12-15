<?php
/* Test d'intégration de la capture des envois natifs (RM4071), sur une base Dolibarr de DÉVELOPPEMENT.
 * Simule un envoi de devis SANS envoyer d'email : on pose sur l'objet les champs que pose
 * core/actions_sendmails.inc.php, puis on lance le trigger de l'agenda (trace) et celui du module,
 * directement (pas call_trigger : d'autres modules réagiraient à PROPAL_SENTBYMAIL). Vérifie l'échange,
 * la trace courte, le critère des relances mmicrm, l'idempotence, la fusion avec une copie IMAP,
 * le réglage trace oui/non, puis supprime tout ce qu'il a créé.
 *
 * php8.3 test/integration/nativemail_test.php [--host=<HTTP_HOST du conf.php>]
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
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/triggers/interface_50_modAgenda_ActionsAuto.class.php';

$langs = new Translate('', $conf);
$langs->setDefaultLang('fr_FR');
$admin = new User($db);
$res = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
$admin->fetch((int) $db->fetch_object($res)->rowid);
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
$admin->clearrights();
$admin->getrights();
// Classes de CE dépôt (et non d'une autre copie du module)
require_once dirname(__DIR__, 2).'/class/mmiexchange.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangereader.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangesnativemail.class.php';
require_once dirname(__DIR__, 2).'/core/triggers/interface_99_modMMIExchanges_MMIExchangesTriggers.class.php';
$langs->load('mmiexchanges@mmiexchanges');

// ── Données : tiers, contact, devis ──────────────────────────────────────────
$tag = 'rm4071-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$soc = new Societe($db);
$soc->name = 'TEST ENVOI '.$tag;
$soc->email = 'env-'.$tag.'@exemple.test';
$soc->client = 0;
$idS = $soc->create($admin);
$ctc = new Contact($db);
$ctc->lastname = 'Destinataire '.$tag;
$ctc->email = 'dest-'.$tag.'@exemple.test';
$ctc->socid = $idS;
$idC = $ctc->create($admin);
$propal = new Propal($db);
$propal->socid = $idS;
$propal->date = dol_now();
$propal->duree_validite = 15;
$idP = $propal->create($admin) > 0 ? $propal->id : 0;
check('tiers, contact et devis créés', $idS > 0 && $idC > 0 && $idP > 0);
$propal->fetch($idP);
$propal->fetch_thirdparty();

// Champs posés par core/actions_sendmails.inc.php avant le trigger (aucun email réel)
$msgid = '1734000000.SMTPs-dolibarr-'.$tag.'@exemple.test';
$body = '<p>Bonjour,<br>voici votre devis '.$tag.'.</p>';
$propal->socid = $idS;
$propal->sendtoid = array($idC);
$propal->actiontypecode = 'AC_OTH_AUTO';
$propal->actionmsg = $body;
$propal->actionmsg2 = 'Devis envoyé par email';
$propal->trackid = 'pro'.$idP;
$propal->email_msgid = $msgid;
$propal->email_from = 'Expéditeur <exp-'.$tag.'@exemple.test>';
$propal->email_to = $ctc->email;
$propal->email_subject = 'Votre devis '.$tag;

// ── 1. Trace de l'agenda (trigger du cœur, comme à l'envoi) ──────────────────
$savedAuto = $conf->global->MAIN_AGENDA_ACTIONAUTO_PROPAL_SENTBYMAIL ?? null;
$conf->global->MAIN_AGENDA_ACTIONAUTO_PROPAL_SENTBYMAIL = 1;
$agenda = new InterfaceActionsAuto($db);
$agenda->runTrigger('PROPAL_SENTBYMAIL', $propal, $admin, $langs, $conf);
$fkAc = MmiExchangesNativeMail::findTrace($db, 'PROPAL_SENTBYMAIL', $msgid);
check('trace d\'agenda créée par le cœur (AC_PROPAL_SENTBYMAIL)', $fkAc > 0);

// ── 2. Trigger du module : l'échange ─────────────────────────────────────────
$trig = new InterfaceMMIExchangesTriggers($db);
$trig->runTrigger('PROPAL_SENTBYMAIL', $propal, $admin, $langs, $conf);
$x = new MmiExchange($db);
$idE = $x->fetchIdByExtRef($conf->entity, 'email', $msgid);
check('échange créé, référence = Message-ID', $idE > 0);
$x->fetch($idE);
$x->fetchLinks();
$x->fetchParticipants();
check('échange : email sortant, fournisseur core, objet', $x->channel === 'email' && $x->direction === 'out' && $x->provider === 'core' && $x->subject === 'Votre devis '.$tag);
check('échange relié à la trace d\'agenda', (int) $x->fk_actioncomm === $fkAc);
$lk = array();
foreach ($x->links as $l) {
	$lk[] = $l['element_type'].':'.$l['fk_element'].':'.$l['origin'];
}
check('liens : devis, tiers, contact (origine fournisseur)', in_array('propal:'.$idP.':provider', $lk, true) && in_array('societe:'.$idS.':provider', $lk, true) && in_array('socpeople:'.$idC.':provider', $lk, true));
$bodyRow = $db->fetch_object($db->query('SELECT body_text FROM '.$db->prefix().'mmiexchanges_body WHERE fk_exchange = '.((int) $idE)));
check('corps enregistré dans l\'échange, sans balises', $bodyRow && strpos($bodyRow->body_text, 'voici votre devis') !== false && strpos($bodyRow->body_text, '<') === false);

// ── 3. Trace courte : événement gardé, corps vidé ────────────────────────────
$ac = new ActionComm($db);
$ac->fetch($fkAc);
check('événement gardé : code, devis, Message-ID', $ac->code === 'AC_PROPAL_SENTBYMAIL' && (int) $ac->fk_element === $idP && $ac->email_msgid === $msgid);
check('événement : corps remplacé par le renvoi vers l\'échange', strpos((string) $ac->note_private, 'voici votre devis') === false && strpos((string) $ac->note_private, (string) $idE) !== false);
// Critère des relances mmicrm (mmi_crm_relance::propal_relance_valid_between_days, days_lastemail = 0)
$sql = 'SELECT d.rowid FROM '.$db->prefix().'propal d LEFT JOIN '.$db->prefix().'actioncomm am'
	.' ON am.code = "AC_PROPAL_SENTBYMAIL" AND am.elementtype="propal" AND am.fk_element=d.rowid AND DATEDIFF(am.datec, NOW()) >= -0'
	.' WHERE d.rowid = '.((int) $idP).' AND am.id IS NOT NULL';
check('relances mmicrm : le devis reste vu comme « relancé aujourd\'hui »', $db->num_rows($db->query($sql)) === 1);

// ── 4. Idempotence et fusion avec la copie lue par IMAP ──────────────────────
$trig->runTrigger('PROPAL_SENTBYMAIL', $propal, $admin, $langs, $conf);
$n = $db->fetch_object($db->query('SELECT COUNT(*) AS n FROM '.$db->prefix()."mmiexchanges_exchange WHERE ext_ref = '".$db->escape($msgid)."'"))->n;
check('trigger rejoué : toujours un seul échange', (int) $n === 1);
$y = new MmiExchange($db);
$idImap = $y->record(array('channel' => 'email', 'direction' => 'out', 'date' => dol_now(), 'ext_ref' => '<'.$msgid.'>', 'provider' => 'mmimail',
	'subject' => 'Votre devis '.$tag, 'participants' => array(array('role' => 'to', 'value' => $ctc->email))), $admin);
check('copie « Envoyés » lue par IMAP : fusionnée dans le même échange', $idImap === $idE);

// ── 5. Onglet : visible depuis le devis ──────────────────────────────────────
$reader = new MmiExchangeReader($db, $admin);
$rows = $reader->listFor('propal', $idP);
check('onglet du devis : l\'envoi y figure', count($rows) === 1 && $rows[0]['id'] === $idE);

// ── 6. Réglage trace oui / non ───────────────────────────────────────────────
$before = array();
foreach (MmiExchangesNativeMail::traceCodes($db) as $code) {
	$before[$code] = getDolGlobalString('MAIN_AGENDA_ACTIONAUTO_'.$code);
}
$savedTrace = getDolGlobalString('MMIEXCHANGES_AGENDA_TRACE', '1');
dolibarr_set_const($db, 'MMIEXCHANGES_AGENDA_TRACE', '0', 'chaine', 0, '', $conf->entity);
$cut = MmiExchangesNativeMail::syncTraceSetting($db);
$stillOn = 0;
foreach (array_keys($before) as $code) {
	$stillOn += getDolGlobalString('MAIN_AGENDA_ACTIONAUTO_'.$code) ? 1 : 0;
}
check('trace à « non » : traces natives *_SENTBYMAIL coupées ('.$cut.')', $stillOn === 0 && $cut === count(array_filter($before)));
check('trace à « non » : appliquer deux fois ne change rien', MmiExchangesNativeMail::syncTraceSetting($db) === 0);
dolibarr_set_const($db, 'MMIEXCHANGES_AGENDA_TRACE', '1', 'chaine', 0, '', $conf->entity);
MmiExchangesNativeMail::syncTraceSetting($db);
$after = array();
foreach (array_keys($before) as $code) {
	$after[$code] = getDolGlobalString('MAIN_AGENDA_ACTIONAUTO_'.$code);
}
check('trace à « oui » : exactement les mêmes traces rétablies', array_map('boolval', $after) === array_map('boolval', $before));
dolibarr_set_const($db, 'MMIEXCHANGES_AGENDA_TRACE', $savedTrace, 'chaine', 0, '', $conf->entity);

// ── Nettoyage ────────────────────────────────────────────────────────────────
$p = $db->prefix();
$db->query("DELETE FROM {$p}mmiexchanges_link WHERE fk_exchange = ".((int) $idE));
$db->query("DELETE FROM {$p}mmiexchanges_participant WHERE fk_exchange = ".((int) $idE));
$db->query("DELETE FROM {$p}mmiexchanges_body WHERE fk_exchange = ".((int) $idE));
$db->query("DELETE FROM {$p}mmiexchanges_exchange WHERE rowid = ".((int) $idE));
$addr = "value LIKE '%".$db->escape($tag)."@exemple.test'";
$db->query("DELETE FROM {$p}mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM {$p}mmiexchanges_address WHERE $addr) AS t)");
$db->query("DELETE FROM {$p}mmiexchanges_address WHERE $addr");
if ($fkAc > 0) {
	$acDel = new ActionComm($db);
	$acDel->fetch($fkAc);
	$acDel->delete(1);
}
$propal->delete($admin);
$ctc->delete($admin);
$soc->delete($idS, $admin);
if ($savedAuto === null) {
	unset($conf->global->MAIN_AGENDA_ACTIONAUTO_PROPAL_SENTBYMAIL);
} else {
	$conf->global->MAIN_AGENDA_ACTIONAUTO_PROPAL_SENTBYMAIL = $savedAuto;
}
$left = $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}mmiexchanges_exchange WHERE ext_ref LIKE '%".$db->escape($tag)."%'"))->n
	+ $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}actioncomm WHERE email_msgid = '".$db->escape($msgid)."'"))->n
	+ $db->fetch_object($db->query("SELECT COUNT(*) AS n FROM {$p}societe WHERE nom LIKE '%".$db->escape($tag)."'"))->n;
check('nettoyage : plus aucune trace', (int) $left === 0);
if (!$wasActive) {
	unActivateModule('modMMIExchanges');
}

echo $fails ? "$fails échec(s)\n" : "Tout est vert\n";
exit($fails ? 1 : 0);
