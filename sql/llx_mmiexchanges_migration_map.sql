-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- SPDX-License-Identifier: GPL-3.0-or-later
-- Correspondance enregistrement source -> échange, pour les migrations (RM4243) : reprise, vérification,
-- retour arrière. created = 1 si la migration a créé l'échange, 0 si elle a complété un échange existant.
CREATE TABLE llx_mmiexchanges_migration_map(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	source varchar(32) NOT NULL,
	fk_source integer NOT NULL,
	fk_exchange integer NOT NULL,
	created smallint DEFAULT 0 NOT NULL,
	date_creation datetime NOT NULL
) ENGINE=innodb;
