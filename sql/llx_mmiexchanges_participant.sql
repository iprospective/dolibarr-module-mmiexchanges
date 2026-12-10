-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Qui est dans l'échange : rôle from, to, cc, bcc.
CREATE TABLE llx_mmiexchanges_participant(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_exchange integer NOT NULL,
	fk_address integer NOT NULL,
	role varchar(8) NOT NULL
) ENGINE=innodb;
