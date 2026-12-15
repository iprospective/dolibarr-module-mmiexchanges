<?php
/* Tests unitaires (sans base) de l'onglet « Échanges » (RM4070).
 * php test/unit/tab_test.php
 */
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 2).'/class/mmiexchange.class.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangestab.class.php';

check('clé de fiche du tiers', MmiExchangesTab::keyOfElement('societe') === 'thirdparty');
check('clé de fiche du devis', MmiExchangesTab::keyOfElement('propal') === 'propal');
check('type inconnu sans onglet', MmiExchangesTab::keyOfElement('ticket') === '');
check('réglage lu (espaces, doublons, inconnus écartés)', MmiExchangesTab::enabledKeys(' thirdparty, Propal ;propal,ticket ') === array('thirdparty', 'propal'));
check('réglage vide = aucune fiche', MmiExchangesTab::enabledKeys('') === array());

$tabs = MmiExchangesTab::tabsForDescriptor();
check('6 onglets déclarés', count($tabs) === 6);
$t = $tabs[0]['data'];
check('onglet tiers : type et url', strpos($t, 'thirdparty:+mmiexchanges:MMIExchangesTabTitle:mmiexchanges@mmiexchanges:') === 0
	&& substr($t, -strlen('/mmiexchanges/exchanges.php?objecttype=societe&id=__ID__')) === '/mmiexchanges/exchanges.php?objecttype=societe&id=__ID__');
$cond = MmiExchangesTab::tabCondition('thirdparty');
check('condition : droit de lecture', strpos($cond, '$user->hasRight("mmiexchanges", "read")') === 0);
check('condition : pas de double onglet avec mmimail', strpos($cond, '!isModEnabled("mmimail")') !== false && strpos($cond, 'MMIEXCHANGES_TAB_WITH_MMIMAIL') !== false);
check('condition : sans « : » (séparateur des onglets)', strpos($cond, ':') === false);
// Caractères admis par dol_eval en mode chaîne simple (verifCond) : lettres, chiffres, espaces et ^$_+-.*>&|=!?():"',/@
check('condition : ni point ni crochet (refusés par dol_eval)', strpos($cond, '.') === false && strpbrk($cond, '[]') === false);
check('condition : caractères admis par verifCond', !preg_match('/[^a-z0-9\s'.preg_quote('^$_+-.*>&|=!?():"\',/@', '/').']/i', $cond));

$f = MmiExchangesTab::filtersFromInput(array('channel' => 'email', 'direction' => 'sideways', 'category' => 'auto', 'date_from' => '1700000000', 'date_to' => ''));
check('filtres : valeurs connues gardées, inconnues écartées', $f === array('channel' => 'email', 'category' => 'auto', 'date_from' => 1700000000));
check('filtres vides', MmiExchangesTab::filtersFromInput(array()) === array());

$rows = MmiExchangesTab::mergeRows(
	array(array('id' => 1, 'date_exchange' => 100), array('id' => 2, 'date_exchange' => 300)),
	array(array('date' => 200, 'subject' => 'hook'), array('subject' => 'sans date'), 'pas un tableau')
);
check('fusion : 3 lignes, sans date écartée', count($rows) === 3);
check('fusion : ordre du plus récent au plus ancien', array_column($rows, 'ts') === array(300, 200, 100));
check('fusion : origine des lignes', array_column($rows, 'kind') === array('exchange', 'hook', 'exchange'));

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
