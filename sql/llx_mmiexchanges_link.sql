-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Échange rattaché aux objets Dolibarr, avec l'origine du lien.
-- date_exchange, direction et channel sont recopiés de l'échange pour l'index de lecture des consommateurs.
CREATE TABLE llx_mmiexchanges_link(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_exchange integer NOT NULL,
	element_type varchar(32) NOT NULL,
	fk_element integer NOT NULL,
	origin varchar(16) NOT NULL,
	date_exchange datetime NOT NULL,
	direction varchar(8) NOT NULL,
	channel varchar(16) NOT NULL,
	fk_user_creat integer,
	date_creation datetime NOT NULL
) ENGINE=innodb;
