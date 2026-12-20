<?php
/* Tests unitaires (sans base) du recalcul des rattachements (RM4196).
 * php test/unit/relink_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchangerelink.class.php');

$R = 'MmiExchangeRelink';
check('domaine grand public', $R::isPublicDomain('Gmail.com', ''));
check('domaine d\'entreprise', !$R::isPublicDomain('exemple.fr', ''));
check('domaine grand public ajouté par réglage', $R::isPublicDomain('monfai.fr', 'monfai.fr, autre.fr'));
check('domaine vide = ignoré', $R::isPublicDomain('', ''));
check('domaines : liste nettoyée', $R::parseDomains(' Exemple.FR, @exemple.com; https://www.site.fr/contact  exemple.fr', '') === array('exemple.fr', 'exemple.com', 'www.site.fr'));
check('domaines : grand public écartés', $R::parseDomains('gmail.com, exemple.fr, orange.fr', '') === array('exemple.fr'));
check('domaines : invalides écartés', $R::parseDomains('localhost, a b, exemple', '') === array());

$GLOBALS['TEST_CONF']['MMIEXCHANGES_DEFAULT_COUNTRY'] = 'FR';
$contact = (object) array('email' => ' Jean@Exemple.FR ', 'phone_pro' => '04 51 68 06 74', 'phone_mobile' => '06.12.34.56.78', 'phone_perso' => '',
	'array_options' => array('options_email2' => 'jean.dupont@perso.fr', 'options_note' => 'pas@ici'));
$v = $R::collectValues('socpeople', $contact);
check('contact : emails (fiche + extrafield « email »)', $v['email'] === array('jean@exemple.fr', 'jean.dupont@perso.fr'));
check('contact : téléphones normalisés', $v['phone'] === array('+33451680674', '+33612345678'));
check('contact : pas de domaines', $v['domain'] === array());

$soc = (object) array('email' => 'contact@exemple.fr', 'phone' => '0451680674', 'fax' => '',
	'array_options' => array('options_mmiexchanges_domains' => 'exemple.fr, gmail.com'));
$v = $R::collectValues('societe', $soc);
check('tiers : email', $v['email'] === array('contact@exemple.fr'));
check('tiers : téléphone', $v['phone'] === array('+33451680674'));
check('tiers : plus de domaines lus dans l\'extrafield (table llx_mmiexchanges_domain, RM4300)', $v['domain'] === array());

$u = (object) array('email' => 'moi@exemple.fr', 'office_phone' => '04 51 68 06 74', 'user_mobile' => '04 51 68 06 74', 'personal_mobile' => '');
$v = $R::collectValues('user', $u);
check('utilisateur : doublon de numéro dédoublonné', $v['phone'] === array('+33451680674'));
check('origines possédées par le recalcul', $R::DERIVED_ORIGINS === array('sender', 'recipient', 'domain'));

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
