-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Texte de l'échange, à part pour que les listes ne lisent jamais les corps.
CREATE TABLE llx_mmiexchanges_body(
	fk_exchange integer PRIMARY KEY NOT NULL,
	body_text mediumtext,
	is_truncated smallint DEFAULT 0 NOT NULL
) ENGINE=innodb;
