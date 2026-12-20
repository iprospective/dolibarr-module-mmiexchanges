-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

ALTER TABLE llx_mmiexchanges_exchange ADD UNIQUE INDEX uk_mmiexchanges_exchange_ext (entity, channel, ext_ref);
ALTER TABLE llx_mmiexchanges_exchange ADD INDEX idx_mmiexchanges_exchange_soc (entity, fk_soc, date_exchange);
ALTER TABLE llx_mmiexchanges_exchange ADD INDEX idx_mmiexchanges_exchange_conv (fk_conversation, date_exchange);
ALTER TABLE llx_mmiexchanges_exchange ADD INDEX idx_mmiexchanges_exchange_date (entity, date_exchange);
ALTER TABLE llx_mmiexchanges_exchange ADD INDEX idx_mmiexchanges_exchange_actioncomm (fk_actioncomm);
ALTER TABLE llx_mmiexchanges_exchange ADD FULLTEXT INDEX ft_mmiexchanges_exchange_subject (subject);
