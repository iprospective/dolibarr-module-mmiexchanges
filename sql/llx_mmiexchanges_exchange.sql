-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

-- Un échange (email, appel, SMS…), commun à tous les canaux et fournisseurs.
CREATE TABLE llx_mmiexchanges_exchange(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	channel varchar(16) NOT NULL,
	direction varchar(8) NOT NULL,
	date_exchange datetime NOT NULL,
	ext_ref varchar(255) NOT NULL,
	provider varchar(32) NOT NULL,
	fk_conversation integer,
	subject varchar(512),
	excerpt varchar(255),
	status varchar(16),
	outcome varchar(32),
	category varchar(16) DEFAULT 'normal' NOT NULL,
	duration integer,
	fk_user integer,
	fk_soc integer,
	is_private smallint DEFAULT 0 NOT NULL,
	has_attachments smallint DEFAULT 0 NOT NULL,
	fk_actioncomm integer,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer,
	import_key varchar(14)
) ENGINE=innodb;
