-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4295).
-- Un refus par tiers et domaine. Le refus disparait avec le tiers.

ALTER TABLE llx_mmiexchanges_domain_reject ADD UNIQUE INDEX uk_mmiexchanges_domain_reject (fk_soc, domain);
ALTER TABLE llx_mmiexchanges_domain_reject ADD CONSTRAINT fk_mmiexchanges_domain_reject_soc FOREIGN KEY (fk_soc) REFERENCES llx_societe (rowid) ON DELETE CASCADE;
