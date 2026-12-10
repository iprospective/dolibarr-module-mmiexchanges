-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.

ALTER TABLE llx_mmiexchanges_address_link ADD UNIQUE INDEX uk_mmiexchanges_address_link (fk_address, element_type, fk_element);
ALTER TABLE llx_mmiexchanges_address_link ADD INDEX idx_mmiexchanges_address_link_elem (element_type, fk_element);
