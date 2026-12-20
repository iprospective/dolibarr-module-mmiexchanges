<?php
/* Tests unitaires (sans base) des propositions de domaine supposé (RM4295).
 * php test/unit/domainsuggest_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchangedomainsuggest.class.php');

$S = 'MmiExchangeDomainSuggest';
check('nom : formes juridiques et mots vides retirés', $S::nameTokens('SARL Les Piscines du Sud') === array('piscines', 'sud'));
check('nom : accents, ponctuation, « & » et « Cie »', $S::nameTokens('Étaient-là & Cie') === array('etaient'));
check('domaine : libellé', $S::domainLabel('dupont-piscines.fr') === 'dupont-piscines');
check('domaine : sous-domaine technique ignoré', $S::domainLabel('mail.dupont.fr') === 'dupont');
check('domaine : co.uk', $S::domainLabel('www.dupont.co.uk') === 'dupont');
check('domaine : zone .nom.fr', $S::domainLabel('lheureux.nom.fr') === 'lheureux');

$ok = array(
	array('Dupont', 'dupont.fr', 1.0),
	array('Piscines Dupont SARL', 'dupont-piscines.fr', 0.95),
	array('Dupont Piscines', 'dupontpiscines.com', 1.0),
	array('Dupont Piscines Sud', 'dupontpiscines.fr', 0.9),
	array('Marescot Luc', 'marescot.eu', 0.95),
	array('Bâtiment Travaux Publics Rhône', 'btpr.fr', 0.85),
	array('Aquaconcept', 'aqua-concept.fr', 1.0),
	array('Piscinelle', 'piscinel.fr', 0.8),
	array('Piscines Dupont', 'piscines-dupont.fr', 0.95),
);
foreach ($ok as $c) {
	$s = $S::score($c[0], $c[1]);
	check('proche : « '.$c[0].' » ↔ '.$c[1].' ('.$s.')', $s >= $S::MIN_SCORE);
}
$ko = array(
	array('Dupont', 'durand.fr'),
	array('Piscines Dupont', 'piscines.fr'),		// un seul mot générique du métier
	array('Piscines Dupont', 'piscines-sud.fr'),	// seulement des mots génériques
	array('SARL', 'sarl.fr'),					// nom vide après nettoyage
	array('Martin', 'martinique-voyages.fr'),
	array('Bleu', 'bleu.fr.x'),
	array('Fabre Jean Marc', 'fabre.la'),			// nom de famille seul d'un particulier
	array('nom prénom', 'lheureux.nom.fr'),		// zone .nom.fr
	array('Piscines Dupont', 'dupont.fr'),			// un mot sur deux
);
foreach ($ko as $c) {
	$s = $S::score($c[0], $c[1]);
	check('éloigné : « '.$c[0].' » ↔ '.$c[1].' ('.$s.')', $s < $S::MIN_SCORE);
}

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
