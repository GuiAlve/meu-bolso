-- Histórico de backups do mundo Minecraft (disparados via AWS SSM Run Command).
-- Cada linha representa um comando SSM enviado à EC2 que empacota o world e envia ao S3.
-- Rodar na base `bolso`.
CREATE TABLE IF NOT EXISTS `minecraft_backup` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `instance_id`    VARCHAR(32)  NULL,
    `command_id`     VARCHAR(64)  NULL,           -- CommandId retornado pelo SSM
    `nome`           VARCHAR(255) NULL,           -- nome do arquivo, ex: mc-world-20260810-1325.tar.gz
    `s3_key`         VARCHAR(512) NULL,           -- caminho completo do arquivo no S3 (s3://bucket/prefixo/arquivo)
    `tamanho_bytes`  BIGINT       NULL,           -- tamanho do arquivo no S3, em bytes
    `status`         VARCHAR(20)  NOT NULL DEFAULT 'pendente', -- pendente|sucesso|erro
    `automatico`     TINYINT(1)   NOT NULL DEFAULT 0, -- 0 = manual, 1 = disparado pelo job automático
    `mensagem`       TEXT         NULL,           -- saída/erro do comando (quando concluído)
    `iniciado_em`    DATETIME     NOT NULL,
    `concluido_em`   DATETIME     NULL,
    `excluido_em`    DATETIME     NULL,           -- soft delete: preenchido quando o backup é excluído
    `usuario_id`     INT          NULL,
    PRIMARY KEY (`id`),
    KEY `idx_mcbackup_instance` (`instance_id`),
    KEY `idx_mcbackup_status`   (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
