-- Adiciona nome do arquivo e tamanho (bytes) ao histórico de backups do Minecraft.
-- Rodar na base `bolso` (para instalações que já criaram a tabela minecraft_backup).
ALTER TABLE `minecraft_backup`
    ADD COLUMN `nome`          VARCHAR(255) NULL AFTER `command_id`, -- ex: mc-world-20260810-1325.tar.gz
    ADD COLUMN `tamanho_bytes` BIGINT       NULL AFTER `s3_key`;     -- tamanho do arquivo no S3, em bytes
