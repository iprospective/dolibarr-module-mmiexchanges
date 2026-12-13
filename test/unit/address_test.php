<?php
/* Tests unitaires (sans base) de la normalisation des correspondants (RM4069).
 * php test/unit/address_test.php
 */
require __DIR__.'/bootstrap.php';
dol_include_once('/mmiexchanges/class/mmiexchangeaddress.class.php');

$e = 'email';
$p = 'phone';
check('email : minuscules', MmiExchangeAddress::normalize($e, ' Jean.Dupont@Orange.FR ') === 'jean.dupont@orange.fr');
check('email : forme « Nom <adresse> »', MmiExchangeAddress::normalize($e, '"Jean Dupont" <Jean@Exemple.com>') === 'jean@exemple.com');
check('email : invalide → vide', MmiExchangeAddress::normalize($e, 'pas une adresse') === '');
check('tél : national FR', MmiExchangeAddress::normalize($p, '06 12 34 56 78', 'FR') === '+33612345678');
check('tél : points', MmiExchangeAddress::normalize($p, '04.51.68.06.74', 'FR') === '+33451680674');
check('tél : déjà international', MmiExchangeAddress::normalize($p, '+33 6 12 34 56 78', 'FR') === '+33612345678');
check('tél : préfixe 00', MmiExchangeAddress::normalize($p, '0033612345678', 'FR') === '+33612345678');
check('tél : « +33 (0)6… »', MmiExchangeAddress::normalize($p, '+33 (0)6 12 34 56 78', 'FR') === '+33612345678');
check('tél : Belgique', MmiExchangeAddress::normalize($p, '0470 12 34 56', 'BE') === '+32470123456');
check('tél : Italie garde le 0', MmiExchangeAddress::normalize($p, '06 1234 5678', 'IT') === '+390612345678');
check('tél : trop court → vide', MmiExchangeAddress::normalize($p, '3615', 'FR') === '');
check('tél : pays inconnu → vide', MmiExchangeAddress::normalize($p, '0612345678', 'ZZ') === '');
$GLOBALS['TEST_CONF']['MMIEXCHANGES_DEFAULT_COUNTRY'] = 'CH';
check('tél : pays par défaut du réglage', MmiExchangeAddress::normalize($p, '079 123 45 67') === '+41791234567');
check('genre : email', MmiExchangeAddress::guessKind('a@b.fr') === 'email');
check('genre : téléphone', MmiExchangeAddress::guessKind('06 12') === 'phone');
check('variantes FR', MmiExchangeAddress::phoneVariants('+33612345678') === array('+33612345678', '0033612345678', '0612345678'));
check('variantes LU (sans 0 national)', in_array('621123456', MmiExchangeAddress::phoneVariants('+352621123456'), true));
$patterns = 'noreply@*,no-reply@*,*@pisceen.com';
check('générique : noreply@', MmiExchangeAddress::isGeneric('noreply@brevo.com', $patterns));
check('générique : domaine de la société', MmiExchangeAddress::isGeneric('samuel@pisceen.com', $patterns));
check('non générique', !MmiExchangeAddress::isGeneric('client@orange.fr', $patterns));

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
