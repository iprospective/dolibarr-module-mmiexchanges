-- Cles etrangeres internes des tables mmiexchanges (RM4275), sur le modele de mmimail (RM4276).
-- Joue en dernier par Dolibarr (fichier update_) : purge d'abord les orphelins, sans quoi une contrainte
-- echouerait (errno 1452) et ferait echouer l'activation. Rejouable : une contrainte deja posee est
-- ignoree (errno 1826, DB_ERROR_KEY_NAME_ALREADY_EXISTS).
-- Les liens vers les fiches Dolibarr (link.element_type + fk_element) sont polymorphes : aucune cle
-- possible, ce sont les triggers de suppression et scripts/mmiexchanges_purge_orphans.php qui les tiennent.
-- Pas de cle vers les tables du coeur (actioncomm, societe) : un echange recu pour une cible deja
-- supprimee ferait echouer record() (reprise d agenda) ; fk_soc est un champ denormalise recalcule.

DELETE FROM llx_mmiexchanges_body WHERE fk_exchange NOT IN (SELECT rowid FROM llx_mmiexchanges_exchange);
DELETE FROM llx_mmiexchanges_participant WHERE fk_exchange NOT IN (SELECT rowid FROM llx_mmiexchanges_exchange);
DELETE FROM llx_mmiexchanges_participant WHERE fk_address NOT IN (SELECT rowid FROM llx_mmiexchanges_address);
DELETE FROM llx_mmiexchanges_link WHERE fk_exchange NOT IN (SELECT rowid FROM llx_mmiexchanges_exchange);
DELETE FROM llx_mmiexchanges_address_link WHERE fk_address NOT IN (SELECT rowid FROM llx_mmiexchanges_address);
DELETE FROM llx_mmiexchanges_migration_map WHERE fk_exchange NOT IN (SELECT rowid FROM llx_mmiexchanges_exchange);
UPDATE llx_mmiexchanges_exchange SET fk_conversation = NULL WHERE fk_conversation IS NOT NULL AND fk_conversation NOT IN (SELECT rowid FROM llx_mmiexchanges_conversation);

ALTER TABLE llx_mmiexchanges_body ADD CONSTRAINT fk_mmiexchanges_body_exchange FOREIGN KEY (fk_exchange) REFERENCES llx_mmiexchanges_exchange (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmiexchanges_participant ADD CONSTRAINT fk_mmiexchanges_participant_exchange FOREIGN KEY (fk_exchange) REFERENCES llx_mmiexchanges_exchange (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmiexchanges_participant ADD CONSTRAINT fk_mmiexchanges_participant_address FOREIGN KEY (fk_address) REFERENCES llx_mmiexchanges_address (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmiexchanges_link ADD CONSTRAINT fk_mmiexchanges_link_exchange FOREIGN KEY (fk_exchange) REFERENCES llx_mmiexchanges_exchange (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmiexchanges_address_link ADD CONSTRAINT fk_mmiexchanges_address_link_address FOREIGN KEY (fk_address) REFERENCES llx_mmiexchanges_address (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmiexchanges_migration_map ADD CONSTRAINT fk_mmiexchanges_migration_map_exchange FOREIGN KEY (fk_exchange) REFERENCES llx_mmiexchanges_exchange (rowid) ON DELETE CASCADE;
ALTER TABLE llx_mmiexchanges_exchange ADD CONSTRAINT fk_mmiexchanges_exchange_conversation FOREIGN KEY (fk_conversation) REFERENCES llx_mmiexchanges_conversation (rowid) ON DELETE SET NULL;
