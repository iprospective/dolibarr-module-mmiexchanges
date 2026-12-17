<?php
/* Test de contrat (intégration) de l'API figée de mmiexchanges (RM4242, API.md), sur une base Dolibarr
 * de DÉVELOPPEMENT : codes retour, idempotence (id EXISTANT renvoyé), réutilisation d'une instance,
 * origines (matched_by de mmimail), ordre écriture → événement (après commit, objet rechargé),
 * annulation complète sur écriture dérivée en erreur. Supprime tout ce qu'il crée. N'envoie rien.
 *
 * php8.3 test/integration/contract_test.php [--host=<HTTP_HOST du conf.php>] [--keep-module]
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

$wasActive = (bool) getDolGlobalInt('MAIN_MODULE_MMIEXCHANGES');
$act = activateModule('modMMIExchanges', 1, 1);
check('activation sans erreur', empty($act['errors']));

// Le module testé est celui qui porte ce test (worktree compris).
require_once dirname(__DIR__, 2).'/class/mmiexchangeaddress.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchange.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangerelink.class.php';

/** Échange qui photographie l'état de la base au moment où chaque événement part. */
class ContractExchange extends MmiExchange
{
	public $fired = array();

	public function call_trigger($triggerName, $user)
	{
		$snap = array(
			'name' => $triggerName,
			'in_transaction' => (int) $this->db->transaction_opened,
			'row' => count_rows('mmiexchanges_exchange', 'rowid = '.((int) $this->id)),
			'links_loaded' => count($this->links),
			'links_db' => count_rows('mmiexchanges_link', 'fk_exchange = '.((int) $this->id)),
			'oldcopy_status' => is_object($this->oldcopy ?? null) ? $this->oldcopy->status : null,
			'added_link' => $this->added_link,
		);
		$this->fired[] = $snap;
		return parent::call_trigger($triggerName, $user);
	}

	public function names()
	{
		return array_map(function ($f) {
			return $f['name'];
		}, $this->fired);
	}
}

$tag = 'rm4242-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$soc = new Societe($db);
$soc->name = 'TEST '.$tag;
$soc->email = $tag.'@exemple.test';
$soc->client = 0;
$socId = $soc->create($user);
check('tiers de test créé', $socId > 0);

$base = array(
	'channel' => 'email', 'direction' => 'in', 'date' => dol_now() - 600, 'ext_ref' => '<'.$tag.'@mail.exemple.test>',
	'provider' => 'test', 'subject' => 'Contrat', 'body_text' => 'Corps du message de contrat.',
	'participants' => array(array('role' => 'from', 'value' => $soc->email)),
	'links' => array(array('element_type' => 'propal', 'fk_element' => 987654321, 'origin' => 'ref')),
);
$created = array();

// 1. record() : création, événement après commit, objet rechargé
$x = new ContractExchange($db);
$id = $x->record($base, $user);
$created[] = $id;
check('record() crée et renvoie l\'id', $id > 0 && $x->created === true);
$f = $x->fired[0] ?? array();
check('EXCHANGE_CREATE émis une fois', $x->names() === array('EXCHANGE_CREATE'));
check('événement APRÈS le commit (aucune transaction ouverte)', ($f['in_transaction'] ?? 1) === 0);
check('à l\'événement : échange et liens déjà en base, liens chargés sur l\'objet', ($f['row'] ?? 0) === 1 && ($f['links_db'] ?? 0) >= 2 && ($f['links_loaded'] ?? 0) === ($f['links_db'] ?? -1));
check('origine fournisseur « ref » (matched_by mmimail) conservée', count_rows('mmiexchanges_link', 'fk_exchange = '.$id." AND origin = 'ref' AND element_type = 'propal'") === 1);

// 2. Idempotence : la même référence renvoie l'id EXISTANT, même instance réutilisée
$again = $base;
$again['links'] = array(array('element_type' => 'propal', 'fk_element' => 987654321, 'origin' => 'rule'));
$id2 = $x->record($again, $user);
check('record() sur ext_ref connue renvoie l\'id EXISTANT', $id2 === $id);
check('instance réutilisée : created remis à faux', $x->created === false);
check('complément (nouveau lien « rule ») : EXCHANGE_MODIFY', array_slice($x->names(), -1) === array('EXCHANGE_MODIFY'));
check('pas de doublon d\'échange', count_rows('mmiexchanges_exchange', "ext_ref = '".$db->escape($tag)."@mail.exemple.test'") === 1);
$n = count($x->fired);
$id3 = $x->record($again, $user);
check('rien de nouveau : même id, aucun événement', $id3 === $id && count($x->fired) === $n);
$y = new ContractExchange($db);
check('notrigger = 1 : aucun événement', $y->record(array_merge($base, array('status' => 'sent')), $user, 1) === $id && $y->fired === array());

// 3. addLink : codes retour et idempotence sur (échange, type, objet, origine)
$l = new ContractExchange($db);
check('addLink nouveau : 1 et EXCHANGE_LINK', $l->addLink($id, 'commande', 123456789, 'trackid', $user) === 1 && $l->names() === array('EXCHANGE_LINK'));
check('EXCHANGE_LINK porte added_link', ($l->fired[0]['added_link']['origin'] ?? '') === 'trackid');
check('addLink identique : 0, aucun événement', $l->addLink($id, 'commande', 123456789, 'trackid', $user) === 0 && count($l->fired) === 1);
check('même objet, autre origine : 1 (clé = échange, type, objet, origine)', $l->addLink($id, 'commande', 123456789, 'agenda', $user) === 1);
check('origine vide = manuel', $l->addLink($id, 'facture', 111, '', $user) === 1 && count_rows('mmiexchanges_link', 'fk_exchange = '.$id." AND element_type = 'facture' AND origin = 'manuel'") === 1);
check('origine inconnue mais valide acceptée', $l->addLink($id, 'facture', 112, 'my_provider', $user) === 1);
check('origine invalide : -2', $l->addLink($id, 'facture', 113, 'Bad-Origin', $user) === -2);
check('objet invalide : -3', $l->addLink($id, 'facture', 0, 'manuel', $user) === -3);
check('échange inconnu : -1', $l->addLink(999999999, 'facture', 114, 'manuel', $user) === -1);

