-- Modelo de receita recorrente (ex.: salário mensal). A cada mês o job
-- ReceitaRecorrenteService gera uma receita concreta a partir deste modelo.
-- Espelha a tabela despesa_recorrente. Rodar na base `bolso`.
CREATE TABLE IF NOT EXISTS `receita_recorrente` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `valor`          BIGINT NOT NULL DEFAULT 0,   -- centavos
    `categoria_id`   INT NULL,
    `banco_id`       INT NULL,
    `descricao`      VARCHAR(255) NULL,
    `data_hora`      DATETIME NULL,               -- o DIA do mês define quando a receita cai
    `ultima_geracao` DATETIME NULL,               -- última vez que gerou uma receita concreta
    `usuario_id`     INT NULL,
    `created_at`     DATETIME NULL,
    `updated_at`     DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_receita_recorrente_usuario`   (`usuario_id`),
    KEY `idx_receita_recorrente_categoria` (`categoria_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
