<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Recalcul complet des rattachements des échanges (RM4196) : pour chaque tiers, contact et utilisateur,
 * ses correspondants (emails, téléphones) et ses domaines déclarés, puis les liens déduits de ses
 * échanges (origines sender / recipient / domain). Les liens posés à la main, par le fournisseur ou le
 * fil ne sont jamais touchés.
 *
 * Usage :
 *   php scripts/mmiexchanges_rematch.php                      essai à blanc : compte sans rien écrire
 *   php scripts/mmiexchanges_rematch.php --write              écrit
 *   options : --type=societe|socpeople|user (défaut : les trois) --limit=N (fiches par type)
 *             --from-id=N (reprise : fiches d'id > N) --host=<HTTP_HOST du conf.php>
 * Reprenable : relancé, il ne refait que ce qui manque (l'écart voulu / existant est recalculé).
 */

if (PHP_SAPI !== 'cli') {
	die('CLI only');
}
$opts = getopt('', array('write', 'type::', 'limit::', 'from-id::', 'host::'));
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
if (!class_exists('MmiExchangeRelink')) {
	require_once __DIR__.'/../class/mmiexchangerelink.class.php';
}

$write = isset($opts['write']);
$types = isset($opts['type']) ? array($opts['type']) : array('societe', 'socpeople', 'user');
$limit = isset($opts['limit']) ? max(0, (int) $opts['limit']) : 0;
$fromId = isset($opts['from-id']) ? max(0, (int) $opts['from-id']) : 0;

$relink = new MmiExchangeRelink($db);
$relink->dryRun = !$write;
$tables = array(
	'societe' => array('societe', 'phone, fax, email', 'societe'),
	'socpeople' => array('socpeople', 'phone, phone_mobile, phone_perso, email', 'contact'),
	'user' => array('user', 'office_phone, user_mobile, personal_mobile, email', 'user'),
);
echo ($write ? 'ÉCRITURE' : 'ESSAI À BLANC (--write pour écrire)')."\n";

$lastId = array();
foreach ($types as $type) {
	if (!isset($tables[$type])) {
		fwrite(STDERR, "Type inconnu : ".$type."\n");
		exit(2);
	}
	list($table, $cols, $entityKey) = $tables[$type];
	$sql = 'SELECT t.rowid, '.preg_replace('/(\w+)/', 't.$1', $cols);
	if ($type === 'societe' && MmiExchangeRelink::hasDomainField($db)) {
		$sql .= ', ef.'.MmiExchangeRelink::DOMAIN_FIELD.' AS domains';
	}
	$sql .= ' FROM '.$db->prefix().$table.' AS t';
	if ($type === 'societe' && MmiExchangeRelink::hasDomainField($db)) {
		$sql .= ' LEFT JOIN '.$db->prefix().'societe_extrafields AS ef ON ef.fk_object = t.rowid';
	}
	$sql .= ' WHERE t.entity IN ('.getEntity($entityKey).') AND t.rowid > '.$fromId.' ORDER BY t.rowid';
	if ($limit > 0) {
		$sql .= $db->plimit($limit, 0);
	}
	$resql = $db->query($sql);
	if (!$resql) {
		fwrite(STDERR, $db->lasterror()."\n");
		exit(1);
	}
	$n = 0;
	$errors = 0;
	while ($row = $db->fetch_object($resql)) {
		$obj = clone $row;
		$obj->array_options = array();
		if ($type === 'socpeople') {
			$obj->phone_pro = $row->phone;
		}
		if (!empty($row->domains)) {
			$obj->array_options['options_'.MmiExchangeRelink::DOMAIN_FIELD] = $row->domains;
		}
		$r = $relink->relinkRecord($type, (int) $row->rowid, MmiExchangeRelink::collectValues($type, $obj), 0);
		if ($r < 0) {
			$errors++;
		}
		$n++;
		$lastId[$type] = (int) $row->rowid;
	}
	echo sprintf("%-10s %6d fiche(s) lue(s), dernier id %s%s\n", $type, $n, isset($lastId[$type]) ? $lastId[$type] : '-', $errors ? ', '.$errors.' erreur(s)' : '');
}
$s = $relink->stats;
echo sprintf("Correspondants : +%d / -%d rattachement(s) ; liens d'échanges : +%d / -%d ; %d échange(s) touché(s)%s\n",
	$s['address_links_added'], $s['address_links_removed'], $s['links_added'], $s['links_removed'], $s['exchanges'], $write ? '' : ' (rien écrit)');
if ($limit > 0 && !empty($lastId)) {
	echo 'Reprise : --from-id='.min($lastId)." (avec le même --type)\n";
}
exit(0);
