-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Correspondant : adresse email (minuscules) ou numéro au format international E.164.
CREATE TABLE llx_mmiexchanges_address(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	kind varchar(8) NOT NULL,
	value varchar(255) NOT NULL,
	domain varchar(191),
	display_name_last varchar(191),
	is_generic smallint DEFAULT 0 NOT NULL,
	nb_exchanges integer DEFAULT 0 NOT NULL,
	date_last_exchange datetime,
	date_creation datetime NOT NULL
) ENGINE=innodb;
