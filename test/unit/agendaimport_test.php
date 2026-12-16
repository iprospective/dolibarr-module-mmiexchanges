<?php
/* Tests unitaires (sans base) de la reprise de l'agenda (RM4073).
 * php test/unit/agendaimport_test.php
 */
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 2).'/class/mmiexchangesagendaimport.class.php';

$I = 'MmiExchangesAgendaImport';

// 1. Note des anciens envois Dolibarr (HTML, en-têtes en français)
$note1 = "Auteur: fred<br>\nÉmetteur: Fr&eacute;d&eacute;ric PIZZO &lt;fred@exemple.test&gt;<br>\nDestinataire(s): Quiri Sylvie &lt;sylvie@client.test&gt;<br>\n"
	."Copie à: compta@exemple.test<br>\nObjet du mail: Votre demande de devis PR2210-004184<br>\nCorps du message:<br>\n"
	."<span style=\"font-size:14px\">Bonjour Madame,<br />\n<br />\nSuite &agrave; votre demande de devis&nbsp;: voici.</span>";
$s = $I::splitNote($note1);
check('ancienne note : expéditeur', strpos(html_entity_decode($s['headers']['from']), 'fred@exemple.test') !== false);
check('ancienne note : destinataire', strpos($s['headers']['to'], 'sylvie@client.test') !== false);
check('ancienne note : copie', $s['headers']['cc'] === 'compta@exemple.test');
check('ancienne note : objet', $s['headers']['subject'] === 'Votre demande de devis PR2210-004184');
$t = $I::bodyText($s['body']);
check('ancienne note : corps sans en-têtes ni balises', strpos($t, 'Bonjour Madame') === 0 && strpos($t, 'Objet du mail') === false && strpos($t, '<') === false);
check('ancienne note : entités décodées', strpos($t, 'Suite à votre demande de devis : voici.') !== false);

// 2. Relance mmicrm
$note2 = "Email sent by Antony de Pisceen &lt;antony@exemple.test&gt; to client@client.test<br>\nEmail subject: Dernière chance pour profiter de votre offre<br>\nEmail body:<br>\n"
	."<html><head><style>p{color:red}</style></head><body><p>Bonjour,</p><p>votre offre expire.</p></body></html>";
$s = $I::splitNote($note2);
check('relance mmicrm : expéditeur et destinataire', strpos($s['headers']['from'], 'antony@exemple.test') !== false && $s['headers']['to'] === 'client@client.test');
check('relance mmicrm : objet', $s['headers']['subject'] === 'Dernière chance pour profiter de votre offre');
$t = $I::bodyText($s['body']);
check('relance mmicrm : corps sans style', $t === "Bonjour,\nvotre offre expire.");

// 3. Dolibarr 19 : corps seul
$s = $I::splitNote('<p>Bonjour,<br>voici votre devis.</p>');
check('note v19 : pas d\'en-tête, corps entier', $s['headers']['from'] === '' && $I::bodyText($s['body']) === "Bonjour,\nvoici votre devis.");

// 4. Bloc d'en-têtes techniques final retiré, mais pas un séparateur de signature ordinaire
$t = $I::bodyText("Bonjour\nmerci\n-----\nMessage-ID: <x@y>\nReceived: from a\nX-Mailer: z");
check('en-têtes techniques finaux retirés', $t === "Bonjour\nmerci");
$t = $I::bodyText("Bonjour\n-----\nSamuel\nPisceen.com");
check('séparateur de signature conservé', strpos($t, 'Samuel') !== false);

// 5. Clés d'en-tête
check('clé : Émetteur → from', $I::headerKey('Émetteur') === 'from');
check('clé : Destinataire(s) → to', $I::headerKey('Destinataire(s)') === 'to');
check('clé : inconnue → vide', $I::headerKey('Auteur') === '');

// 6. Sens
check('sens : envoi de devis → out', $I::direction('email', 'AC_PROPAL_SENTBYMAIL', '') === 'out');
check('sens : email entrant → in', $I::direction('email', 'AC_EMAIL_IN', '') === 'in');
check('sens : appel entrant → in', $I::direction('call', 'AC_TEL', 'Appel téléphonique entrant') === 'in');
check('sens : appel sortant → out', $I::direction('call', 'AC_TEL', 'Appel téléphonique sortant') === 'out');
check('sens : SMS envoyé → out', $I::direction('sms', 'AC_SMS', 'SMS envoyé à +33600000000') === 'out');

// 7. Référence externe : Message-ID, sinon clé de repli stable
$o = (object) array('id' => 12, 'entity' => 1, 'email_msgid' => '<abc@def.test>');
check('référence : Message-ID sans chevrons', $I::extRef('email', $o) === 'abc@def.test');
$o = (object) array('id' => 12, 'entity' => 1, 'email_msgid' => '');
check('référence de repli stable (entité, id)', $I::extRef('email', $o) === 'agenda:1:12' && $I::extRef('email', $o) === $I::extRef('email', clone $o));
check('référence d\'appel Wildix', $I::extRef('call', (object) array('id' => 3, 'entity' => 1, 'wildx_id' => '987')) === 'wildx:987');

// 8. Données complètes d'un email repris
$row = (object) array('id' => 50, 'entity' => 1, 'code' => 'AC_PROPAL_SENTBYMAIL', 'label' => 'Devis envoyé', 'datep' => '2025-03-04 10:00:00',
	'note' => $note1, 'fk_soc' => 5, 'fk_contact' => 0, 'fk_project' => 9, 'fk_element' => 42, 'elementtype' => 'propal',
	'fk_user_action' => 7, 'email_msgid' => '', 'email_from' => '', 'email_to' => '', 'email_tocc' => '', 'email_subject' => '');
$d = $I::buildData('email', $row);
check('données : email sortant, fournisseur agenda, trace', $d['channel'] === 'email' && $d['direction'] === 'out' && $d['provider'] === 'agenda' && $d['fk_actioncomm'] === 50);
check('données : référence de repli', $d['ext_ref'] === 'agenda:1:50');
check('données : participants tirés de la note (1 from, 1 to, 1 cc)', array_count_values(array_column($d['participants'], 'role')) === array('from' => 1, 'to' => 1, 'cc' => 1));
check('données : liens tiers, projet, devis, origine agenda', array_map(function ($l) {
	return $l['element_type'].':'.$l['fk_element'].':'.$l['origin'];
}, $d['links']) === array('societe:5:agenda', 'projet:9:agenda', 'propal:42:agenda'));
check('données : objet de la note, date', $d['subject'] === 'Votre demande de devis PR2210-004184' && $d['date'] === strtotime('2025-03-04 10:00:00'));
$row->email_from = 'Samuel <samuel@exemple.test>';
$row->email_to = 'autre@client.test';
$d = $I::buildData('email', $row);
check('données : colonnes email_* prioritaires sur la note', $d['participants'][0]['value'] === 'Samuel <samuel@exemple.test>' && $d['participants'][1]['value'] === 'autre@client.test');

// 9. Canaux : V1 = email ; call et sms en V2
check('canaux V1 / V2', $I::CHANNEL_V1 === array('email') && $I::CHANNEL_V2 === array('call', 'sms'));
check('condition SQL email sur les codes *_SENTBYMAIL et AC_EMAIL*', strpos($I::whereChannel('email'), 'SENTBYMAIL') !== false && strpos($I::whereChannel('email'), 'AC\\_EMAIL%') !== false);

exit($GLOBALS['TEST_FAILS'] ? 1 : 0);
