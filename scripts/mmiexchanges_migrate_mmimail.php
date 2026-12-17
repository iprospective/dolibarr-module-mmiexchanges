<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Migration des données de mmimail vers les tables communes de mmiexchanges (RM4243, partie données de
 * RM4072). Outil lancé À LA DEMANDE : rien n'est écrit sans --write. Voir l'en-tête de
 * class/mmiexchangesmmimailmigration.class.php pour le détail et le partage des rôles avec le lot mmimail.
 *
 *   php scripts/mmiexchanges_migrate_mmimail.php --survey
 *       inventaire : messages, déjà migrés, à migrer, corps, destinataires, liens, déjà connus par Message-ID,
 *       lignes des tables de détail, schéma à préparer
 *
 *   php scripts/mmiexchanges_migrate_mmimail.php --migrate [--limit=N] [--after-id=N] [--write]
 *       [--with-triggers] [--private=location|none]
 *       migre les messages pas encore migrés (SIMULATION sans --write) ; reprenable : relancé, il ne
 *       sélectionne que les messages sans correspondance. AVANT : sauvegarde de la base.
 *
 *   php scripts/mmiexchanges_migrate_mmimail.php --verify
 *       contrôle : échange présent pour chaque message, corps, liens par origine, tables de détail
 *
 *   php scripts/mmiexchanges_migrate_mmimail.php --rollback [--write]
 *       retour arrière : supprime les échanges CRÉÉS par la migration, remet fk_exchange à NULL dans les
 *       tables de mmimail, vide la correspondance (SIMULATION sans --write)
 *
 *   Options communes : --report=<fichier> (rapport JSON), --batch=N (défaut 200), --user=<id> (défaut :
 *   premier administrateur), --host=<HTTP_HOST>.
 *
 *   POINT DE COORDINATION (lot mmimail) : --migrate --write ajoute la colonne fk_exchange (et son index) à
 *   llx_mmimail_location, llx_mmimail_attachment et llx_mmimail_rule_log, à côté de fk_message qui reste.
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('survey', 'migrate', 'verify', 'rollback', 'write', 'with-triggers',
	'limit::', 'after-id::', 'batch::', 'report::', 'user::', 'host::', 'private::'));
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
// La copie du module qui porte ce script (worktree compris).
foreach (array('mmiexchangeaddress', 'mmiexchange', 'mmiexchangerelink', 'mmiexchangesmmimailmigration') as $c) {
	require_once __DIR__.'/../class/'.$c.'.class.php';
}
$langs = new Translate('', $conf);
$langs->setDefaultLang(getDolGlobalString('MAIN_LANG_DEFAULT', 'fr_FR'));

$uid = isset($opts['user']) ? (int) $opts['user'] : 0;
if ($uid <= 0) {
	$r = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
	$uid = ($r && ($o = $db->fetch_object($r))) ? (int) $o->rowid : 1;
}
$user = new User($db);
$user->fetch($uid);
$user->getrights();

$write = isset($opts['write']);
$mig = new MmiExchangesMmimailMigration($db);
$mig->dryRun = !$write;
$mig->withTriggers = isset($opts['with-triggers']);
$mig->batch = isset($opts['batch']) ? max(1, (int) $opts['batch']) : 200;
$mig->privateMode = (($opts['private'] ?? 'location') === 'none') ? 'none' : 'location';

$report = array('date' => date('c'), 'write' => $write, 'user' => $uid);
$t0 = microtime(true);
if (isset($opts['survey'])) {
	$s = $mig->survey();
	$report['survey'] = $s;
	foreach ($s as $k => $v) {
		echo str_pad($k, 28).' '.(is_array($v) ? (count($v) ? implode(' ; ', $v) : '—') : var_export($v, true))."\n";
	}
} elseif (isset($opts['migrate'])) {
	$s = $mig->migrate($user, isset($opts['limit']) ? max(0, (int) $opts['limit']) : 0, isset($opts['after-id']) ? (int) $opts['after-id'] : 0);
	$report['migrate'] = $s;
	foreach ($s['schema'] as $a) {
		echo ($write ? 'SCHÉMA ' : 'SCHÉMA (à faire) ').$a."\n";
	}
	echo ($write ? 'MIGRATION' : 'SIMULATION').' : lus '.$s['read'].', '.($write ? 'enregistrés' : 'valides').' '.$s['recorded']
		.($write ? ' (créés '.$s['created'].', complétés '.$s['merged'].', lignes de détail '.$s['detail_rows'].', rattachements manuels d\'adresses '.$s['manual_address_links'].')' : '')
		.', échecs '.$s['failed'].', dernier id '.$s['last_id']."\n";
	foreach (array_slice($s['errors'], 0, 20) as $e) {
		echo '  ! '.$e."\n";
	}
} elseif (isset($opts['verify'])) {
	$s = $mig->verify();
	$report['verify'] = $s;
	echo 'VÉRIFICATION : '.$s['checked'].' correspondances ; échanges manquants '.$s['missing_exchange'].', corps manquants '.$s['missing_body']
		.', liens manquants '.$s['missing_links'].', lignes de détail non renseignées '.$s['detail_unset']."\n";
	echo (($s['missing_exchange'] + $s['missing_body'] + $s['missing_links'] + $s['detail_unset']) === 0 ? "CONFORME\n" : "ÉCARTS\n");
} elseif (isset($opts['rollback'])) {
	$s = $mig->rollback();
	$report['rollback'] = $s;
	echo ($write ? 'RETOUR ARRIÈRE' : 'SIMULATION de retour arrière').' : échanges supprimés '.$s['exchanges_deleted'].', correspondances '.$s['mapping_deleted']
		.($write ? ', lignes de détail remises à NULL '.$s['detail_reset'] : '')."\n";
} else {
	fwrite(STDERR, "Choisir --survey, --migrate, --verify ou --rollback (voir l'en-tête du script)\n");
	exit(2);
}
$report['duration_s'] = round(microtime(true) - $t0, 2);
echo 'durée : '.$report['duration_s'].' s'.($write ? '' : ' — rien n\'a été écrit (ajouter --write)')."\n";
if (!empty($opts['report'])) {
	file_put_contents($opts['report'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	echo 'rapport : '.$opts['report']."\n";
}
exit(0);
