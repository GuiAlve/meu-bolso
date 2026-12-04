-- Adiciona saldo inicial da conta e os dias de fechamento/vencimento do cartão.
-- `saldo_inicial` (centavos) = quanto a conta tinha quando passou a ser controlada;
-- serve de base para o saldo acumulado que atravessa os meses.
-- `dia_fechamento` / `dia_vencimento` = dias do mês do cartão de crédito ligado ao banco;
-- usados para saber em qual fatura cada compra no crédito cai e quando ela debita.
-- Rodar na base `bolso`.
ALTER TABLE `banco`
    ADD COLUMN `saldo_inicial`  BIGINT      NOT NULL DEFAULT 0 AFTER `conta`,  -- centavos
    ADD COLUMN `dia_fechamento` TINYINT UNSIGNED NULL          AFTER `saldo_inicial`, -- 1..31
    ADD COLUMN `dia_vencimento` TINYINT UNSIGNED NULL          AFTER `dia_fechamento`; -- 1..31
