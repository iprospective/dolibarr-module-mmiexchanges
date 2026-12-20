-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges.
-- Domaines declares par tiers (RM4300) : seule declaration domaine vers tiers, pour tous les emails.
-- Remplace l extrafield mmiexchanges_domains et la table mmimail_domain (RM4072).
CREATE TABLE llx_mmiexchanges_domain(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	domain varchar(191) NOT NULL,
	fk_soc integer NOT NULL,
	with_subdomains smallint DEFAULT 1 NOT NULL,
	note_private text,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer,
	fk_user_modif integer,
	import_key varchar(14)
) ENGINE=innodb;
