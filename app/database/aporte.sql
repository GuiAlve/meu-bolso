-- Aportes de uma conta que rende: cada linha é um valor aplicado numa data
-- (ex.: R$2.500 em 10/11, R$3.000 em 25/11). Formam a base que rende e cada
-- aporte tem sua própria data para a alíquota regressiva de IR.
-- `data_ref` em vez de `data` porque 'data' é nome reservado no Adianti.
-- Rodar na base `bolso`.
CREATE TABLE IF NOT EXISTS `aporte` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `banco_id`   INT NOT NULL,
    `usuario_id` INT NULL,
    `valor`      BIGINT NOT NULL DEFAULT 0,   -- centavos
    `data_ref`   DATE NOT NULL,               -- data de aplicação
    `descricao`  VARCHAR(255) NULL,
    `created_at` DATETIME NULL,
    `updated_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_aporte_banco`   (`banco_id`),
    KEY `idx_aporte_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
