-- Colunas de configuração do backup do mundo Minecraft (via AWS SSM -> S3).
-- Rodar na base `bolso`.
ALTER TABLE `minecraft_instancia`
    ADD COLUMN `mundo_path`      VARCHAR(255) NULL AFTER `custo_hora`,  -- caminho absoluto do world na EC2, ex: /opt/minecraft/world
    ADD COLUMN `s3_bucket`       VARCHAR(255) NULL AFTER `mundo_path`,  -- destino no S3, ex: meu-bucket/minecraft (ou s3://meu-bucket/minecraft)
    ADD COLUMN `servico_systemd` VARCHAR(64)  NULL AFTER `s3_bucket`;   -- (opcional) nome do serviço systemd; se informado, é parado durante o tar p/ backup consistente
