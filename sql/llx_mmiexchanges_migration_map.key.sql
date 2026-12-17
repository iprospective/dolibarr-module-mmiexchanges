-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- SPDX-License-Identifier: GPL-3.0-or-later
ALTER TABLE llx_mmiexchanges_migration_map ADD UNIQUE INDEX uk_mmiexchanges_migration_map (source, fk_source);
ALTER TABLE llx_mmiexchanges_migration_map ADD INDEX idx_mmiexchanges_migration_map_exch (fk_exchange);
