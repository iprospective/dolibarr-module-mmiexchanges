<?php
/* Tests unitaires (sans base) des domaines déclarés (RM4300).
 * php test/unit/domain_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchangedomain.class.php');

$D = 'MmiExchangeDomain';
foreach (array(
	array('Exemple.FR', 'exemple.fr'),
	array('  @exemple.fr ', 'exemple.fr'),
	array('jean.dupont@Exemple.fr', 'exemple.fr'),
	array('https://www.exemple.fr/contact?x=1', 'exemple.fr'),
	array('www.exemple.fr/', 'exemple.fr'),
	array('exemple', ''),
	array('a b.fr', ''),
	array('', ''),
	array('-exemple.fr', ''),
) as $c) {
	check('normalize « '.$c[0].' » → « '.$c[1].' »', $D::normalize($c[0]) === $c[1]);
}
check('domainOf', $D::domainOf('jean@Mail.Exemple.fr') === 'mail.exemple.fr' && $D::domainOf('sans arobase') === '');
$own = $D::ownDomains('iprospective.fr, @pisceen.com ; pisceen.com');
check('domaines de l\'entreprise dédoublonnés', $own === array('iprospective.fr', 'pisceen.com'));
check('domaine de l\'entreprise, sous-domaine compris', $D::isOwn('mail.pisceen.com', $own) && $D::isOwn('x@pisceen.com', $own) && !$D::isOwn('pisceen.fr', $own));

$decl = array(
	'exemple.fr' => array('fk_soc' => 10, 'with_subdomains' => 1),
	'hebergeur.com' => array('fk_soc' => 20, 'with_subdomains' => 0),
	'clients.hebergeur.com' => array('fk_soc' => 30, 'with_subdomains' => 1),
);
check('résolution exacte', $D::resolveIn('jean@exemple.fr', $decl, array()) === 10);
check('sous-domaine d\'un domaine avec sous-domaines', $D::resolveIn('a@mail.exemple.fr', $decl, array()) === 10);
check('sous-domaine d\'un domaine exact seulement : rien', $D::resolveIn('a@x.hebergeur.com', $decl, array()) === 0);
check('le plus précis l\'emporte', $D::resolveIn('a@b.clients.hebergeur.com', $decl, array()) === 30);
check('domaine de l\'entreprise : jamais un tiers', $D::resolveIn('a@exemple.fr', $decl, array('exemple.fr')) === 0);
check('inconnu', $D::resolveIn('a@autre.fr', $decl, array()) === 0);

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
