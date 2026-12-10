-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

ALTER TABLE llx_mmiexchanges_participant ADD UNIQUE INDEX uk_mmiexchanges_participant (fk_exchange, fk_address, role);
ALTER TABLE llx_mmiexchanges_participant ADD INDEX idx_mmiexchanges_participant_address (fk_address);
