<?php
/* Test d'intégration de la reprise de l'agenda (RM4073), sur une base Dolibarr de DÉVELOPPEMENT.
 * Crée ses propres événements d'agenda (aucun email envoyé), et ne reprend QUE ceux-là (after-id +
 * limite) : les vrais événements de la base ne sont jamais importés ni vidés. Parcours : inventaire →
 * import à blanc → import → relance (idempotent) → purge à blanc → purge → nettoyage complet.
 *
 * php8.3 test/integration/agendaimport_test.php [--host=<HTTP_HOST du conf.php>]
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
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';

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
function one($sql)
{
	global $db;
	$r = $db->query($sql);
	return $r ? $db->fetch_object($r) : null;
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
// Classes de CE dépôt, sauf si Dolibarr les a déjà chargées depuis custom/mmiexchanges (même code
// attendu : lancer le test depuis la copie que Dolibarr charge, cf. README des tests).
foreach (array('MmiExchange' => 'mmiexchange', 'MmiExchangesNativeMail' => 'mmiexchangesnativemail', 'MmiExchangesAgendaImport' => 'mmiexchangesagendaimport') as $cls => $file) {
	if (!class_exists($cls)) {
		require_once dirname(__DIR__, 2).'/class/'.$file.'.class.php';
	}
}
$langs->load('mmiexchanges@mmiexchanges');
$p = $db->prefix();

// ── Données ─────────────────────────────────────────────────────────────────
$tag = 'rm4073-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$soc = new Societe($db);
$soc->name = 'TEST REPRISE '.$tag;
$soc->client = 0;
$idS = $soc->create($admin);
$proj = new Project($db);
$proj->ref = 'PJ-'.$tag;
$proj->title = 'Projet '.$tag;
$proj->socid = $idS;
$proj->statut = 1;
$idPj = $proj->create($admin);
$propal = new Propal($db);
$propal->socid = $idS;
$propal->fk_project = $idPj;
$propal->date = dol_now();
$propal->duree_validite = 15;
$idPr = $propal->create($admin) > 0 ? $propal->id : 0;
check('tiers, projet, devis de test créés', $idS > 0 && $idPj > 0 && $idPr > 0);

$maxBefore = (int) one("SELECT COALESCE(MAX(id), 0) AS m FROM {$p}actioncomm")->m;
function mkEvent($code, $label, $note, $fields)
{
	global $db, $admin, $idS;
	$ac = new ActionComm($db);
	$ac->type_code = ($code === 'AC_TEL') ? 'AC_TEL' : 'AC_OTH_AUTO';
	$ac->code = $code;
	$ac->label = $label;
	$ac->note_private = $note;
	$ac->datep = dol_now() - 86400;
	$ac->percentage = -1;
	$ac->userownerid = $admin->id;
	$ac->socid = $idS;
	foreach ($fields as $k => $v) {
		$ac->$k = $v;
	}
	return $ac->create($admin, 1);
}
$noteOld = "Auteur: test<br>\nÉmetteur: Vendeur &lt;vendeur-$tag@exemple.test&gt;<br>\nDestinataire(s): Client A &lt;a-$tag@exemple.test&gt;, b-$tag@exemple.test<br>\n"
	."Copie à: c-$tag@exemple.test<br>\nObjet du mail: Devis $tag<br>\nCorps du message:<br>\n<p>Bonjour,<br>voici le devis $tag.</p>";
$e1 = mkEvent('AC_PROPAL_SENTBYMAIL', 'Devis envoyé', $noteOld, array('email_msgid' => "<1734.$tag@exemple.test>", 'fk_project' => $idPj, 'fk_element' => $idPr, 'elementtype' => 'propal'));
$noteRel = "Email sent by Vendeur &lt;vendeur-$tag@exemple.test&gt; to a-$tag@exemple.test<br>\nEmail subject: Relance $tag<br>\nEmail body:<br>\n<p>Votre offre expire $tag.</p>";
$e2 = mkEvent('AC_PROPAL_SENTBYMAIL', 'Relance', $noteRel, array('fk_element' => $idPr, 'elementtype' => 'propal'));
$e3 = mkEvent('AC_TEL', 'Appel téléphonique sortant', 'note appel '.$tag, array());
$e4 = mkEvent('AC_COMPANY_SENTBYMAIL', 'Email tiers', '<p>Corps v19 '.$tag.'</p>', array('email_msgid' => "v19.$tag@exemple.test", 'email_from' => "Vendeur <vendeur-$tag@exemple.test>", 'email_to' => "a-$tag@exemple.test", 'email_subject' => 'Sujet v19 '.$tag, 'fk_element' => $idS, 'elementtype' => 'societe'));
check('4 événements de test (3 emails, 1 appel)', $e1 > 0 && $e2 > 0 && $e3 > 0 && $e4 > 0);
$ours = array($e1, $e2, $e4);
$exCount = function () use ($p, $e1, $e2, $e3, $e4) {
	return (int) one("SELECT COUNT(*) AS n FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm IN ($e1,$e2,$e3,$e4)")->n;
};

$imp = new MmiExchangesAgendaImport($db);
$imp->batch = 2; // plusieurs lots même sur 3 événements

// ── Inventaire ──────────────────────────────────────────────────────────────
$t0 = microtime(true);
$sv = $imp->survey(array('email'));
$surveyTime = round(microtime(true) - $t0, 2);
$y = (int) date('Y', dol_now() - 86400);
check('inventaire : année courante comptée, au moins nos 3 emails à reprendre', isset($sv['email'][$y]) && $sv['email'][$y]['to_import'] >= 3);
echo "    (inventaire de toute la base : ".$surveyTime." s)\n";

// ── Import à blanc ──────────────────────────────────────────────────────────
$imp->dryRun = true;
$st = $imp->import('email', $admin, array('after_id' => $maxBefore), 10);
check('import à blanc : 3 emails lus (l\'appel exclu), rien écrit', $st['read'] === 3 && $exCount() === 0);

// ── Import ──────────────────────────────────────────────────────────────────
$imp->dryRun = false;
$st = $imp->import('email', $admin, array('after_id' => $maxBefore), 10);
check('import : 3 échanges créés, aucun échec', $st['created'] === 3 && $st['failed'] === 0 && $exCount() === 3);
$x1 = one("SELECT * FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm = $e1");
check('échange 1 : Message-ID sans chevrons, sortant, fournisseur agenda', $x1 && $x1->ext_ref === "1734.$tag@exemple.test" && $x1->direction === 'out' && $x1->provider === 'agenda');
check('échange 1 : objet tiré de la note', $x1 && $x1->subject === "Devis $tag");
$b1 = one("SELECT body_text FROM {$p}mmiexchanges_body WHERE fk_exchange = ".((int) $x1->rowid));
check('échange 1 : corps sans en-têtes', $b1 && strpos($b1->body_text, "voici le devis $tag") !== false && strpos($b1->body_text, 'Objet du mail') === false);
$roles = array();
$r = $db->query("SELECT role, COUNT(*) n FROM {$p}mmiexchanges_participant WHERE fk_exchange = ".((int) $x1->rowid).' GROUP BY role');
while ($o = $db->fetch_object($r)) {
	$roles[$o->role] = (int) $o->n;
}
ksort($roles);
check('échange 1 : 1 expéditeur, 2 destinataires, 1 copie', $roles === array('cc' => 1, 'from' => 1, 'to' => 2));
$links = array();
$r = $db->query("SELECT element_type, fk_element FROM {$p}mmiexchanges_link WHERE fk_exchange = ".((int) $x1->rowid)." AND origin = 'agenda' ORDER BY element_type");
while ($o = $db->fetch_object($r)) {
	$links[] = $o->element_type.':'.$o->fk_element;
}
check('échange 1 : liens agenda vers devis, projet et tiers', $links === array('projet:'.$idPj, 'propal:'.$idPr, 'societe:'.$idS));
$x2 = one("SELECT * FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm = $e2");
check('échange 2 (sans Message-ID) : clé de repli agenda', $x2 && $x2->ext_ref === 'agenda:'.((int) $conf->entity).':'.$e2 && $x2->subject === "Relance $tag");
$x4 = one("SELECT * FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm = $e4");
check('échange 4 (v19) : colonnes email_* reprises', $x4 && $x4->subject === "Sujet v19 $tag");
check('appel : pas repris (canal V2 non demandé)', (int) one("SELECT COUNT(*) n FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm = $e3")->n === 0);

// ── Relance : idempotent ────────────────────────────────────────────────────
$st = $imp->import('email', $admin, array('after_id' => $maxBefore), 10);
check('relance : plus rien à reprendre', $st['read'] === 0 && $exCount() === 3);

// ── Purge à blanc ───────────────────────────────────────────────────────────
$noteOf = function ($id) use ($p) {
	return (string) one("SELECT note FROM {$p}actioncomm WHERE id = ".((int) $id))->note;
};
$imp->dryRun = true;
$pg = $imp->purgeNotes($admin, 10, $maxBefore);
check('purge à blanc : 3 notes à vider, rien écrit', $pg['purged'] === 3 && $noteOf($e1) === $noteOld);

// ── Purge ───────────────────────────────────────────────────────────────────
$imp->dryRun = false;
$pg = $imp->purgeNotes($admin, 10, $maxBefore);
check('purge : 3 notes vidées, aucun échec', $pg['purged'] === 3 && $pg['failed'] === 0);
$n1 = $noteOf($e1);
check('purge : la note renvoie vers l\'échange', strpos($n1, (string) $x1->rowid) !== false && strpos($n1, 'voici le devis') === false);
$ev = one("SELECT code, email_msgid, fk_element, elementtype FROM {$p}actioncomm WHERE id = $e1");
check('purge : l\'événement reste (code, Message-ID, devis) — critère des relances mmicrm intact', $ev && $ev->code === 'AC_PROPAL_SENTBYMAIL' && $ev->email_msgid === "<1734.$tag@exemple.test>" && (int) $ev->fk_element === $idPr && $ev->elementtype === 'propal');
check('purge : l\'appel n\'est pas touché', $noteOf($e3) === 'note appel '.$tag);
$pg = $imp->purgeNotes($admin, 10, $maxBefore);
check('purge relancée : plus rien à vider', $pg['read'] === 0);

// ── Script CLI : canal V2 refusé sans option ───────────────────────────────
$php = PHP_BINARY;
$out = array();
$rc = 0;
exec(escapeshellarg($php).' -d xdebug.mode=off '.escapeshellarg(dirname(__DIR__, 2).'/scripts/mmiexchanges_import_agenda.php').' --import --channel=call --host='.escapeshellarg($_SERVER['HTTP_HOST']).' 2>&1', $out, $rc);
check('script : --channel=call refusé sans --allow-v2-channels', $rc === 2 && strpos(implode("\n", $out), 'allow-v2-channels') !== false);
$out = array();
exec(escapeshellarg($php).' -d xdebug.mode=off '.escapeshellarg(dirname(__DIR__, 2).'/scripts/mmiexchanges_import_agenda.php').' --import --after-id='.((int) $maxBefore).' --limit=10 --host='.escapeshellarg($_SERVER['HTTP_HOST']).' 2>&1', $out, $rc);
check('script : simulation d\'import sans rien à reprendre', $rc === 0 && strpos(implode("\n", $out), 'SIMULATION email : lus 0') !== false);

// ── Nettoyage ───────────────────────────────────────────────────────────────
$ids = array();
$r = $db->query("SELECT rowid FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm IN ($e1,$e2,$e3,$e4)");
while ($o = $db->fetch_object($r)) {
	$ids[] = (int) $o->rowid;
}
if ($ids) {
	$in = implode(',', $ids);
	foreach (array('link', 'participant', 'body') as $t) {
		$db->query("DELETE FROM {$p}mmiexchanges_$t WHERE fk_exchange IN ($in)");
	}
	$db->query("DELETE FROM {$p}mmiexchanges_conversation WHERE rowid IN (SELECT fk_conversation FROM (SELECT fk_conversation FROM {$p}mmiexchanges_exchange WHERE rowid IN ($in) AND fk_conversation IS NOT NULL) AS t)");
	$db->query("DELETE FROM {$p}mmiexchanges_exchange WHERE rowid IN ($in)");
}
$addr = "value LIKE '%".$db->escape($tag)."@exemple.test'";
$db->query("DELETE FROM {$p}mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM {$p}mmiexchanges_address WHERE $addr) AS t)");
$db->query("DELETE FROM {$p}mmiexchanges_address WHERE $addr");
foreach (array($e1, $e2, $e3, $e4) as $id) {
	$ac = new ActionComm($db);
	if ($ac->fetch($id) > 0) {
		$ac->delete(1);
	}
}
$propal->fetch($idPr);
$propal->delete($admin);
$proj->fetch($idPj);
$proj->delete($admin, 1);
$soc->delete($idS, $admin);
$left = (int) one("SELECT COUNT(*) n FROM {$p}actioncomm WHERE id IN ($e1,$e2,$e3,$e4)")->n
	+ (int) one("SELECT COUNT(*) n FROM {$p}mmiexchanges_exchange WHERE fk_actioncomm IN ($e1,$e2,$e3,$e4)")->n
	+ (int) one("SELECT COUNT(*) n FROM {$p}mmiexchanges_address WHERE $addr")->n
	+ (int) one("SELECT COUNT(*) n FROM {$p}societe WHERE nom LIKE '%".$db->escape($tag)."'")->n
	+ (int) one("SELECT COUNT(*) n FROM {$p}projet WHERE ref = 'PJ-".$db->escape($tag)."'")->n;
check('nettoyage : plus aucune trace', $left === 0);
if (!$wasActive) {
	unActivateModule('modMMIExchanges');
}

echo $fails ? "$fails échec(s)\n" : "Tout est vert\n";
exit($fails ? 1 : 0);
