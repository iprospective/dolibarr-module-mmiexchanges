-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges.
-- Domaines proposés puis refusés pour un tiers (RM4295) : ils ne sont plus proposés pour lui.
CREATE TABLE llx_mmiexchanges_domain_reject(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_soc integer NOT NULL,
	domain varchar(191) NOT NULL,
	fk_user integer,
	date_creation datetime NOT NULL
) ENGINE=innodb;
