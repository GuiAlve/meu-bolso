-- Soft delete e marcação de origem (manual/automático) do histórico de backups.
-- Rodar na base `bolso`.
ALTER TABLE `minecraft_backup`
    ADD COLUMN `automatico`  TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`,      -- 0 = manual, 1 = automático (job)
    ADD COLUMN `excluido_em` DATETIME   NULL             AFTER `concluido_em`;  -- soft delete: data da exclusão
