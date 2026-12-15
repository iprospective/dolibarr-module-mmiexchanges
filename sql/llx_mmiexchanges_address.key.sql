-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

ALTER TABLE llx_mmiexchanges_address ADD UNIQUE INDEX uk_mmiexchanges_address_value (kind, value);
ALTER TABLE llx_mmiexchanges_address ADD INDEX idx_mmiexchanges_address_domain (kind, domain);
