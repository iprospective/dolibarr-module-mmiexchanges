-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

ALTER TABLE llx_mmiexchanges_link ADD UNIQUE INDEX uk_mmiexchanges_link (fk_exchange, element_type, fk_element, origin);
ALTER TABLE llx_mmiexchanges_link ADD INDEX idx_mmiexchanges_link_elem (element_type, fk_element, date_exchange);
