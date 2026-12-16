<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Reprise de l'historique de l'agenda vers les échanges (RM4073, CDC dolibarr-dev ch. 64 § 3, D082).
 * Outil lancé À LA DEMANDE : rien n'est automatique, rien n'est écrit sans --write.
 *
 *   php scripts/mmiexchanges_import_agenda.php --survey
 *       inventaire : par canal et par année, événements, déjà repris, à reprendre, taille des notes,
 *       notes purgeables
 *
 *   php scripts/mmiexchanges_import_agenda.php --import [--channel=email] [--since=AAAA-MM-JJ]
 *       [--until=AAAA-MM-JJ] [--limit=N] [--after-id=N] [--write] [--with-triggers]
 *       reprend les événements pas encore repris (SIMULATION sans --write). Idempotent et reprenable :
 *       relancé, il ne sélectionne que ce qui n'a pas d'échange (fk_actioncomm, ou Message-ID déjà
 *       présent : envoi capturé par RM4071, copie IMAP). Par défaut sans trigger EXCHANGE_CREATE
 *       (historique : les automatismes du CRM n'ont pas à rejouer) ; --with-triggers pour les déclencher.
 *
 *   php scripts/mmiexchanges_import_agenda.php --purge-notes [--limit=N] [--after-id=N] [--write]
 *       vide le corps des emails d'agenda DÉJÀ repris et vérifiés (échange présent, corps non vide) :
 *       l'événement reste (date, code, Message-ID, liens — les relances mmicrm s'y fient), seule sa
 *       note est remplacée par un renvoi vers l'échange (trace courte, D085). Jamais un événement non
 *       repris, jamais un appel ni un SMS. SIMULATION sans --write. Faire une sauvegarde avant.
 *
 *   Options communes : --report=<fichier> (rapport JSON), --batch=N (taille des lots, défaut 200),
 *   --user=<id> (utilisateur des écritures, défaut : premier administrateur), --host=<HTTP_HOST>.
 *
 *   Canaux V2 (D084) : --channel=call (AC_TEL) et --channel=sms (AC_SMS) existent mais exigent
 *   --allow-v2-channels : à n'utiliser qu'une fois les fournisseurs (mmiwildx, mmibrevo) basculés.
 *   Leurs notes ne sont jamais purgées et ils ne gardent pas de trace (l'événement reste tel quel).
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('survey', 'import', 'purge-notes', 'write', 'with-triggers', 'allow-v2-channels',
	'channel::', 'since::', 'until::', 'limit::', 'after-id::', 'batch::', 'report::', 'user::', 'host::'));
define('NOSESSION', '1');
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
define('NOLOGIN', 1);
$_SERVER['HTTP_HOST'] = $opts['host'] ?? 'localhost';
$res = 0;
foreach (array(__DIR__.'/../../../master.inc.php', __DIR__.'/../../../../master.inc.php') as $f) {
	if (!$res && is_file($f)) {
		$res = require $f;
	}
}
if (!$res) {
	fwrite(STDERR, "master.inc.php introuvable\n");
	exit(2);
}
if (!isModEnabled('mmiexchanges')) {
	fwrite(STDERR, "Module mmiexchanges non activé\n");
	exit(2);
}
require_once DOL_DOCUMENT_ROOT.'/core/class/translate.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
if (!class_exists('MmiExchangesAgendaImport')) {
	require_once __DIR__.'/../class/mmiexchangesagendaimport.class.php';
}
$langs = new Translate('', $conf);
$langs->setDefaultLang(getDolGlobalString('MAIN_LANG_DEFAULT', 'fr_FR'));
$langs->load('mmiexchanges@mmiexchanges');

$uid = isset($opts['user']) ? (int) $opts['user'] : 0;
if ($uid <= 0) {
	$r = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
	$uid = ($r && ($o = $db->fetch_object($r))) ? (int) $o->rowid : 1;
}
$user = new User($db);
$user->fetch($uid);
$user->getrights();

$write = isset($opts['write']);
$imp = new MmiExchangesAgendaImport($db);
$imp->dryRun = !$write;
$imp->withTriggers = isset($opts['with-triggers']);
$imp->batch = isset($opts['batch']) ? max(1, (int) $opts['batch']) : 200;
$limit = isset($opts['limit']) ? max(0, (int) $opts['limit']) : 0;

$channel = $opts['channel'] ?? 'email';
$allowed = MmiExchangesAgendaImport::CHANNEL_V1;
if (isset($opts['allow-v2-channels'])) {
	$allowed = array_merge($allowed, MmiExchangesAgendaImport::CHANNEL_V2);
}
if (!in_array($channel, $allowed, true)) {
	fwrite(STDERR, "Canal « ".$channel." » refusé : V1 = email ; call et sms exigent --allow-v2-channels (D084)\n");
	exit(2);
}

$report = array('date' => date('c'), 'write' => $write, 'user' => $uid);
$t0 = microtime(true);
if (isset($opts['survey'])) {
	$s = $imp->survey(isset($opts['allow-v2-channels']) ? array('email', 'call', 'sms') : array('email'));
	$report['survey'] = $s;
	foreach ($s as $ch => $years) {
		echo "== ".$ch."\n";
		printf("%-6s %10s %10s %10s %10s %12s\n", 'année', 'événements', 'repris', 'à reprendre', 'purgeables', 'notes (Mo)');
		foreach ($years as $y => $c) {
			printf("%-6s %10d %10d %10d %10d %12.1f\n", $y, $c['events'], $c['imported'], $c['to_import'], $c['purgeable'], $c['notes_bytes'] / 1048576);
		}
	}
} elseif (isset($opts['import'])) {
	$filters = array('since' => $opts['since'] ?? '', 'until' => $opts['until'] ?? '', 'after_id' => isset($opts['after-id']) ? (int) $opts['after-id'] : 0);
	$s = $imp->import($channel, $user, $filters, $limit);
	$report['import'] = array('channel' => $channel) + $s;
	echo ($write ? 'IMPORT' : 'SIMULATION')." ".$channel." : lus ".$s['read'].", ".($write ? 'enregistrés' : 'à enregistrer')." ".$s['recorded']
		.($write ? ' (créés '.$s['created'].', complétés '.$s['merged'].')' : '').", échecs ".$s['failed'].", dernier id ".$s['last_id']."\n";
	foreach ($s['errors'] as $e) {
		echo "  ! ".$e."\n";
	}
} elseif (isset($opts['purge-notes'])) {
	$s = $imp->purgeNotes($user, $limit, isset($opts['after-id']) ? (int) $opts['after-id'] : 0);
	$report['purge'] = $s;
	echo ($write ? 'PURGE' : 'SIMULATION de purge')." : lus ".$s['read'].", ".($write ? 'vidés' : 'à vider')." ".$s['purged'].", laissés ".$s['skipped']
		.", échecs ".$s['failed'].", ".round($s['freed_bytes'] / 1048576, 1)." Mo\n";
} else {
	fwrite(STDERR, "Choisir --survey, --import ou --purge-notes (voir l'en-tête du script)\n");
	exit(2);
}
$report['seconds'] = round(microtime(true) - $t0, 2);
echo "durée : ".$report['seconds']." s".($write ? '' : ' — rien n\'a été écrit (ajouter --write)')."\n";
if (!empty($opts['report'])) {
	file_put_contents($opts['report'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	echo "rapport : ".$opts['report']."\n";
}
exit(empty($s['failed']) ? 0 : 1);
