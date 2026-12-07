-- Data de referência do saldo inicial: "nesta data a conta tinha `saldo_inicial`".
-- Quando preenchida, o saldo passa a considerar apenas os lançamentos posteriores
-- a ela (o histórico anterior já está embutido no saldo_inicial). Quando NULL,
-- mantém o comportamento antigo (considera todos os lançamentos).
-- Rodar na base `bolso`.
ALTER TABLE `banco`
    ADD COLUMN `saldo_inicial_data` DATE NULL AFTER `saldo_inicial`;
