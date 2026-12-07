-- Metas financeiras simples guardadas como chave/valor por usuário.
-- Ex.: chave 'parcela_mes' = teto mensal de parcelas (centavos).
-- Rodar na base `bolso`.
CREATE TABLE IF NOT EXISTS `meta` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `usuario_id` INT NULL,
    `chave`      VARCHAR(50) NOT NULL,
    `valor`      BIGINT NOT NULL DEFAULT 0,   -- centavos
    `created_at` DATETIME NULL,
    `updated_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_meta_usuario_chave` (`usuario_id`, `chave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
