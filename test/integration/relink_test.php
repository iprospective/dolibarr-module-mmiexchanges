<?php
/* Test d'intégration du recalcul des rattachements (RM4196), sur une base Dolibarr de DÉVELOPPEMENT.
 * Réinitialise le module (extrafield des domaines), crée un tiers et un contact de test, enregistre des
 * échanges AVANT que les fiches portent les adresses, modifie les fiches et vérifie les liens recalculés
 * (email, téléphone, domaine déclaré, domaine grand public, lien manuel, suppression de fiche et de
 * document, script de recalcul, purge des orphelins RM4275), puis
 * supprime tout ce qu'il a créé. N'envoie rien.
 *
 * php8.3 test/integration/relink_test.php [--host=<HTTP_HOST du conf.php>] [--keep-module]
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('host::', 'keep-module'));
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
$user = new User($db);
$res = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
$user->fetch((int) $db->fetch_object($res)->rowid);
$user->getrights();

$fails = 0;
function check($label, $condition)
{
	global $fails;
	echo ($condition ? 'OK  ' : 'KO  ').$label."\n";
	if (!$condition) {
		$fails++;
	}
}
function count_rows($table, $where)
{
	global $db;
	$r = $db->query('SELECT COUNT(*) AS n FROM '.$db->prefix().$table.' WHERE '.$where);
	return (int) $db->fetch_object($r)->n;
}
function has_link($id, $type, $fk, $origin)
{
	return count_rows('mmiexchanges_link', 'fk_exchange = '.((int) $id)." AND element_type = '".$type."' AND fk_element = ".((int) $fk)." AND origin = '".$origin."'") === 1;
}

// 1. Module actif et réinitialisé (extrafield des domaines, triggers, réglages)
$wasActive = (bool) getDolGlobalInt('MAIN_MODULE_MMIEXCHANGES');
$act = activateModule('modMMIExchanges', 1, 1);
check('activation sans erreur', empty($act['errors']));
if (!class_exists('modMMIExchanges')) {
	dol_include_once('/mmiexchanges/core/modules/modMMIExchanges.class.php');
}
$rc = new ReflectionClass('modMMIExchanges');
$own = dirname(__DIR__, 2).'/core/modules/modMMIExchanges.class.php';
if (realpath($rc->getFileName()) === realpath($own)) {
	$mod = new modMMIExchanges($db);
	check('réinitialisation', $mod->init() > 0);
} else {
	// Plusieurs copies du module sur la machine (worktrees) : Dolibarr a chargé une autre copie. On
	// réinitialise avec CE descripteur, dans un processus à part (une classe ne se déclare qu'une fois).
	$code = '$_SERVER["HTTP_HOST"]='.var_export($_SERVER['HTTP_HOST'], true).'; define("NOSESSION",1); define("NOLOGIN",1); define("NOREQUIREMENU",1); define("NOREQUIREHTML",1); define("NOREQUIREAJAX",1);'
		.'require '.var_export(DOL_DOCUMENT_ROOT.'/master.inc.php', true).'; require_once DOL_DOCUMENT_ROOT."/core/class/translate.class.php"; require_once DOL_DOCUMENT_ROOT."/user/class/user.class.php";'
		.'$langs = new Translate("", $conf); $langs->setDefaultLang("fr_FR"); $user = new User($db); $user->fetch('.((int) $user->id).'); $user->getrights();'
		.'require '.var_export($own, true).'; $m = new modMMIExchanges($db); echo $m->init();';
	$out = shell_exec(escapeshellcmd(PHP_BINARY).' -r '.escapeshellarg($code).' 2>/dev/null');
	check('réinitialisation (descripteur de cette copie, processus à part)', substr(trim((string) $out), -1) === '1');
}
$conf->global->MAIN_MODULE_MMIEXCHANGES = 1;
$conf->mmiexchanges = new stdClass();
$conf->mmiexchanges->enabled = 1;
$conf->modules_parts['triggers']['mmiexchanges'] = '/mmiexchanges/core/triggers/';
if (!class_exists('MmiExchange')) {
	dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
}
if (!class_exists('MmiExchangeRelink')) {
	dol_include_once('/mmiexchanges/class/mmiexchangerelink.class.php');
}
if (!class_exists('MmiExchangeReader')) {
	dol_include_once('/mmiexchanges/class/mmiexchangereader.class.php');
}
if (!class_exists('MmiExchangeDomain')) {
	dol_include_once('/mmiexchanges/class/mmiexchangedomain.class.php');
}
check('extrafield des domaines repris puis supprimé (RM4300)', !MmiExchangeRelink::hasDomainField($db));
check('table des domaines déclarés', (bool) $db->query('SELECT 1 FROM '.$db->prefix().'mmiexchanges_domain LIMIT 1'));
$r = $db->query("SHOW INDEX FROM ".$db->prefix()."mmiexchanges_address WHERE Key_name = 'idx_mmiexchanges_address_domain'");
check('index (genre, domaine) des correspondants', $r && $db->num_rows($r) === 2);

// 2. Fiches SANS adresses ni numéro
$tag = 'rm4196-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$dom = $tag.'.test';
$soc = new Societe($db);
$soc->name = 'TEST '.$tag;
$soc->client = 0;
$socId = $soc->create($user);
check('tiers de test créé', $socId > 0);
$ctc = new Contact($db);
$ctc->lastname = 'Contact '.$tag;
$ctc->socid = $socId;
$ctcId = $ctc->create($user);
check('contact de test créé', $ctcId > 0);

$clientEmail = 'client@'.$dom;
$ids = array();
function rec($n, array $participants, $channel = 'email')
{
	global $db, $user, $tag, $ids;
	$x = new MmiExchange($db);
	$id = $x->record(array('channel' => $channel, 'direction' => 'in', 'date' => dol_now() - 600 + $n, 'ext_ref' => '<'.$tag.'-'.$n.'@x.test>',
		'provider' => 'test', 'subject' => 'Test '.$n, 'body_text' => 'Corps '.$n, 'status' => 'received', 'participants' => $participants), $user);
	$ids[] = $id;
	return $id;
}
$e1 = rec(1, array(array('role' => 'from', 'value' => $clientEmail), array('role' => 'to', 'value' => 'moi@exemple.test')));
check('échange 1 enregistré avant que le contact ait l\'adresse', $e1 > 0 && !has_link($e1, 'socpeople', $ctcId, 'sender'));

// 3. Ajout de l'email au contact → l'échange apparaît sur le contact et son tiers
$ctc->fetch($ctcId);
$ctc->email = $clientEmail;
check('contact modifié (trigger CONTACT_MODIFY)', $ctc->update($ctcId, $user) > 0);
check('lien déduit contact ← expéditeur', has_link($e1, 'socpeople', $ctcId, 'sender'));
check('tiers principal de l\'échange = tiers du contact', count_rows('mmiexchanges_exchange', 'rowid = '.$e1.' AND fk_soc = '.$socId) === 1);
$reader = new MmiExchangeReader($db, $user);
$onSoc = $reader->listFor('societe', $socId);
check('onglet du tiers : l\'échange apparaît (contacts inclus)', in_array($e1, array_map(function ($r) { return (int) (is_array($r) ? $r['id'] : $r->id); }, $onSoc), true));

// 4. Lien manuel, puis retrait de l'email → lien déduit retiré, manuel conservé
$m = new MmiExchange($db);
$m->addLink($e1, 'socpeople', $ctcId, 'manuel', $user);
$ctc->fetch($ctcId);
$ctc->email = '';
$ctc->update($ctcId, $user);
check('email retiré : lien déduit retiré', !has_link($e1, 'socpeople', $ctcId, 'sender'));
check('email retiré : lien manuel conservé', has_link($e1, 'socpeople', $ctcId, 'manuel'));
check('email retiré : rattachement du correspondant retiré', count_rows('mmiexchanges_address_link', "element_type = 'socpeople' AND fk_element = ".$ctcId." AND source = 'fiche'") === 0);

// 5. Téléphone ajouté au tiers → l'appel s'y rattache
$e2 = rec(2, array(array('role' => 'from', 'value' => '04 99 77 66 55')), 'call');
check('appel enregistré sans tiers', $e2 > 0 && !has_link($e2, 'societe', $socId, 'sender'));
$soc->fetch($socId);
$soc->phone = '+33 4 99 77 66 55';
check('tiers modifié (trigger COMPANY_MODIFY)', $soc->update($socId, $user) > 0);
check('téléphone ajouté : lien déduit tiers ← appelant', has_link($e2, 'societe', $socId, 'sender'));

// 6. Domaine déclaré sur le tiers → rattachement « domain » des correspondants sans fiche
$e3 = rec(3, array(array('role' => 'from', 'value' => 'inconnu@'.$dom)));
$e5 = rec(5, array(array('role' => 'from', 'value' => $tag.'@gmail.com')));
$domApi = new MmiExchangeDomain($db);
$fkDom = $domApi->add($user, 'https://www.'.$dom.'/contact', $socId, true);
check('domaine déclaré (saisie normalisée)', $fkDom > 0 && $domApi->domain === $dom);
check('domaine déclaré : lien « domain »', has_link($e3, 'societe', $socId, 'domain'));
check('domaine grand public refusé', $domApi->add($user, 'gmail.com', $socId) === -1 && $domApi->errorCode === 'public' && !has_link($e5, 'societe', $socId, 'domain'));
$conf->global->MMIEXCHANGES_OWN_DOMAINS = 'own-'.$dom;
check('domaine de l\'entreprise refusé', $domApi->add($user, 'x@own-'.$dom, $socId) === -1 && $domApi->errorCode === 'own');
$conf->global->MMIEXCHANGES_OWN_DOMAINS = '';
check('même domaine pour le même tiers : identifiant existant', $domApi->add($user, $dom, $socId) === $fkDom);
$soc2 = new Societe($db);
$soc2->name = 'TEST bis '.$tag;
$soc2Id = $soc2->create($user);
check('même domaine pour un autre tiers : refusé', $domApi->add($user, $dom, $soc2Id) === -1 && $domApi->errorCode === 'taken');
check('résolution d\'une adresse', $domApi->resolve('qui@mail.'.$dom) === $socId);
check('domaines du tiers', array_column($domApi->forThirdparty($socId), 'domain') === array($dom));
$e4 = rec(4, array(array('role' => 'from', 'value' => 'autre@sub.'.$dom)));
check('enregistrement après déclaration : sous-domaine rattaché', has_link($e4, 'societe', $socId, 'domain'));

// 7. Script de recalcul : essai à blanc puis écriture
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_link WHERE fk_exchange = '.$e3." AND origin = 'domain'");
$php = PHP_BINARY;
$script = dirname(__DIR__, 2).'/scripts/mmiexchanges_rematch.php';
$out = shell_exec(escapeshellcmd($php).' '.escapeshellarg($script).' --type=societe --from-id='.($socId - 1).' --limit=1'.(isset($opts['host']) ? ' --host='.escapeshellarg($opts['host']) : '').' 2>&1');
check('script, essai à blanc : écart compté', strpos((string) $out, 'liens d\'échanges : +1') !== false);
check('script, essai à blanc : rien écrit', !has_link($e3, 'societe', $socId, 'domain'));
$out = shell_exec(escapeshellcmd($php).' '.escapeshellarg($script).' --write --type=societe --from-id='.($socId - 1).' --limit=1'.(isset($opts['host']) ? ' --host='.escapeshellarg($opts['host']) : '').' 2>&1');
check('script --write : lien rétabli', has_link($e3, 'societe', $socId, 'domain'));
$out = shell_exec(escapeshellcmd($php).' '.escapeshellarg($script).' --type=societe --from-id='.($socId - 1).' --limit=1'.(isset($opts['host']) ? ' --host='.escapeshellarg($opts['host']) : '').' 2>&1');
check('script relancé : plus rien à faire (reprenable)', strpos((string) $out, 'liens d\'échanges : +0 / -0') !== false);

// 8. Suppression du contact → ses liens déduits partent (re-déduit d'abord par l'email remis)
$ctc->fetch($ctcId);
$ctc->email = $clientEmail;
$ctc->update($ctcId, $user);
check('email remis : lien déduit rétabli', has_link($e1, 'socpeople', $ctcId, 'sender'));
check('lien manuel encore présent avant suppression', has_link($e1, 'socpeople', $ctcId, 'manuel'));
$ctc->delete($user);
check('contact supprimé : tous ses liens retirés, manuel compris (RM4275)', count_rows('mmiexchanges_link', "element_type = 'socpeople' AND fk_element = ".$ctcId) === 0);
check('contact supprimé : échange conservé', count_rows('mmiexchanges_exchange', 'rowid = '.$e1) === 1);

// 8b. Suppression d'un document → ses liens partent, toutes origines (RM4275)
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
$pr = new Propal($db);
$pr->socid = $socId;
$pr->date = dol_now();
$pr->duree_validite = 30;
$prId = $pr->create($user);
check('devis de test créé', $prId > 0);
$m->addLink($e2, 'propal', $prId, 'manuel', $user);
$m->addLink($e2, 'propal', $prId, 'provider', $user);
check('devis : deux liens posés', count_rows('mmiexchanges_link', "element_type = 'propal' AND fk_element = ".$prId) === 2);
$pr->fetch($prId);
check('devis supprimé (trigger PROPAL_DELETE)', $pr->delete($user) > 0);
check('devis supprimé : ses liens retirés, manuel compris', count_rows('mmiexchanges_link', "element_type = 'propal' AND fk_element = ".$prId) === 0);
check('devis supprimé : échange conservé', count_rows('mmiexchanges_exchange', 'rowid = '.$e2) === 1);

// 8c. Rattrapage des orphelins : lien vers une commande qui n'existe pas (posé en SQL, comme un reliquat)
$r = $db->query('SELECT COALESCE(MAX(rowid), 0) + 100000 AS n FROM '.$db->prefix().'commande');
$ghost = (int) $db->fetch_object($r)->n;
$now = "'".$db->idate(dol_now())."'";
$db->query('INSERT INTO '.$db->prefix().'mmiexchanges_link (fk_exchange, element_type, fk_element, origin, date_exchange, direction, channel, date_creation) VALUES ('.$e2.", 'commande', ".$ghost.", 'manuel', ".$now.", 'in', 'call', ".$now.')');
check('orphelin posé', count_rows('mmiexchanges_link', "element_type = 'commande' AND fk_element = ".$ghost) === 1);
$purge = dirname(__DIR__, 2).'/scripts/mmiexchanges_purge_orphans.php';
$hostOpt = (isset($opts['host']) ? ' --host='.escapeshellarg($opts['host']) : '').' --exchange='.$e2;	// ne touche que nos données
$out = shell_exec(escapeshellcmd($php).' '.escapeshellarg($purge).$hostOpt.' 2>&1');
check('purge, essai à blanc : orphelin compté', preg_match('/commande : [1-9]/', (string) $out) === 1);
check('purge, essai à blanc : rien écrit', count_rows('mmiexchanges_link', "element_type = 'commande' AND fk_element = ".$ghost) === 1);
$out = shell_exec(escapeshellcmd($php).' '.escapeshellarg($purge).' --write'.$hostOpt.' 2>&1');
check('purge --write : orphelin retiré', count_rows('mmiexchanges_link', "element_type = 'commande' AND fk_element = ".$ghost) === 0);
$out = shell_exec(escapeshellcmd($php).' '.escapeshellarg($purge).$hostOpt.' 2>&1');
check('purge relancée : plus aucun orphelin', strpos((string) $out, 'liens orphelins : 0,') !== false);

// 8e. Domaines proposés (RM4295) : nom de domaine proche du nom du tiers, déclaré par personne
if (!class_exists('MmiExchangeDomainSuggest')) {
	dol_include_once('/mmiexchanges/class/mmiexchangedomainsuggest.class.php');
}
$guess = $tag.'.example';						// label = « rm4196-<date> », mots tous dans le nom du tiers
$guess2 = $tag.'-x.example';
$e7 = rec(7, array(array('role' => 'from', 'value' => 'devis@'.$guess)));
$e8 = rec(8, array(array('role' => 'from', 'value' => 'compta@'.$guess2)));
$sg = new MmiExchangeDomainSuggest($db);
$soc->fetch($socId);
$list = array_column($sg->suggestFor($soc, 10), 'domain');
check('proposé : domaine proche du nom, déclaré par personne', in_array($guess, $list, true));
check('non proposé : domaine déjà déclaré par le tiers', !in_array($dom, $list, true));
check('proposition seule : aucun lien posé', !has_link($e7, 'societe', $socId, 'domain'));
$n = $sg->declare($soc, $guess, $user);
check('déclarer : échanges rattachés ('.$n.')', $n >= 1 && has_link($e7, 'societe', $socId, 'domain'));
$soc->fetch($socId);
$soc->fetch_optionals();
check('déclarer : domaine ajouté aux domaines déclarés (table)', in_array($guess, array_column($domApi->forThirdparty($socId), 'domain'), true));
// Exact seulement, puis retrait : les liens « domain » suivent
$rowG = array_column($domApi->forThirdparty($socId), null, 'domain')[$guess];
$eSub = rec(9, array(array('role' => 'from', 'value' => 'x@sub.'.$guess)));
check('sous-domaine rattaché (avec sous-domaines)', has_link($eSub, 'societe', $socId, 'domain'));
$domApi->update($rowG['id'], $user, false);
check('domaine exact seulement : sous-domaine détaché', !has_link($eSub, 'societe', $socId, 'domain') && has_link($e7, 'societe', $socId, 'domain'));
check('retrait', $domApi->remove($rowG['id'], $user) === 1 && !has_link($e7, 'societe', $socId, 'domain'));
$domApi->add($user, $guess, $socId);
check('déclaré : plus proposé', !in_array($guess, array_column($sg->suggestFor($soc, 10), 'domain'), true));
check('ignorer', $sg->reject($socId, $guess2, $user) === 1 && $sg->reject($socId, $guess2, $user) === 0);
check('ignoré : plus proposé pour ce tiers', !in_array($guess2, array_column($sg->suggestFor($soc, 10), 'domain'), true));
check('ignoré : aucun lien posé', !has_link($e8, 'societe', $socId, 'domain'));

// 8g. Compteurs incrémentaux (RM4243, perf) : identiques à un recalcul complet
$multi = rec(10, array(array('role' => 'from', 'value' => 'compteur@'.$dom), array('role' => 'cc', 'value' => 'compteur@'.$dom), array('role' => 'to', 'value' => 'moi@exemple.test')));
$x = new MmiExchange($db);
$x->record(array('channel' => 'email', 'direction' => 'in', 'date' => dol_now() - 600 + 10, 'ext_ref' => '<'.$tag.'-10@x.test>', 'provider' => 'test', 'subject' => 'Test 10',
	'participants' => array(array('role' => 'from', 'value' => 'compteur@'.$dom))), $user);	// rejoué : pas de double compte
$r = $db->query('SELECT a.rowid, a.nb_exchanges, (SELECT COUNT(DISTINCT p.fk_exchange) FROM '.$db->prefix().'mmiexchanges_participant AS p WHERE p.fk_address = a.rowid) AS real_n FROM '.$db->prefix()."mmiexchanges_address AS a WHERE a.value LIKE '%".$db->escape($tag)."%'");
$bad = 0;
$seen = 0;
while ($r && ($o = $db->fetch_object($r))) {
	$seen++;
	if ((int) $o->nb_exchanges !== (int) $o->real_n) {
		$bad++;
	}
}
check('compteurs des correspondants exacts ('.$seen.' correspondants, '.$bad.' écart)', $seen > 0 && $bad === 0);
$r = $db->query('SELECT COUNT(*) AS n FROM '.$db->prefix().'mmiexchanges_conversation AS c WHERE c.nb_exchanges <> (SELECT COUNT(*) FROM '.$db->prefix().'mmiexchanges_exchange AS e WHERE e.fk_conversation = c.rowid) AND c.rowid IN (SELECT fk_conversation FROM '.$db->prefix().'mmiexchanges_exchange WHERE rowid IN ('.implode(',', array_map('intval', $ids)).'))');
check('compteurs des fils exacts', $r && (int) $db->fetch_object($r)->n === 0);

// 8d. Clés étrangères internes (RM4275) : posées à l'activation, suppression d'un échange en cascade
$r = $db->query("SELECT COUNT(*) AS n FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND CONSTRAINT_NAME LIKE 'fk\\_mmiexchanges\\_%'");
check('9 clés étrangères posées (7 internes + refus et domaines → tiers)', $r && (int) $db->fetch_object($r)->n === 9);
$e6 = rec(6, array(array('role' => 'from', 'value' => 'cascade@'.$dom)));
$m->addLink($e6, 'societe', $socId, 'manuel', $user);
check('échange de test avec corps, participant et lien', count_rows('mmiexchanges_body', 'fk_exchange = '.$e6) === 1 && count_rows('mmiexchanges_participant', 'fk_exchange = '.$e6) === 1 && count_rows('mmiexchanges_link', 'fk_exchange = '.$e6) >= 1);
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_exchange WHERE rowid = '.$e6);
check('échange supprimé : corps, participants et liens partis en cascade', count_rows('mmiexchanges_body', 'fk_exchange = '.$e6) + count_rows('mmiexchanges_participant', 'fk_exchange = '.$e6) + count_rows('mmiexchanges_link', 'fk_exchange = '.$e6) === 0);
$ok = $db->query('INSERT INTO '.$db->prefix().'mmiexchanges_body (fk_exchange, body_text, is_truncated) VALUES ('.($e6 + 1000000).", 'x', 0)");
check('corps sans échange refusé', !$ok);

// 8f. Reprise de l'ancien extrafield (RM4300) : domaine repris, conflit et grand public rapportés
include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
$ef = new ExtraFields($db);
$ef->addExtraField('mmiexchanges_domains', 'MMIExchangesDomains', 'varchar', 200, 255, 'thirdparty', 0, 0, '', '', 1, '', 1, '', '', 0, 'mmiexchanges@mmiexchanges', '1');
$db->query('INSERT INTO '.$db->prefix().'societe_extrafields (fk_object, mmiexchanges_domains) VALUES ('.$soc2Id.", 'mig-".$tag.".example, ".$dom.", hotmail.com') ON DUPLICATE KEY UPDATE mmiexchanges_domains = VALUES(mmiexchanges_domains)");
$r = $db->query('SELECT COUNT(*) AS n FROM '.$db->prefix().'societe_extrafields WHERE fk_object = '.$soc2Id." AND mmiexchanges_domains LIKE 'mig-%'");
check('extrafield recréé et rempli pour le test', $r && (int) $db->fetch_object($r)->n === 1);
$rep = (new MmiExchangeDomain($db))->migrateFromExtrafieldRows($user, array((object) array('fk_object' => $soc2Id, 'domains' => 'mig-'.$tag.'.example, '.$dom.', hotmail.com')));
check('reprise : domaine repris', $rep['added'] === 1 && in_array('mig-'.$tag.'.example', array_column($domApi->forThirdparty($soc2Id), 'domain'), true));
check('reprise : conflit rapporté, pas deviné', count($rep['conflicts']) === 1 && $domApi->resolve('x@'.$dom) === $socId);
check('reprise : grand public refusé et rapporté', count($rep['refused']) === 1);
$ef->delete('mmiexchanges_domains', 'thirdparty');

// 9. Nettoyage
$list = implode(',', array_map('intval', $ids));
foreach (array('link', 'participant', 'body') as $t) {
	$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_'.$t.' WHERE fk_exchange IN ('.$list.')');
}
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_exchange WHERE rowid IN ('.$list.')');
$addrWhere = "(value LIKE '%".$db->escape($tag)."%' OR value IN ('moi@exemple.test', '+33499776655'))";	// .example compris
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM '.$db->prefix().'mmiexchanges_address WHERE '.$addrWhere.') AS t)');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_address WHERE '.$addrWhere);
$soc->delete($socId, $user);
$soc2->delete($soc2Id, $user);
check('nettoyage : déclarations parties avec le tiers (cascade)', count_rows('mmiexchanges_domain', 'fk_soc IN ('.$socId.', '.$soc2Id.')') === 0);
check('nettoyage : plus aucune trace', count_rows('mmiexchanges_exchange', 'rowid IN ('.$list.')') === 0 && count_rows('mmiexchanges_address', $addrWhere) === 0
	&& count_rows('societe', 'rowid = '.$socId) === 0 && count_rows('mmiexchanges_domain_reject', 'fk_soc = '.$socId) === 0);
if (!$wasActive && !isset($opts['keep-module'])) {
	unActivateModule('modMMIExchanges');
}

echo ($fails ? "ÉCHEC : $fails contrôle(s) KO\n" : "Tout est vert\n");
exit($fails ? 1 : 0);
