# Rendimento de contas (CDI)

Contas que rendem (ex.: "conta que rende 120% do CDI") acumulam rendimento por
dia útil, com o IR estimado pela tabela regressiva.

## Como configurar uma conta

No cadastro do banco (Cadastros → Bancos ou pela tela de Contas), bloco
**Rendimento**:

- **Rende?**: Sim
- **% do CDI**: ex.: `120`
- **Regime**: `Tributável` (renda fixa, CDB etc.) ou `Isento` (poupança, LCI, LCA)

Os valores aplicados ficam em **Aportes** (menu Lançamentos → Aportes, ou botão
na tela de Contas): cada aporte é um valor + a data de aplicação (ex.: R$2.500
em 10/11, R$3.000 em 25/11). Os aportes formam a base que rende, e cada um tem
sua própria data para a alíquota de IR. Para uma conta que rende, deixe o
**saldo inicial** em 0 e cadastre o dinheiro como aportes.

## Como funciona

- A taxa CDI vem da **API do Banco Central** (série SGS 12), guardada em `cdi_taxa`.
  A série só tem dias úteis, então o rendimento só é creditado em dia útil.
- O rendimento diário = `saldo × taxa_cdi_do_dia × (% do CDI)`, **composto**
  (cada dia rende sobre o saldo acumulado).
- O valor creditado é o **bruto**; o IR é **provisão** (o banco só retém no
  resgate). O dashboard de Contas mostra *rendeu bruto · IR estimado · líquido
  se resgatar hoje*.
- O IR usa a tabela regressiva pelo tempo desde a aplicação: até 180d 22,5% ·
  181–360d 20% · 361–720d 17,5% · acima de 720d 15%. Contas isentas não têm IR.
- Com vários aportes, o IR usa a **alíquota média ponderada pelo valor de cada
  aporte** (cada um com seu tempo aplicado). É uma aproximação; o número exato é
  retido pelo banco no resgate.

## Agendamento (obrigatório para creditar)

O job precisa rodar **uma vez por dia**. Duas opções:

1. **Agendador do Adianti** (Administração → Agendamentos): classe
   `RendimentoJob`, método `run`, frequência diária.
2. **Cron manual**:

   ```
   0 9 * * * cd /caminho/do/meu-bolso && php cmd.php "class=RendimentoJob&method=run" >> /var/log/rendimento.log 2>&1
   ```

O job faz *catch-up*: se ficar dias sem rodar, credita os dias úteis pendentes na
próxima execução. É idempotente (um registro por conta por dia).

## Migrações

Rodar na base `bolso`:

```
mysql -u "$USER_MYSQL" -p"$MYSQL_PASSWORD" bolso < app/database/banco_alter_rendimento.sql
mysql -u "$USER_MYSQL" -p"$MYSQL_PASSWORD" bolso < app/database/aporte.sql
mysql -u "$USER_MYSQL" -p"$MYSQL_PASSWORD" bolso < app/database/cdi_taxa.sql
mysql -u "$USER_MYSQL" -p"$MYSQL_PASSWORD" bolso < app/database/rendimento.sql
```
