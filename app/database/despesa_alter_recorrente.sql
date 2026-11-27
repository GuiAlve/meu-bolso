-- Vincula a despesa ao modelo de despesa recorrente que a gerou.
-- Quando preenchido, a despesa foi criada automaticamente (lançamento recorrente).
-- Rodar na base `bolso`.
ALTER TABLE `despesa`
    ADD COLUMN `recorrente_id` INT NULL AFTER `usuario_id`,          -- NULL = manual; preenchido = gerada por despesa_recorrente
    ADD KEY `idx_despesa_recorrente` (`recorrente_id`);
