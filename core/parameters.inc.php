<?php

// Réglages du module (CDC dolibarr-dev chapitre 63 § 6). Source unique pour la page de
// configuration et l'activation.
$arrayofparameters = array(
	// Pays par défaut pour ramener un numéro national au format international (code ISO).
	'MMIEXCHANGES_DEFAULT_COUNTRY'=>array('type'=>'string', 'enabled'=>1, 'default'=>'FR'),
	// Adresses à ne jamais rattacher à un tiers, séparées par des virgules, joker * accepté.
	'MMIEXCHANGES_GENERIC_ADDRESSES'=>array('type'=>'textarea', 'enabled'=>1, 'default'=>'noreply@*,no-reply@*,donotreply@*,mailer-daemon@*,postmaster@*'),
	// Trace courte des envois dans l'agenda (D085, RM4071) : oui = l'événement AC_*_SENTBYMAIL reste, sans
	// son corps ; non = plus d'événement (les relances mmicrm s'appuient dessus : à laisser à oui avec mmicrm).
	'MMIEXCHANGES_AGENDA_TRACE'=>array('type'=>'yesno', 'enabled'=>1, 'default'=>1),
	// Fiches qui affichent l'onglet « Échanges » (RM4070) : thirdparty, contact, project, propal, order, invoice.
	'MMIEXCHANGES_TAB_OBJECTS'=>array('type'=>'string', 'enabled'=>1, 'default'=>'thirdparty,contact,project,propal,order,invoice'),
	// Afficher aussi l'onglet quand mmimail est actif (mmimail porte le sien jusqu'à RM4072).
	'MMIEXCHANGES_TAB_WITH_MMIMAIL'=>array('type'=>'yesno', 'enabled'=>1, 'default'=>0),
	// Rattachements recalculés quand une fiche change (email, téléphone, domaine) (RM4196).
	'MMIEXCHANGES_RELINK_ON_CHANGE'=>array('type'=>'yesno', 'enabled'=>1, 'default'=>1),
	// Domaines grand public en plus de la liste intégrée (jamais rattachés par domaine), séparés par des virgules.
	'MMIEXCHANGES_PUBLIC_DOMAINS'=>array('type'=>'textarea', 'enabled'=>1, 'default'=>''),
	// Domaines de l'entreprise (RM4300, repris de MMIMAIL_OWN_DOMAINS) : jamais déclarés pour un tiers
	'MMIEXCHANGES_OWN_DOMAINS'=>array('type'=>'textarea', 'enabled'=>1, 'default'=>''),
);
