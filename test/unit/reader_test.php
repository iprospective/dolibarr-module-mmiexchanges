<?php
/* Test unitaire (sans base) des outils de MmiExchangeReader (RM4074).
 * php8.3 test/unit/reader_test.php
 */
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangereader.class.php';

/** Base factice : échappement et dates seulement. */
class FakeDb
{
	public function escape($s)
	{
		return addslashes($s);
	}
	public function idate($t)
	{
		return gmdate('Y-m-d H:i:s', $t);
	}
}
$db = new FakeDb();

check('normalizeIds : entiers positifs uniques', MmiExchangeReader::normalizeIds(array('3', 3, 0, -2, 'x', 7)) === array(3, 7));
check('normalizeIds : valeur seule', MmiExchangeReader::normalizeIds(5) === array(5));
check('normalizeIds : borné', count(MmiExchangeReader::normalizeIds(range(1, 20000))) === MmiExchangeReader::MAX_LIMIT * 20);
check('clampLimit : défaut 50', MmiExchangeReader::clampLimit(0) === 50);
check('clampLimit : plafond', MmiExchangeReader::clampLimit(100000) === MmiExchangeReader::MAX_LIMIT);
check('clampLimit : valeur', MmiExchangeReader::clampLimit(30) === 30);

$sql = MmiExchangeReader::exchangeFilterSql($db, array('channel' => 'email', 'direction' => array('in'), 'category' => array('normal', 'auto')), 'e');
check('filtre canal', strpos($sql, "e.channel IN ('email')") !== false);
check('filtre sens', strpos($sql, "e.direction IN ('in')") !== false);
check('filtre catégorie multiple', strpos($sql, "e.category IN ('normal','auto')") !== false);
check('filtre vide ignoré', MmiExchangeReader::exchangeFilterSql($db, array('channel' => '', 'direction' => array()), 'e') === '');
$sql = MmiExchangeReader::exchangeFilterSql($db, array('date_from' => 0, 'date_after' => 86400), 'l');
check('date_after stricte', strpos($sql, "l.date_exchange > '1970-01-02 00:00:00'") !== false);
check('date_from à 0 ignorée', strpos($sql, '>=') === false);
check('échappement', strpos(MmiExchangeReader::exchangeFilterSql($db, array('channel' => "e'x"), 'e'), "'e\\'x'") !== false);
check('types lus avec droits : tiers, contact, projet, devis, commande, facture',
	array_keys(MmiExchangeReader::OBJECTS) === array('societe', 'socpeople', 'projet', 'propal', 'commande', 'facture'));

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
