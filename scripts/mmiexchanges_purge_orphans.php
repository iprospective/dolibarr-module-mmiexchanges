<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Rattrapage des liens orphelins (RM4275) : liens d'échanges et rattachements de correspondants vers
 * des fiches ou documents Dolibarr qui n'existent plus (supprimés avant les triggers de suppression,
 * ou en SQL direct). Les échanges restent.
 *
 * Usage :
 *   php scripts/mmiexchanges_purge_orphans.php            essai à blanc : compte sans rien écrire
 *   php scripts/mmiexchanges_purge_orphans.php --write    retire les liens orphelins
 *   options : --host=<HTTP_HOST du conf.php>
 *             --exchange=ID[,ID…] (limiter aux liens de ces échanges ; rattachements de correspondants non traités)
 * Rejouable : relancé, il ne trouve plus rien.
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('write', 'host::', 'exchange::'));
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
require_once __DIR__.'/../class/mmiexchangerelink.class.php';

$relink = new MmiExchangeRelink($db);
$relink->dryRun = !isset($opts['write']);
$db->begin();
$out = $relink->purgeOrphans(isset($opts['exchange']) ? explode(',', (string) $opts['exchange']) : array());
$db->commit();

echo ($relink->dryRun ? '[essai à blanc] ' : '').'liens orphelins : '.$out['links'].', rattachements de correspondants orphelins : '.$out['address_links'].', échanges touchés : '.$out['exchanges']."\n";
foreach ($out['by_type'] as $type => $n) {
	echo '  '.$type.' : '.$n."\n";
}
if ($relink->dryRun && ($out['links'] || $out['address_links'])) {
	echo "Relancer avec --write pour les retirer.\n";
}
