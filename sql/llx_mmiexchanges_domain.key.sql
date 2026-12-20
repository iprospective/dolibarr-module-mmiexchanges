-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4300).
-- Un domaine n appartient qu a un seul tiers. La declaration disparait avec le tiers.

ALTER TABLE llx_mmiexchanges_domain ADD UNIQUE INDEX uk_mmiexchanges_domain (entity, domain);
ALTER TABLE llx_mmiexchanges_domain ADD INDEX idx_mmiexchanges_domain_soc (fk_soc);
ALTER TABLE llx_mmiexchanges_domain ADD CONSTRAINT fk_mmiexchanges_domain_soc FOREIGN KEY (fk_soc) REFERENCES llx_societe (rowid) ON DELETE CASCADE;
