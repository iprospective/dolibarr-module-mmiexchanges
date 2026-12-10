<?php
/* Test d'intégration de l'API d'écriture (RM4069), sur une base Dolibarr de DÉVELOPPEMENT.
 * Active le module, crée un tiers et un contact de test, enregistre des échanges (idempotence,
 * participants, fil, liens, triggers), puis supprime tout ce qu'il a créé et désactive le module
 * s'il ne l'était pas. N'envoie rien.
 *
 * php8.3 test/integration/record_test.php [--host=<HTTP_HOST du conf.php>] [--keep-module]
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

// 1. Activation
$wasActive = (bool) getDolGlobalInt('MAIN_MODULE_MMIEXCHANGES');
$act = activateModule('modMMIExchanges', 1, 1);
check('activation sans erreur', empty($act['errors']));
foreach (array('exchange', 'body', 'conversation', 'address', 'address_link', 'participant', 'link') as $t) {
	$r = $db->query("SHOW TABLES LIKE '".$db->prefix().'mmiexchanges_'.$t."'");
	check('table mmiexchanges_'.$t, $r && $db->num_rows($r) === 1);
}
$r = $db->query("SHOW INDEX FROM ".$db->prefix()."mmiexchanges_exchange WHERE Key_name = 'uk_mmiexchanges_exchange_ext'");
check('index unique (entité, canal, référence externe)', $r && $db->num_rows($r) === 3);
$r = $db->query("SHOW INDEX FROM ".$db->prefix()."mmiexchanges_link WHERE Key_name = 'idx_mmiexchanges_link_elem'");
check('index de lecture des liens', $r && $db->num_rows($r) === 3);

dol_include_once('/mmiexchanges/class/mmiexchange.class.php');

/** Échange qui note les triggers émis. */
class TestExchange extends MmiExchange
{
	public $fired = array();

	public function call_trigger($triggerName, $user)
	{
		$this->fired[] = $triggerName;
		return parent::call_trigger($triggerName, $user);
	}
}

// 2. Données de test : un tiers et un contact (méthodes natives)
$tag = 'rm4069-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$soc = new Societe($db);
$soc->name = 'TEST '.$tag;
$soc->email = $tag.'@exemple.test';
$soc->phone = '04 99 88 77 66';
$soc->client = 0; // ni client ni prospect : pas de code client exigé
$socId = $soc->create($user);
check('tiers de test créé', $socId > 0);
if ($socId <= 0) {
	echo '   ('.$soc->error.' '.implode(' ', (array) $soc->errors).")\n";
}
$ctc = new Contact($db);
$ctc->lastname = 'Contact '.$tag;
$ctc->email = 'contact-'.$tag.'@exemple.test';
$ctc->socid = $socId;
$ctcId = $ctc->create($user);
check('contact de test créé', $ctcId > 0);

$msgId = '<'.$tag.'@mail.exemple.test>';
$base = array(
	'channel' => 'email', 'direction' => 'in', 'date' => dol_now() - 3600, 'ext_ref' => $msgId,
	'provider' => 'test', 'subject' => 'Demande de devis', 'body_text' => "Bonjour,\nje voudrais un devis.",
	'thread_key' => $tag, 'status' => 'received',
	'participants' => array(
		array('role' => 'from', 'value' => 'Client <'.strtoupper($soc->email).'>'),
		array('role' => 'cc', 'value' => $ctc->email),
		array('role' => 'to', 'value' => 'noreply@exemple.test'),
	),
	'links' => array(array('element_type' => 'projet', 'fk_element' => 987654321)),
);

// 3. Premier enregistrement
$x = new TestExchange($db);
$id = $x->record($base, $user);
check('échange créé', $id > 0 && $x->created);
check('EXCHANGE_CREATE émis', $x->fired === array('EXCHANGE_CREATE'));
check('3 participants', count($x->participants) === 3);
$pFrom = $x->participants[0];
check('correspondant normalisé en minuscules', $pFrom['value'] === strtolower($soc->email));
$links = array();
foreach ($x->links as $l) {
	$links[$l['element_type'].':'.$l['fk_element'].':'.$l['origin']] = true;
}
check('lien fournisseur vers le projet', isset($links['projet:987654321:provider']));
check('lien au tiers par l\'expéditeur', isset($links['societe:'.$socId.':sender']));
check('lien au contact par le destinataire en copie', isset($links['socpeople:'.$ctcId.':recipient']));
check('adresse générique non rattachée', count_rows('mmiexchanges_address_link', "fk_address = (SELECT rowid FROM ".$db->prefix()."mmiexchanges_address WHERE value = 'noreply@exemple.test')") === 0);
check('tiers principal renseigné', (int) $x->fk_soc === (int) $socId);
check('corps enregistré', count_rows('mmiexchanges_body', 'fk_exchange = '.$id) === 1);
check('fil créé avec 1 échange', count_rows('mmiexchanges_conversation', "thread_key = '".$db->escape($tag)."' AND nb_exchanges = 1") === 1);

