<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Recalcul des compteurs des correspondants (nb_exchanges, date du dernier échange) et des fils
 * (nombre, dates, dernier sens), en deux requêtes groupées (RM4243). Après une reprise en mode lot,
 * ou pour réparer des compteurs faux.
 *
 * Usage :
 *   php scripts/mmiexchanges_recount.php            compte les compteurs faux, n'écrit rien
 *   php scripts/mmiexchanges_recount.php --write    recalcule
 *   option : --host=<HTTP_HOST du conf.php>
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('write', 'host::'));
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
require_once __DIR__.'/../class/mmiexchange.class.php';

$p = $db->prefix();
$count = function ($sql) use ($db) {
	$r = $db->query($sql);
	return $r ? (int) $db->fetch_object($r)->n : -1;
};
$badA = 'SELECT COUNT(*) AS n FROM '.$p.'mmiexchanges_address AS a WHERE a.nb_exchanges <> (SELECT COUNT(DISTINCT x.fk_exchange) FROM '.$p.'mmiexchanges_participant AS x WHERE x.fk_address = a.rowid)';
$badC = 'SELECT COUNT(*) AS n FROM '.$p.'mmiexchanges_conversation AS c WHERE c.nb_exchanges <> (SELECT COUNT(*) FROM '.$p.'mmiexchanges_exchange AS e WHERE e.fk_conversation = c.rowid)';
echo 'compteurs faux : correspondants '.$count($badA).', fils '.$count($badC)."\n";
if (!isset($opts['write'])) {
	echo "Relancer avec --write pour recalculer.\n";
	exit(0);
}
$t = microtime(true);
$out = MmiExchange::recountAll($db);
printf("recalculé en %.1f s : %d correspondants, %d fils modifiés\n", microtime(true) - $t, $out['addresses'], $out['conversations']);
echo 'compteurs faux après : correspondants '.$count($badA).', fils '.$count($badC)."\n";
