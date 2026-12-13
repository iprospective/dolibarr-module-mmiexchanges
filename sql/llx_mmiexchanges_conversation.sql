-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Fil : suite des échanges avec un même client sur un même sujet.
CREATE TABLE llx_mmiexchanges_conversation(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	channel varchar(16) NOT NULL,
	thread_key varchar(255) NOT NULL,
	subject varchar(512),
	fk_soc integer,
	date_first datetime,
	date_last datetime,
	nb_exchanges integer DEFAULT 0 NOT NULL,
	last_direction varchar(8),
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
