<?php

// Réglages du module (CDC dolibarr-dev chapitre 63 § 6). Source unique pour la page de
// configuration et l'activation.
$arrayofparameters = array(
	// Pays par défaut pour ramener un numéro national au format international (code ISO).
	'MMIEXCHANGES_DEFAULT_COUNTRY'=>array('type'=>'string', 'enabled'=>1, 'default'=>'FR'),
	// Adresses à ne jamais rattacher à un tiers, séparées par des virgules, joker * accepté.
	'MMIEXCHANGES_GENERIC_ADDRESSES'=>array('type'=>'textarea', 'enabled'=>1, 'default'=>'noreply@*,no-reply@*,donotreply@*,mailer-daemon@*,postmaster@*'),
	// Trace courte des envois dans l'agenda (D085) : effet dans RM4071.
	'MMIEXCHANGES_AGENDA_TRACE'=>array('type'=>'yesno', 'enabled'=>1, 'default'=>1),
	// Objets qui affichent l'onglet « Échanges » : effet dans RM4070.
	'MMIEXCHANGES_TAB_OBJECTS'=>array('type'=>'string', 'enabled'=>1, 'default'=>'thirdparty,contact,project,propal,order,invoice'),
);
