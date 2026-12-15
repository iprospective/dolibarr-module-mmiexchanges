<?php
/* Tests unitaires (sans base) de la capture des envois natifs (RM4071).
 * php test/unit/nativemail_test.php
 */
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangesnativemail.class.php';

check('type de lien : contact → socpeople', MmiExchangesNativeMail::linkType('contact') === 'socpeople');
check('type de lien : project → projet', MmiExchangesNativeMail::linkType('project') === 'projet');
check('type de lien : propal inchangé', MmiExchangesNativeMail::linkType('propal') === 'propal');
check('adresses : virgules, points-virgules, vides et non-adresses écartés',
	MmiExchangesNativeMail::splitAddresses('a@b.fr, Nom <c@d.fr>; ;pas une adresse') === array('a@b.fr', 'Nom <c@d.fr>'));

$u = new User();
$u->id = 7;
$o = new stdClass();
$o->element = 'propal';
$o->id = 42;
$o->socid = 5;
$o->fk_project = 9;
$o->sendtoid = array(11, 0);
$o->email_msgid = '1734000000.SMTPs-dolibarr-pro42@exemple.test';
$o->email_from = 'Samuel <samuel@exemple.test>';
$o->email_to = 'client@exemple.test, autre@exemple.test';
$o->email_tocc = 'cc@exemple.test';
$o->email_tobcc = '';
$o->email_subject = 'Votre devis PR2612-0042';
$o->actionmsg = '<p>Bonjour,<br>voici votre devis.</p>';
$o->attachedfiles = array('paths' => array('/tmp/PR.pdf'));
$d = MmiExchangesNativeMail::buildData($o, $u, 1734000000, 123);
check('données : email sortant, fournisseur core, statut sent', $d['channel'] === 'email' && $d['direction'] === 'out' && $d['provider'] === 'core' && $d['status'] === 'sent');
check('données : référence = Message-ID', $d['ext_ref'] === '1734000000.SMTPs-dolibarr-pro42@exemple.test');
check('données : objet, expéditeur Dolibarr, trace agenda', $d['subject'] === 'Votre devis PR2612-0042' && $d['fk_user'] === 7 && $d['fk_actioncomm'] === 123);
check('données : corps sans balises', strpos($d['body_text'], '<') === false && strpos($d['body_text'], 'voici votre devis') !== false);
check('données : pièce jointe signalée', $d['has_attachments'] === 1);
$roles = array_count_values(array_column($d['participants'], 'role'));
check('participants : 1 from, 2 to, 1 cc, 0 bcc', $roles === array('from' => 1, 'to' => 2, 'cc' => 1));
$links = array_map(function ($l) {
	return $l['element_type'].':'.$l['fk_element'];
}, $d['links']);
check('liens : devis, projet, tiers, contact destinataire', $links === array('propal:42', 'projet:9', 'societe:5', 'socpeople:11'));
check('liens : origine fournisseur', array_unique(array_column($d['links'], 'origin')) === array('provider'));

$o2 = new stdClass();
$o2->element = 'societe';
$o2->id = 5;
$o2->socid = 5;
$o2->email_msgid = 'x@y';
$d2 = MmiExchangesNativeMail::buildData($o2, $u, 1, 0);
check('envoi depuis un tiers : un seul lien (pas de doublon tiers)', count($d2['links']) === 1 && $d2['links'][0]['element_type'] === 'societe');
$o3 = new stdClass();
$o3->element = 'propal';
$o3->id = 1;
check('sans Message-ID : rien à enregistrer', MmiExchangesNativeMail::buildData($o3, $u, 1, 0) === null);

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
