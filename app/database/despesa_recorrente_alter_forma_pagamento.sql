-- Forma de pagamento no modelo de despesa recorrente: 'debito' (sai na hora)
-- ou 'credito' (entra na fatura do cartao). As despesas geradas a partir do
-- modelo herdam este valor. Modelos antigos ficam como 'debito'.
-- Rodar na base `bolso`.
ALTER TABLE `despesa_recorrente`
    ADD COLUMN `forma_pagamento` VARCHAR(10) NOT NULL DEFAULT 'debito' AFTER `banco_id`;
