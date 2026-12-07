-- Rendimento da conta (ex.: conta que rende 120% do CDI).
--   rende              1 = a conta rende; 0 = não rende
--   cdi_percentual     percentual do CDI (ex.: 120.00 = 120% do CDI)
--   regime_tributario  'tributavel' (IR regressivo) ou 'isento' (poupança/LCI/LCA)
-- Os valores aplicados e suas datas ficam na tabela `aporte` (ver aporte.sql).
-- Rodar na base `bolso`.
ALTER TABLE `banco`
    ADD COLUMN `rende`             TINYINT(1)   NOT NULL DEFAULT 0         AFTER `dia_vencimento`,
    ADD COLUMN `cdi_percentual`    DECIMAL(6,2) NULL                       AFTER `rende`,
    ADD COLUMN `regime_tributario` VARCHAR(12)  NOT NULL DEFAULT 'tributavel' AFTER `cdi_percentual`;
