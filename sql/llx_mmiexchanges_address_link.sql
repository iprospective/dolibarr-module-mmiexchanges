-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Correspondant rattaché aux fiches (tiers, contact, utilisateur) qui portent cette adresse ou ce numéro.
CREATE TABLE llx_mmiexchanges_address_link(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_address integer NOT NULL,
	element_type varchar(32) NOT NULL,
	fk_element integer NOT NULL,
	source varchar(16) DEFAULT 'fiche' NOT NULL,
	date_creation datetime NOT NULL
) ENGINE=innodb;