// 4. removeLinks : par origine, « manuel » jamais retiré
$r = new ContractExchange($db);
$nr = $r->removeLinks($id, array('agenda', 'manuel'), $user);
check('removeLinks retire l\'origine demandée', $nr === 1 && count_rows('mmiexchanges_link', 'fk_exchange = '.$id." AND origin = 'agenda'") === 0);
check('removeLinks ne retire jamais « manuel »', count_rows('mmiexchanges_link', 'fk_exchange = '.$id." AND origin = 'manuel'") === 1);
check('removeLinks sans événement', $r->fired === array());

// 5. setStatus : 1, EXCHANGE_MODIFY avec l'ancien statut ; -1 inconnu
$s = new ContractExchange($db);
check('setStatus : 1 et EXCHANGE_MODIFY', $s->setStatus($id, 'bounced', $user) === 1 && $s->names() === array('EXCHANGE_MODIFY'));
check('setStatus : oldcopy porte l\'ancien statut', ($s->fired[0]['oldcopy_status'] ?? '') === 'sent');
check('setStatus échange inconnu : -1', $s->setStatus(999999999, 'x', $user) === -1);

// 6. Données invalides : -1 et rien d'écrit
$v = new ContractExchange($db);
check('record() invalide : -1, message', $v->record(array('channel' => 'email', 'direction' => 'up', 'date' => time()), $user) === -1 && strpos($v->error, 'Unknown direction') === 0);
check('record() origine invalide : -1', $v->record($base + array(), $user) > 0 && $v->record(array_merge($base, array('ext_ref' => '<bad-'.$tag.'>', 'links' => array(array('element_type' => 'propal', 'fk_element' => 1, 'origin' => 'NOPE')))), $user) === -1);
check('origine invalide : aucun échange écrit', count_rows('mmiexchanges_exchange', "ext_ref = 'bad-".$db->escape($tag)."'") === 0);

// 7. Écriture dérivée en erreur : tout est annulé (-3)
$res = $db->query("SELECT @@SESSION.sql_mode AS m");
$strict = $res && stripos((string) $db->fetch_object($res)->m, 'STRICT') !== false;
if ($strict) {
	$w = new ContractExchange($db);
	$bad = array_merge($base, array('ext_ref' => '<fail-'.$tag.'>', 'links' => array(array('element_type' => str_repeat('x', 40), 'fk_element' => 5, 'origin' => 'provider'))));
	$rc = $w->record($bad, $user);
	check('lien impossible à écrire : -3', $rc === -3 && $w->created === false && $w->fired === array());
	check('annulation complète : aucun échange « fail » en base', count_rows('mmiexchanges_exchange', "ext_ref = 'fail-".$db->escape($tag)."'") === 0);
} else {
	echo "--  mode SQL non strict : test d'annulation sur erreur sauté\n";
}

// 7b. API 1.1 : body_truncated (corps déjà tronqué par le fournisseur)
$t = $base; $t['ext_ref'] = '<trunc-'.$tag.'@mail.exemple.test>'; $t['body_truncated'] = 1; $t['links'] = array();
$xt = new ContractExchange($db);
$idt = $xt->record($t, $user);
$created[] = $idt;
$rt = $db->query('SELECT is_truncated FROM '.$db->prefix().'mmiexchanges_body WHERE fk_exchange = '.((int) $idt));
$ot = $rt ? $db->fetch_object($rt) : null;
check('API 1.1 : body_truncated=1 → is_truncated=1', $idt > 0 && $ot && (int) $ot->is_truncated === 1);
$t2 = $base; $t2['ext_ref'] = '<notrunc-'.$tag.'@mail.exemple.test>'; $t2['links'] = array();
$idn = (new ContractExchange($db))->record($t2, $user);
$created[] = $idn;
$rn = $db->query('SELECT is_truncated FROM '.$db->prefix().'mmiexchanges_body WHERE fk_exchange = '.((int) $idn));
$on = $rn ? $db->fetch_object($rn) : null;
check('API 1.1 : sans body_truncated, corps court → is_truncated=0', $idn > 0 && $on && (int) $on->is_truncated === 0);

// 8. Nettoyage
$ids = implode(',', array_filter(array_map('intval', $created)));
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_link WHERE fk_exchange IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_participant WHERE fk_exchange IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_body WHERE fk_exchange IN ('.$ids.')');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_exchange WHERE rowid IN ('.$ids.')');
$addrWhere = "value = '".$db->escape(strtolower($soc->email))."'";
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM '.$db->prefix().'mmiexchanges_address WHERE '.$addrWhere.') AS t)');
$db->query('DELETE FROM '.$db->prefix().'mmiexchanges_address WHERE '.$addrWhere);
$soc->delete($socId, $user);
check('nettoyage : plus aucune trace', count_rows('mmiexchanges_exchange', "ext_ref LIKE '%".$db->escape($tag)."%'") === 0 && count_rows('mmiexchanges_address', $addrWhere) === 0);
if (!$wasActive && !isset($opts['keep-module'])) {
	unActivateModule('modMMIExchanges');
}

echo ($fails ? "ÉCHEC : $fails contrôle(s) KO\n" : "Tout est vert\n");
exit($fails ? 1 : 0);
