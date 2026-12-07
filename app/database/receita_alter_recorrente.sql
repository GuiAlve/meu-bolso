-- Vincula a receita ao modelo de receita recorrente que a gerou.
-- Quando preenchido, a receita foi criada automaticamente (lançamento recorrente).
-- Rodar na base `bolso`.
ALTER TABLE `receita`
    ADD COLUMN `recorrente_id` INT NULL AFTER `usuario_id`,   -- NULL = manual; preenchido = gerada por receita_recorrente
    ADD KEY `idx_receita_recorrente` (`recorrente_id`);
