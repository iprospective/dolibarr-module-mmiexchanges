<?php
/* Tests unitaires (sans base) de la conversion d'un message mmimail en données record() (RM4243).
 * php test/unit/migrate_mmimail_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
require_once dirname(__DIR__, 2).'/class/mmiexchangesmmimailmigration.class.php';

$m = (object) array('rowid' => 7, 'message_id' => ' <Abc.123@Mail.Example.com> ', 'direction' => 'out', 'subject' => 'Re: devis',
	'thread_key' => 'abc.123@mail.example.com', 'has_attachments' => 1, 'fk_actioncomm' => 55, 'date_msg' => '2026-12-01 10:00:00');
$ctx = array(
	'date' => 1764583200, 'entity' => 2, 'private' => true, 'body' => "Bonjour,\nvoici le devis.",
	'participants' => array(array('role' => 'from', 'kind' => 'email', 'value' => 'a@exemple.fr', 'name' => 'A'), array('role' => 'to', 'kind' => 'email', 'value' => 'b@exemple.fr', 'name' => '')),
	'links' => array(
		array('element_type' => 'propal', 'fk_element' => 12, 'matched_by' => 'ref'),
		array('element_type' => 'societe', 'fk_element' => 3, 'matched_by' => 'agenda'),
		array('element_type' => 'propal', 'fk_element' => 12, 'matched_by' => 'trackid'),
		array('element_type' => 'facture', 'fk_element' => 9, 'matched_by' => 'Rule'),
		array('element_type' => 'projet', 'fk_element' => 4, 'matched_by' => 'n\'importe-quoi'),
	),
);
$d = MmiExchangesMmimailMigration::buildRecord($m, $ctx);
check('canal email, fournisseur mmimail', $d['channel'] === 'email' && $d['provider'] === 'mmimail');
check('sens repris', $d['direction'] === 'out' && MmiExchangesMmimailMigration::buildRecord((object) array_merge((array) $m, array('direction' => 'in')), $ctx)['direction'] === 'in');
check('sens inattendu -> in', MmiExchangesMmimailMigration::buildRecord((object) array_merge((array) $m, array('direction' => '')), $ctx)['direction'] === 'in');
check('ext_ref = message_id (normalisé par record)', $d['ext_ref'] === ' <Abc.123@Mail.Example.com> ' && MmiExchange::normalizeExtRef('email', $d['ext_ref']) === 'Abc.123@Mail.Example.com');
check('fil, date, entité, agenda, pièce jointe', $d['thread_key'] === 'abc.123@mail.example.com' && $d['date'] === 1764583200 && $d['entity'] === 2 && $d['fk_actioncomm'] === 55 && $d['has_attachments'] === 1);
check('privé', $d['is_private'] === 1 && MmiExchangesMmimailMigration::buildRecord($m, array_merge($ctx, array('private' => false)))['is_private'] === 0);
check('corps', $d['body_text'] === "Bonjour,\nvoici le devis.");
check('sans corps : pas de body_text', !isset(MmiExchangesMmimailMigration::buildRecord($m, array_merge($ctx, array('body' => null)))['body_text']));
check('participants transmis', count($d['participants']) === 2 && $d['participants'][0]['role'] === 'from');
$o = array_map(function ($l) {
	return $l['element_type'].':'.$l['fk_element'].':'.$l['origin'];
}, $d['links']);
check('matched_by reporté tel quel en origine', in_array('propal:12:ref', $o) && in_array('societe:3:agenda', $o) && in_array('propal:12:trackid', $o));
check('même objet sous deux origines : deux liens', count(array_filter($o, function ($x) {
	return strpos($x, 'propal:12:') === 0;
})) === 2);
check('casse ramenée en minuscules', in_array('facture:9:rule', $o));
check('matched_by hors forme -> provider', in_array('projet:4:provider', $o));
$err = '';
$p = MmiExchange::prepareData($d, $err);
check('données acceptées par l\'API (prepareData)', is_array($p) && $p['ext_ref'] === 'Abc.123@Mail.Example.com' && count($p['links']) === 5);
check('expression SQL de normalisation', MmiExchangesMmimailMigration::sqlExtRef('m.message_id') === "TRIM(BOTH '>' FROM TRIM(BOTH '<' FROM TRIM(m.message_id)))");
check('tables de détail visées', MmiExchangesMmimailMigration::DETAIL_TABLES === array('mmimail_location', 'mmimail_attachment', 'mmimail_rule_log'));

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
