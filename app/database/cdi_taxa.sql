-- Histórico da taxa CDI diária, buscada da API do Banco Central (série SGS 12).
-- `taxa_dia` é o percentual ao dia como o BCB publica (ex.: 0.05512400 = 0,055124% a.d.).
-- A série só tem dias úteis, então a própria presença da linha indica dia útil.
-- Rodar na base `bolso`.
CREATE TABLE IF NOT EXISTS `cdi_taxa` (
    `id`         INT NOT NULL AUTO_INCREMENT,
    `data_ref`   DATE NOT NULL,            -- 'data' é nome reservado no Adianti
    `taxa_dia`   DECIMAL(12,8) NOT NULL,   -- % ao dia
    `created_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cdi_data` (`data_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