// 4. Même échange remonté une seconde fois (autre forme de la référence) : idempotence
$y = new TestExchange($db);
$again = $base;
$again['ext_ref'] = trim($msgId, '<>');
$id2 = $y->record($again, $user);
check('même échange retrouvé, pas de doublon', $id2 === $id && !$y->created && count_rows('mmiexchanges_exchange', "ext_ref = '".$db->escape(trim($msgId, '<>'))."'") === 1);
check('aucun événement si rien ne change', $y->fired === array());
check('participants non dupliqués', count_rows('mmiexchanges_participant', 'fk_exchange = '.$id) === 3);
check('liens non dupliqués', count_rows('mmiexchanges_link', 'fk_exchange = '.$id) === count($x->links));

// 5. Complément (statut) : EXCHANGE_MODIFY, le sens ne change pas
$z = new TestExchange($db);
$upd = $again;
$upd['status'] = 'answered';
$upd['direction'] = 'out';
$z->record($upd, $user);
check('EXCHANGE_MODIFY sur complément', $z->fired === array('EXCHANGE_MODIFY'));
check('statut mis à jour', $z->status === 'answered');
check('sens jamais modifié', $z->direction === 'in');

// 6. Réponse dans le même fil : hérite du lien projet
$w = new TestExchange($db);
$reply = array(
	'channel' => 'email', 'direction' => 'out', 'date' => dol_now(), 'ext_ref' => 'reply-'.$tag.'@exemple.test',
	'provider' => 'test', 'subject' => 'Re: Demande de devis', 'thread_key' => $tag,
	'participants' => array(array('role' => 'to', 'value' => $soc->email)),
);
$idReply = $w->record($reply, $user);
$rl = array();
foreach ($w->links as $l) {
	$rl[$l['element_type'].':'.$l['origin']] = true;
}
check('réponse : hérite du projet par le fil', isset($rl['projet:thread']));
check('réponse : tiers par le destinataire', isset($rl['societe:recipient']));
check('fil : 2 échanges, dernier sortant', count_rows('mmiexchanges_conversation', "thread_key = '".$db->escape($tag)."' AND nb_exchanges = 2 AND last_direction = 'out'") === 1);

// 7. SMS : correspondant par téléphone saisi avec des espaces sur la fiche
$s = new TestExchange($db);
$idSms = $s->record(array('channel' => 'sms', 'direction' => 'out', 'date' => dol_now(), 'ext_ref' => 'sms-'.$tag, 'provider' => 'test',
	'body_text' => 'Votre devis', 'participants' => array(array('role' => 'to', 'value' => '+33499887766'))), $user);
$sl = array();
foreach ($s->links as $l) {
	$sl[$l['element_type'].':'.$l['fk_element']] = true;
}
check('SMS : tiers trouvé par le numéro (04 99 88 77 66 ↔ +33499887766)', isset($sl['societe:'.$socId]));

// 8. Lien à la main, puis recalcul qui épargne « manuel »
$m = new TestExchange($db);
check('addLink manuel', $m->addLink($idSms, 'propal', 123456789, MmiExchange::ORIGIN_MANUAL, $user) === 1);
check('EXCHANGE_LINK émis', $m->fired === array('EXCHANGE_LINK'));
check('addLink déjà présent → 0', $m->addLink($idSms, 'propal', 123456789, MmiExchange::ORIGIN_MANUAL, $user) === 0);
$removed = $m->removeLinks($idSms, array('recipient', 'manuel'), $user);
check('removeLinks retire les liens déduits', $removed >= 1 && count_rows('mmiexchanges_link', 'fk_exchange = '.$idSms." AND origin = 'recipient'") === 0);
check('removeLinks garde « manuel »', count_rows('mmiexchanges_link', 'fk_exchange = '.$idSms." AND origin = 'manuel'") === 1);

// 9. setStatus
$st = new TestExchange($db);
check('setStatus', $st->setStatus($idSms, 'failed', $user) === 1 && $st->fired === array('EXCHANGE_MODIFY'));

// 10. Nettoyage
$ids = implode(',', array($id, $idReply, $idSms));
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_link WHERE fk_exchange IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_participant WHERE fk_exchange IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_body WHERE fk_exchange IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_exchange WHERE rowid IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix()."mmiexchanges_conversation WHERE thread_key = '".$db->escape($tag)."'");
$addrWhere = "value IN ('".$db->escape(strtolower($soc->email))."', '".$db->escape($ctc->email)."', 'noreply@exemple.test', '+33499887766')";
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM '.$db->prefix().'mmiexchanges_address WHERE '.$addrWhere.') AS t)');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_address WHERE '.$addrWhere);
$ctc->delete($user);
$soc->delete($socId, $user);
check('nettoyage : plus aucune trace', count_rows('mmiexchanges_exchange', 'rowid IN ('.$ids.')') === 0 && count_rows('mmiexchanges_address', $addrWhere) === 0);
if (!$wasActive && !isset($opts['keep-module'])) {
	unActivateModule('modMMIExchanges');
}

echo ($fails ? "ÉCHEC : $fails contrôle(s) KO\n" : "Tout est vert\n");
exit($fails ? 1 : 0);
