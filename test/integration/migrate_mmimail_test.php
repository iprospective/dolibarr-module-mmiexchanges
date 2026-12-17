<?php
/* Test d'intégration de la migration mmimail -> mmiexchanges (RM4243), dans une base DÉDIÉE et jetable.
 *
 * La migration ajoute fk_exchange aux tables de mmimail : ce test refuse donc de tourner sur la base du
 * conf.php ; il bascule sur --database (même serveur, mêmes droits), qui doit contenir les tables mmimail_*,
 * mmiexchanges_*, societe, socpeople, user (+ extrafields) — voir la préparation décrite dans la note RM4243.
 *
 *   php8.3 test/integration/migrate_mmimail_test.php --database=<base jetable>             # scénario
 *   php8.3 test/integration/migrate_mmimail_test.php --database=<base jetable> --volume    # + volume réel
 *
 * Scénario : messages de test (réponse dans un fil, lien manuel, origines mmimail, Message-ID déjà connu,
 * boîte privée, pièce jointe, journal de règle) -> inventaire -> simulation (rien d'écrit) -> migration ->
 * vérification -> relance (rien à faire) -> retour arrière (simulation puis écriture) -> nettoyage.
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('host::', 'database:', 'volume', 'batch::'));
define('NOSESSION', '1');
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
define('NOLOGIN', 1);
$_SERVER['HTTP_HOST'] = $opts['host'] ?? 'localhost';
require dirname(__DIR__, 4).'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
$user = new User($db);
$res = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
$user->fetch((int) $db->fetch_object($res)->rowid);
$user->getrights();

$target = $opts['database'] ?? '';
if ($target === '' || $target === $conf->db->name) {
	fwrite(STDERR, "--database=<base jetable> obligatoire, différente de la base du conf.php (".$conf->db->name.")\n");
	exit(2);
}
if (!$db->select_db($target)) {
	fwrite(STDERR, "base $target inaccessible\n");
	exit(2);
}
foreach (array('mmiexchangeaddress', 'mmiexchange', 'mmiexchangerelink', 'mmiexchangesmmimailmigration') as $c) {
	require_once dirname(__DIR__, 2).'/class/'.$c.'.class.php';
}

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
	if (!$r) {
		echo '   SQL : '.$db->lasterror()."\n";
		return null;
	}
	$o = $db->fetch_row($r);
	return $o ? $o[0] : null;
}
$p = $db->prefix();
$now = "'".$db->idate(dol_now())."'";
$tag = 'rm4243-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');

// 0. État de départ
$mig = new MmiExchangesMmimailMigration($db);
$maxBefore = (int) one('SELECT COALESCE(MAX(rowid), 0) FROM '.$p.'mmimail_message');
$socId = (int) one('SELECT rowid FROM '.$p."societe WHERE email IS NOT NULL AND email <> '' ORDER BY rowid LIMIT 1");
$socEmail = (string) one('SELECT email FROM '.$p.'societe WHERE rowid = '.$socId);
check('jeu de départ : messages mmimail et un tiers avec email', $maxBefore > 0 && $socId > 0);

// 1. Messages de test
$db->query('INSERT INTO '.$p."mmimail_address (email, domain, display_name_last, is_generic, nb_messages, date_creation) VALUES ('client-$tag@exemple.test', 'exemple.test', 'Client', 0, 2, $now)");
$aCli = (int) $db->last_insert_id($p.'mmimail_address');
$db->query('INSERT INTO '.$p."mmimail_address (email, domain, display_name_last, is_generic, nb_messages, date_creation) VALUES ('commercial-$tag@exemple.test', 'exemple.test', 'Commercial', 0, 2, $now)");
$aCom = (int) $db->last_insert_id($p.'mmimail_address');
$db->query('INSERT INTO '.$p."mmimail_address_link (fk_address, element_type, fk_element, source, date_creation) VALUES ($aCom, 'societe', $socId, 'manuel', $now)");
$existing = 'known-'.$tag.'@mail.exemple.test';
$db->query('INSERT INTO '.$p."mmiexchanges_exchange (entity, channel, direction, date_exchange, ext_ref, provider, category, is_private, has_attachments, date_creation, fk_user_creat) VALUES (1, 'email', 'out', $now, '".$existing."', 'core', 'normal', 0, 0, $now, ".$user->id.')');
$exKnown = (int) $db->last_insert_id($p.'mmiexchanges_exchange');
$msgs = array();
foreach (array(
	array('A', '<a-'.$tag.'@mail.exemple.test>', 'in', 'Demande', $aCli, $tag, 'Bonjour, demande de devis.'),
	array('B', '<b-'.$tag.'@mail.exemple.test>', 'out', 'Re: Demande', $aCom, $tag, 'Voici le devis.'),
	array('C', '<'.$existing.'>', 'out', 'Envoi devis', $aCom, '', 'Corps C.'),
) as $m) {
	list($k, $mid, $dir, $subj, $from, $thread, $body) = $m;
	$db->query('INSERT INTO '.$p."mmimail_message (message_id, date_msg, direction, subject, fk_sender_address, thread_key, has_attachments, date_creation) VALUES ('".$db->escape($mid)."', $now, '$dir', '".$db->escape($subj)."', $from, ".($thread ? "'".$db->escape($thread)."'" : 'NULL').', '.($k === 'B' ? 1 : 0).", $now)");
	$msgs[$k] = (int) $db->last_insert_id($p.'mmimail_message');
	$db->query('INSERT INTO '.$p.'mmimail_body (fk_message, body_text, is_truncated) VALUES ('.$msgs[$k].", '".$db->escape($body)."', 0)");
}
$db->query('INSERT INTO '.$p.'mmimail_recipient (fk_message, fk_address, kind) VALUES ('.$msgs['A'].", $aCom, 'to'), (".$msgs['B'].", $aCli, 'to'), (".$msgs['C'].", $aCli, 'to')");
$db->query('INSERT INTO '.$p.'mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation) VALUES ('.$msgs['A'].", 'propal', 987001, 'ref', $now), (".$msgs['A'].", 'projet', 987002, 'manuel', $now), (".$msgs['B'].", 'commande', 987003, 'rule', $now), (".$msgs['C'].", 'propal', 987001, 'trackid', $now)");
$acc = (int) one('SELECT rowid FROM '.$p.'mmimail_account ORDER BY rowid LIMIT 1');
$db->query('INSERT INTO '.$p.'mmimail_location (fk_message, fk_account, folder, uidvalidity, uid, state, date_creation) VALUES ('.$msgs['A'].", $acc, 'INBOX', 1, 999999001, 'present', $now)");
$db->query('INSERT INTO '.$p.'mmimail_attachment (fk_message, filename, mimetype, filesize, part_id) VALUES ('.$msgs['B'].", 'devis.pdf', 'application/pdf', 1000, '2')");
$db->query('INSERT INTO '.$p.'mmimail_rule_log (entity, fk_rule, fk_message, action, result, date_creation) VALUES (1, 1, '.$msgs['A'].", 'link', 'done', $now)");
check('messages de test insérés', count(array_filter($msgs)) === 3);

// 2. Inventaire et simulation : rien n'est écrit
$s = $mig->survey();
check('inventaire : mmimail présent, à migrer ≥ 3', $s['mmimail_present'] && $s['to_migrate'] >= 3);
check('inventaire : Message-ID déjà connu détecté', $s['already_known_ext_ref'] >= 1);
$mig->dryRun = true;
$st = $mig->migrate($user, 0, $maxBefore);
check('simulation : 3 lus, 3 valides, 0 échec', $st['read'] === 3 && $st['recorded'] === 3 && $st['failed'] === 0);
check('simulation : schéma non modifié', !$mig->columnExists('mmimail_location', 'fk_exchange') || $mig->tableExists('mmiexchanges_migration_map'));
check('simulation : aucun échange créé', (int) one('SELECT COUNT(*) FROM '.$p."mmiexchanges_exchange WHERE ext_ref LIKE '%".$tag."%'") === 1);

// 3. Migration
$mig->dryRun = false;
$st = $mig->migrate($user, 0, $maxBefore);
check('migration : 3 enregistrés (2 créés, 1 complété), 0 échec', $st['recorded'] === 3 && $st['created'] === 2 && $st['merged'] === 1 && $st['failed'] === 0);
check('schéma : fk_exchange ajouté aux 3 tables de détail', $mig->columnExists('mmimail_location', 'fk_exchange') && $mig->columnExists('mmimail_attachment', 'fk_exchange') && $mig->columnExists('mmimail_rule_log', 'fk_exchange'));
$ex = array();
foreach ($msgs as $k => $id) {
	$ex[$k] = (int) one('SELECT fk_exchange FROM '.$p."mmiexchanges_migration_map WHERE source = 'mmimail' AND fk_source = ".$id);
}
check('correspondance : 3 messages -> 3 échanges', $ex['A'] > 0 && $ex['B'] > 0 && $ex['C'] === $exKnown);
check('Message-ID connu : complété, pas dupliqué (created = 0)', (int) one('SELECT created FROM '.$p."mmiexchanges_migration_map WHERE fk_source = ".$msgs['C']) === 0 && (int) one('SELECT COUNT(*) FROM '.$p."mmiexchanges_exchange WHERE ext_ref = '".$existing."'") === 1);
check('provider mmimail, sens et sujet repris', one('SELECT CONCAT(provider, \'|\', direction, \'|\', subject) FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['A']) === 'mmimail|in|Demande');
check('corps repris', one('SELECT body_text FROM '.$p.'mmiexchanges_body WHERE fk_exchange = '.$ex['B']) === 'Voici le devis.');
check('participants : expéditeur + destinataire', (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_participant WHERE fk_exchange = '.$ex['A']) === 2);
foreach (array(array('A', 'propal', 987001, 'ref'), array('A', 'projet', 987002, 'manuel'), array('B', 'commande', 987003, 'rule'), array('C', 'propal', 987001, 'trackid')) as $l) {
	check('lien '.$l[0].' '.$l[1].' origine « '.$l[3].' » (matched_by tel quel)', (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_link WHERE fk_exchange = '.$ex[$l[0]]." AND element_type = '".$l[1]."' AND fk_element = ".$l[2]." AND origin = '".$l[3]."'") === 1);
}
check('fil : A et B dans la même conversation', $ex['A'] && (int) one('SELECT fk_conversation FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['A']) > 0 && one('SELECT fk_conversation FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['A']) === one('SELECT fk_conversation FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['B']));
check('fil : B hérite du lien projet de A (thread)', (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_link WHERE fk_exchange = '.$ex['B']." AND element_type = 'projet' AND origin = 'thread'") === 1);
check('privé : A (dans une boîte) is_private = 1, B non', (int) one('SELECT is_private FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['A']) === 1 && (int) one('SELECT is_private FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['B']) === 0);
check('pièce jointe : has_attachments = 1 sur B', (int) one('SELECT has_attachments FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$ex['B']) === 1);
check('tables de détail : fk_exchange renseigné (emplacement, pièce jointe, journal de règle)', (int) one('SELECT fk_exchange FROM '.$p.'mmimail_location WHERE fk_message = '.$msgs['A']) === $ex['A'] && (int) one('SELECT fk_exchange FROM '.$p.'mmimail_attachment WHERE fk_message = '.$msgs['B']) === $ex['B'] && (int) one('SELECT fk_exchange FROM '.$p.'mmimail_rule_log WHERE fk_message = '.$msgs['A']) === $ex['A']);
check('fk_message conservé dans mmimail', (int) one('SELECT fk_message FROM '.$p.'mmimail_location WHERE fk_exchange = '.$ex['A']) === $msgs['A']);
check('rattachement manuel d\'adresse recopié', (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_address_link AS al INNER JOIN '.$p."mmiexchanges_address AS a ON a.rowid = al.fk_address WHERE a.value = 'commercial-".$tag."@exemple.test' AND al.element_type = 'societe' AND al.source = 'manuel'") === 1);

// 4. Vérification et relance
$v = $mig->verify();
$ownGaps = (int) one('SELECT COUNT(*) FROM '.$p.'mmimail_message_link AS ml INNER JOIN '.$p."mmiexchanges_migration_map AS mm ON mm.source = 'mmimail' AND mm.fk_source = ml.fk_message LEFT JOIN ".$p.'mmiexchanges_link AS l ON l.fk_exchange = mm.fk_exchange AND l.element_type = ml.element_type AND l.fk_element = ml.fk_element AND l.origin = LOWER(ml.matched_by) WHERE l.rowid IS NULL AND ml.fk_message > '.$maxBefore);
check('vérification : aucun lien manquant pour les messages de test', $ownGaps === 0 && $v['missing_body'] === 0);
$st = $mig->migrate($user, 0, $maxBefore);
check('relance : rien à migrer (reprenable, idempotent)', $st['read'] === 0);

// 5. Retour arrière
$mig->dryRun = true;
$rb = $mig->rollback();
check('retour arrière simulé : 2 échanges à supprimer, rien de supprimé', $rb['exchanges_deleted'] === 2 && (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_exchange WHERE rowid IN ('.$ex['A'].','.$ex['B'].')') === 2);
$mig->dryRun = false;
$rb = $mig->rollback();
check('retour arrière : 2 échanges créés supprimés', $rb['exchanges_deleted'] === 2 && (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_exchange WHERE rowid IN ('.$ex['A'].','.$ex['B'].')') === 0);
check('retour arrière : l\'échange préexistant (C) reste', (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$exKnown) === 1);
check('retour arrière : fk_exchange remis à NULL, correspondance vidée', one('SELECT fk_exchange FROM '.$p.'mmimail_location WHERE fk_message = '.$msgs['A']) === null && (int) one('SELECT COUNT(*) FROM '.$p."mmiexchanges_migration_map WHERE source = 'mmimail'") === 0);
check('retour arrière : liens et corps des échanges supprimés retirés', (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_link WHERE fk_exchange IN ('.$ex['A'].','.$ex['B'].')') === 0 && (int) one('SELECT COUNT(*) FROM '.$p.'mmiexchanges_body WHERE fk_exchange IN ('.$ex['A'].','.$ex['B'].')') === 0);

// 6. Nettoyage des données de test
$in = implode(',', $msgs);
foreach (array('mmimail_body', 'mmimail_recipient', 'mmimail_message_link', 'mmimail_location', 'mmimail_attachment', 'mmimail_rule_log') as $t) {
	$db->query('DELETE FROM '.$p.$t.' WHERE fk_message IN ('.$in.')');
}
$db->query('DELETE FROM '.$p.'mmimail_message WHERE rowid IN ('.$in.')');
$db->query('DELETE FROM '.$p.'mmimail_address_link WHERE fk_address IN ('.$aCli.','.$aCom.')');
$db->query('DELETE FROM '.$p.'mmimail_address WHERE rowid IN ('.$aCli.','.$aCom.')');
$db->query('DELETE FROM '.$p.'mmiexchanges_link WHERE fk_exchange = '.$exKnown);
$db->query('DELETE FROM '.$p.'mmiexchanges_participant WHERE fk_exchange = '.$exKnown);
$db->query('DELETE FROM '.$p.'mmiexchanges_body WHERE fk_exchange = '.$exKnown);
$db->query('DELETE FROM '.$p.'mmiexchanges_exchange WHERE rowid = '.$exKnown);
$db->query('DELETE FROM '.$p.'mmiexchanges_address_link WHERE fk_address IN (SELECT rowid FROM (SELECT rowid FROM '.$p."mmiexchanges_address WHERE value LIKE '%-".$tag."@exemple.test') AS t)");
$db->query('DELETE FROM '.$p."mmiexchanges_address WHERE value LIKE '%-".$tag."@exemple.test'");
check('nettoyage : plus aucune trace du scénario', (int) one('SELECT COUNT(*) FROM '.$p."mmimail_message WHERE message_id LIKE '%".$tag."%'") === 0 && (int) one('SELECT COUNT(*) FROM '.$p."mmiexchanges_exchange WHERE ext_ref LIKE '%".$tag."%'") === 0);

// 7. Volume réel (optionnel) : toute la base jetable, puis retour arrière
if (isset($opts['volume'])) {
	$mig->batch = isset($opts['batch']) ? max(1, (int) $opts['batch']) : 500;
	$s = $mig->survey();
	echo '   inventaire : '.$s['messages'].' messages, '.$s['message_links'].' liens, '.$s['already_known_ext_ref'].' Message-ID déjà connus'."\n";
	$t0 = microtime(true);
	$st = $mig->migrate($user, 0, 0);
	$dt = microtime(true) - $t0;
	printf("   migration : lus %d, créés %d, complétés %d, échecs %d, lignes de détail %d, en %.0f s (%.0f messages/s), pic mémoire %.0f Mo\n", $st['read'], $st['created'], $st['merged'], $st['failed'], $st['detail_rows'], $dt, $st['read'] / max(1, $dt), memory_get_peak_usage(true) / 1048576);
	foreach (array_slice($st['errors'], 0, 5) as $e) {
		echo '     ! '.$e."\n";
	}
	check('volume : 0 échec', $st['failed'] === 0 && $st['read'] === (int) $s['to_migrate']);
	$t0 = microtime(true);
	$v = $mig->verify();
	printf("   vérification : %d correspondances, échanges manquants %d, corps manquants %d, liens manquants %d, détail non renseigné %d (%.0f s)\n", $v['checked'], $v['missing_exchange'], $v['missing_body'], $v['missing_links'], $v['detail_unset'], microtime(true) - $t0);
	check('volume : vérification conforme', $v['missing_exchange'] === 0 && $v['missing_body'] === 0 && $v['missing_links'] === 0 && $v['detail_unset'] === 0);
	$t0 = microtime(true);
	$rb = $mig->rollback();
	printf("   retour arrière : %d échanges supprimés, %d correspondances, %d lignes de détail, en %.0f s\n", $rb['exchanges_deleted'], $rb['mapping_deleted'], $rb['detail_reset'], microtime(true) - $t0);
	check('volume : retour arrière complet', (int) one('SELECT COUNT(*) FROM '.$p."mmiexchanges_migration_map WHERE source = 'mmimail'") === 0 && (int) one('SELECT COUNT(*) FROM '.$p."mmiexchanges_exchange WHERE provider = 'mmimail'") === 0);
}

echo ($fails ? "ÉCHEC : $fails contrôle(s) KO\n" : "Tout est vert\n");
exit($fails ? 1 : 0);
