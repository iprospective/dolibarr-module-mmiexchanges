<?php
/* Tests unitaires (sans base) de la préparation des données d'un échange (RM4069).
 * php test/unit/exchange_data_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchange.class.php');

$err = '';
check('canal manquant refusé', MmiExchange::prepareData(array('direction' => 'in', 'date' => time()), $err) === false && $err === 'Missing channel');
check('canal inconnu refusé', MmiExchange::prepareData(array('channel' => 'fax', 'direction' => 'in', 'date' => time()), $err) === false);
check('sens inconnu refusé', MmiExchange::prepareData(array('channel' => 'email', 'direction' => 'up', 'date' => time()), $err) === false);
check('date illisible refusée', MmiExchange::prepareData(array('channel' => 'email', 'direction' => 'in', 'date' => 'hier soir peut-être'), $err) === false);

$d = MmiExchange::prepareData(array(
	'channel' => 'email', 'direction' => 'in', 'date' => '2026-12-11 10:00:00',
	'ext_ref' => '<ABC123@mail.example.com>', 'body_text' => "Bonjour,\n\n  merci   pour le devis.",
	'participants' => array(array('role' => 'from', 'value' => 'Client <client@exemple.fr>'), array('role' => 'to', 'value' => '04 51 68 06 74'), array('role' => 'boss', 'value' => 'x@y.fr'), array('role' => 'cc', 'value' => '')),
	'links' => array(array('element_type' => 'propal', 'fk_element' => 12), array('element_type' => 'projet', 'fk_element' => 0), array('element_type' => 'societe', 'fk_element' => 5, 'origin' => 'manuel')),
), $err);
check('données valides acceptées', is_array($d));
check('date convertie en timestamp', $d['date'] === strtotime('2026-12-11 10:00:00'));
check('Message-ID sans chevrons', $d['ext_ref'] === 'ABC123@mail.example.com');
check('fournisseur par défaut', $d['provider'] === 'unknown');
check('catégorie par défaut', $d['category'] === 'normal');
check('extrait sur une ligne', $d['excerpt'] === 'Bonjour, merci pour le devis.');
check('participants : rôle inconnu et valeur vide écartés', count($d['participants']) === 2);
check('participants : genre deviné', $d['participants'][0]['kind'] === 'email' && $d['participants'][1]['kind'] === 'phone');
check('liens : id vide écarté', count($d['links']) === 2);
check('liens : origine par défaut « provider »', $d['links'][0]['origin'] === 'provider');
check('liens : origine fournie gardée', $d['links'][1]['origin'] === 'manuel');

$a = MmiExchange::prepareData(array('channel' => 'sms', 'direction' => 'out', 'date' => 1765440000, 'subject' => 'x', 'participants' => array(array('role' => 'to', 'value' => '0612345678'))), $err);
$b = MmiExchange::prepareData(array('channel' => 'sms', 'direction' => 'out', 'date' => 1765440000, 'subject' => 'x', 'participants' => array(array('role' => 'to', 'value' => '0612345678'))), $err);
check('référence de repli stable', $a['ext_ref'] === $b['ext_ref'] && strpos($a['ext_ref'], 'sha1:') === 0);
check('référence externe : autre canal inchangé', MmiExchange::normalizeExtRef('call', 'wildx:42') === 'wildx:42');
check('extrait borné à 250 caractères', mb_strlen(MmiExchange::makeExcerpt(str_repeat('é', 400))) === 250);

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
