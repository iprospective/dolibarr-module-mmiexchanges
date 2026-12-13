-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

ALTER TABLE llx_mmiexchanges_conversation ADD UNIQUE INDEX uk_mmiexchanges_conversation_key (entity, channel, thread_key);
ALTER TABLE llx_mmiexchanges_conversation ADD INDEX idx_mmiexchanges_conversation_soc (fk_soc, date_last);
