-- Rendimento creditado por dia útil em cada conta que rende.
-- Uma linha por (banco, data), para o job ser idempotente. `valor_bruto` em
-- centavos é o rendimento ANTES do IR (o imposto é provisao, retido só no resgate).
-- Rodar na base `bolso`.
CREATE TABLE IF NOT EXISTS `rendimento` (
    `id`             INT NOT NULL AUTO_INCREMENT,
    `banco_id`       INT NOT NULL,
    `usuario_id`     INT NULL,
    `data_ref`       DATE NOT NULL,               -- 'data' é nome reservado no Adianti
    `valor_bruto`    BIGINT NOT NULL DEFAULT 0,   -- centavos
    `cdi_percentual` DECIMAL(6,2)  NULL,          -- % do CDI usado no cálculo
    `taxa_dia`       DECIMAL(12,8) NULL,          -- taxa CDI do dia usada
    `created_at`     DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rend_banco_data` (`banco_id`, `data_ref`),
    KEY `idx_rend_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
