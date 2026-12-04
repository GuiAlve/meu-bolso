-- Diferencia a forma de pagamento da despesa: 'debito' (sai na hora) ou 'credito'
-- (entra na fatura do cartão e só debita no vencimento).
-- Despesas antigas ficam como 'debito', mantendo o comportamento atual.
-- Rodar na base `bolso`.
ALTER TABLE `despesa`
    ADD COLUMN `forma_pagamento` VARCHAR(10) NOT NULL DEFAULT 'debito' AFTER `banco_id`;
