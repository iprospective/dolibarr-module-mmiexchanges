<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/admin/setup.php
 * \ingroup mmiexchanges
 * \brief   Page de configuration de MMIExchanges (moteur commun mmicommon).
 */

require_once '../env.inc.php';
require_once '../main_load.inc.php';

require_once __DIR__.'/../core/parameters.inc.php';

// Trace courte des envois dans l'agenda (D085, RM4071) : le réglage pilote les réglages natifs
// MAIN_AGENDA_ACTIONAUTO_*_SENTBYMAIL (coupés à « non », rétablis à « oui »). Appliqué à chaque
// affichage de cette page (l'interrupteur est en ajax) et, au plus tard, au premier envoi suivant.
dol_include_once('/mmiexchanges/class/mmiexchangesnativemail.class.php');
MmiExchangesNativeMail::syncTraceSetting($db);

// Reprise de l'ancien champ des domaines (RM4300) : ce qui n'a pas pu être repris
if (getDolGlobalString('MMIEXCHANGES_DOMAIN_MIGRATION') !== '') {
	setEventMessages($langs->trans('MMIExchangesDomainMigrationReport', dol_escape_htmltag(getDolGlobalString('MMIEXCHANGES_DOMAIN_MIGRATION'))), null, 'warnings');
}

require_once '../../mmicommon/admin/mmisetup_1.inc.php';
