-- Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
-- GPL-3.0-or-later. Module mmiexchanges (RM4069), modèle : CDC dolibarr-dev chapitre 62.
-- Recherche par mot (RM4072, RM4273 côté mmimail) : l'index présélectionne, un LIKE filtre ensuite la phrase exacte.

ALTER TABLE llx_mmiexchanges_body ADD FULLTEXT INDEX ft_mmiexchanges_body_text (body_text);
