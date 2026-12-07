<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Calcula o saldo acumulado do usuário e a projeção ao longo do tempo.
 *
 * Conceitos:
 *  - Saldo em conta: o dinheiro que de fato está na conta hoje. Parte do
 *    `saldo_inicial` de cada banco e aplica as receitas já recebidas e as
 *    despesas que já saíram (débito na data do lançamento; crédito no
 *    vencimento da fatura, quando este já passou).
 *  - Comprometido: compras no crédito já lançadas cuja fatura ainda vai vencer.
 *    O dinheiro ainda está na conta, mas já tem destino.
 *  - Disponível real: saldo em conta menos o comprometido.
 *
 * Todos os valores são em centavos (inteiros).
 */
class SaldoService
{
    /**
     * Calcula o retrato do saldo do usuário em uma data de referência.
     *
     * @param int           $usuarioId
     * @param DateTime|null $hoje  Data de referência (padrão: hoje).
     * @return stdClass {saldoEmConta, comprometido, disponivel, saldoInicial}
     */
    public static function calcularSaldo($usuarioId, ?DateTime $hoje = null): stdClass
    {
        $hoje = self::normalizaData($hoje ?? new DateTime());

        TTransaction::open('bolso');
        try {
            [$bancos, $receitas, $despesas, $rendimentos] = self::carregarDados($usuarioId);

            $saldo = 0;
            foreach ($bancos as $banco) {
                $saldo += (int) $banco->saldo_inicial;
            }

            foreach ($receitas as $r) {
                $dataR = self::normalizaData(new DateTime(substr($r->data_hora, 0, 10)));
                if ($dataR <= $hoje && self::aposCorte($dataR, $r->banco_id, $bancos)) {
                    $saldo += (int) $r->valor;
                }
            }

            foreach ($rendimentos as $rend) {
                $dataRend = self::normalizaData(new DateTime(substr($rend->data_ref, 0, 10)));
                if ($dataRend <= $hoje && self::aposCorte($dataRend, $rend->banco_id, $bancos)) {
                    $saldo += (int) $rend->valor_bruto;
                }
            }

            $comprometido = 0;
            foreach ($despesas as $d) {
                $efetiva = self::dataEfetiva($d, $bancos);
                // Lançamento anterior à data de referência da conta já está
                // embutido no saldo_inicial: não conta de novo.
                if (!self::aposCorte($efetiva, $d->banco_id, $bancos)) {
                    continue;
                }
                if ($efetiva <= $hoje) {
                    $saldo -= (int) $d->valor;            // já saiu da conta
                } elseif ($d->forma_pagamento === 'credito') {
                    $comprometido += (int) $d->valor;     // fatura ainda vai vencer
                }
                // despesa de débito com data futura não entra no saldo nem no
                // comprometido: é tratada na projeção.
            }

            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }

        $resultado = new stdClass;
        $resultado->saldoEmConta = $saldo;
        $resultado->comprometido = $comprometido;
        $resultado->disponivel   = $saldo - $comprometido;

        return $resultado;
    }

    /**
     * Monta a projeção do saldo em conta ao longo do tempo, aplicando receitas
     * futuras (ex.: salário) e despesas futuras (incluindo o vencimento das
     * faturas de crédito já lançadas).
     *
     * @param int           $usuarioId
     * @param DateTime      $ate   Data final da projeção.
     * @param DateTime|null $hoje  Data inicial (padrão: hoje).
     * @return array Lista de pontos: [['data'=>'Y-m-d','label'=>'dd/mm','saldo'=>centavos], ...]
     */
    public static function projetar($usuarioId, DateTime $ate, ?DateTime $hoje = null): array
    {
        $hoje = self::normalizaData($hoje ?? new DateTime());
        $ate  = self::normalizaData($ate);

        $saldoAtual = self::calcularSaldo($usuarioId, $hoje)->saldoEmConta;

        TTransaction::open('bolso');
        try {
            [$bancos, $receitas, $despesas, $rendimentos] = self::carregarDados($usuarioId);

            // Rendimentos são passados (data <= hoje) e já entram no saldo de
            // partida via calcularSaldo; a projeção não estima rendimento futuro.
            unset($rendimentos);

            // Agrega os movimentos futuros por dia (chave: Y-m-d).
            $movimentos = [];
            $add = function (DateTime $data, int $delta) use (&$movimentos, $hoje, $ate) {
                if ($data > $hoje && $data <= $ate) {
                    $movimentos[$data->format('Y-m-d')] = ($movimentos[$data->format('Y-m-d')] ?? 0) + $delta;
                }
            };

            foreach ($receitas as $r) {
                $dataR = self::normalizaData(new DateTime(substr($r->data_hora, 0, 10)));
                if (self::aposCorte($dataR, $r->banco_id, $bancos)) {
                    $add($dataR, (int) $r->valor);
                }
            }
            foreach ($despesas as $d) {
                $efetiva = self::dataEfetiva($d, $bancos);
                if (self::aposCorte($efetiva, $d->banco_id, $bancos)) {
                    $add($efetiva, -(int) $d->valor);
                }
            }

            // Projeta os modelos recorrentes (salário, contas fixas) nos meses
            // futuros que ainda não têm um lançamento concreto gerado a partir
            // deles (evita contar em dobro o mês já gerado).
            $ocupados = [];
            foreach ($receitas as $r) {
                if (!empty($r->recorrente_id)) {
                    $ocupados['R'][$r->recorrente_id][date('Ym', strtotime($r->data_hora))] = true;
                }
            }
            foreach ($despesas as $d) {
                if (!empty($d->recorrente_id)) {
                    $ocupados['D'][$d->recorrente_id][date('Ym', strtotime($d->data_hora))] = true;
                }
            }

            $critRec = new TCriteria;
            $critRec->add(new TFilter('usuario_id', '=', $usuarioId));
            $recReceitas = (new TRepository('ReceitaRecorrente'))->load($critRec);
            $recDespesas = (new TRepository('DespesaRecorrente'))->load(clone $critRec);

            $projetaRecorrente = function ($modelos, $tipo, $sinal) use ($add, $ocupados, $hoje, $ate) {
                $limite = (clone $ate)->modify('first day of this month');
                foreach ($modelos as $m) {
                    if (empty($m->data_hora)) {
                        continue;
                    }
                    $diaBase = (int) date('d', strtotime($m->data_hora));
                    $cursor  = (clone $hoje)->modify('first day of this month');
                    while ($cursor <= $limite) {
                        $ano = (int) $cursor->format('Y');
                        $mes = (int) $cursor->format('n');
                        $ym  = sprintf('%04d%02d', $ano, $mes);
                        if (empty($ocupados[$tipo][$m->id][$ym])) {
                            $dia = min($diaBase, (int) date('t', mktime(0, 0, 0, $mes, 1, $ano)));
                            $ocorrencia = (new DateTime())->setDate($ano, $mes, $dia)->setTime(0, 0, 0);
                            $add($ocorrencia, $sinal * (int) $m->valor);
                        }
                        $cursor->modify('+1 month');
                    }
                }
            };
            $projetaRecorrente($recReceitas, 'R', 1);
            $projetaRecorrente($recDespesas, 'D', -1);

            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }

        ksort($movimentos);

        $pontos = [[
            'data'  => $hoje->format('Y-m-d'),
            'label' => 'Hoje',
            'saldo' => $saldoAtual,
        ]];

        $saldo = $saldoAtual;
        foreach ($movimentos as $dia => $delta) {
            $saldo += $delta;
            $pontos[] = [
                'data'  => $dia,
                'label' => DateTime::createFromFormat('Y-m-d', $dia)->format('d/m'),
                'saldo' => $saldo,
            ];
        }

        return $pontos;
    }

    /**
     * Calcula o saldo de cada banco (conta) do usuário, para o dashboard de contas.
     * Considera apenas os lançamentos vinculados a cada banco.
     *
     * @param int           $usuarioId
     * @param DateTime|null $hoje
     * @return stdClass[] Cada item: {id, nome, saldoInicial, saldoEmConta, comprometido, disponivel}
     */
    public static function calcularSaldoPorBanco($usuarioId, ?DateTime $hoje = null): array
    {
        $hoje = self::normalizaData($hoje ?? new DateTime());

        TTransaction::open('bolso');
        try {
            [$bancos, $receitas, $despesas, $rendimentos] = self::carregarDados($usuarioId);

            $resultado = [];
            foreach ($bancos as $banco) {
                $item = new stdClass;
                $item->id             = $banco->id;
                $item->nome           = $banco->nome;
                $item->saldoInicial   = (int) $banco->saldo_inicial;
                $item->saldoEmConta   = (int) $banco->saldo_inicial;
                $item->comprometido   = 0;
                $item->rendimento     = 0;      // rendimento bruto acumulado (contado no saldo)
                $item->ir             = 0;      // IR provisionado sobre o rendimento
                $item->disponivel     = (int) $banco->saldo_inicial;
                $item->liquido        = (int) $banco->saldo_inicial;
                // guarda dados para o cálculo de IR
                $item->_regime        = $banco->regime_tributario ?: 'tributavel';
                $item->_aplicacao     = !empty($banco->rendimento_data_aplicacao)
                    ? substr($banco->rendimento_data_aplicacao, 0, 10) : null;
                $resultado[$banco->id] = $item;
            }

            foreach ($receitas as $r) {
                if (empty($r->banco_id) || !isset($resultado[$r->banco_id])) {
                    continue;
                }
                $dataR = self::normalizaData(new DateTime(substr($r->data_hora, 0, 10)));
                if ($dataR <= $hoje && self::aposCorte($dataR, $r->banco_id, $bancos)) {
                    $resultado[$r->banco_id]->saldoEmConta += (int) $r->valor;
                }
            }

            foreach ($rendimentos as $rend) {
                if (empty($rend->banco_id) || !isset($resultado[$rend->banco_id])) {
                    continue;
                }
                $dataRend = self::normalizaData(new DateTime(substr($rend->data_ref, 0, 10)));
                if ($dataRend <= $hoje && self::aposCorte($dataRend, $rend->banco_id, $bancos)) {
                    $resultado[$rend->banco_id]->saldoEmConta += (int) $rend->valor_bruto;
                    $resultado[$rend->banco_id]->rendimento   += (int) $rend->valor_bruto;
                }
            }

            foreach ($despesas as $d) {
                if (empty($d->banco_id) || !isset($resultado[$d->banco_id])) {
                    continue;
                }
                $efetiva = self::dataEfetiva($d, $bancos);
                if (!self::aposCorte($efetiva, $d->banco_id, $bancos)) {
                    continue;
                }
                if ($efetiva <= $hoje) {
                    $resultado[$d->banco_id]->saldoEmConta -= (int) $d->valor;
                } elseif ($d->forma_pagamento === 'credito') {
                    $resultado[$d->banco_id]->comprometido += (int) $d->valor;
                }
            }

            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }

        foreach ($resultado as $item) {
            // IR provisionado sobre o rendimento, pela tabela regressiva (dias
            // desde a aplicação). Isento ou sem aplicação => sem IR.
            $dias = 0;
            if (!empty($item->_aplicacao)) {
                $dias = (int) (new DateTime($item->_aplicacao))->diff($hoje)->format('%a');
            }
            $item->ir = ImpostoRenda::provisao($item->rendimento, $dias, $item->_regime);

            $item->disponivel = $item->saldoEmConta - $item->comprometido;
            $item->liquido    = $item->saldoEmConta - $item->ir; // se resgatar hoje
            unset($item->_regime, $item->_aplicacao);
        }

        return array_values($resultado);
    }

    /**
     * Carrega bancos (indexados por id), receitas, despesas e rendimentos do
     * usuário. Requer uma transação aberta em 'bolso'.
     *
     * @return array{0: array<int,Banco>, 1: Receita[], 2: Despesa[], 3: Rendimento[]}
     */
    private static function carregarDados($usuarioId): array
    {
        $critBanco = new TCriteria;
        $critBanco->add(new TFilter('usuario_id', '=', $usuarioId));
        $critBanco->add(new TFilter('ativo', '=', 1));
        $bancos = [];
        foreach ((new TRepository('Banco'))->load($critBanco) as $banco) {
            $bancos[$banco->id] = $banco;
        }

        $critR = new TCriteria;
        $critR->add(new TFilter('usuario_id', '=', $usuarioId));
        $receitas = (new TRepository('Receita'))->load($critR);

        $critD = new TCriteria;
        $critD->add(new TFilter('usuario_id', '=', $usuarioId));
        $despesas = (new TRepository('Despesa'))->load($critD);

        $critRend = new TCriteria;
        $critRend->add(new TFilter('usuario_id', '=', $usuarioId));
        $rendimentos = (new TRepository('Rendimento'))->load($critRend);

        return [$bancos, $receitas, $despesas, $rendimentos];
    }

    /**
     * Data em que uma despesa de fato sai da conta, usando os bancos já
     * carregados (evita recarregar o banco do disco).
     */
    private static function dataEfetiva($despesa, array $bancos): DateTime
    {
        $dataLancamento = self::normalizaData(new DateTime(substr($despesa->data_hora, 0, 10)));

        if ($despesa->forma_pagamento === 'credito' && !empty($despesa->banco_id) && isset($bancos[$despesa->banco_id])) {
            $venc = $bancos[$despesa->banco_id]->calcularVencimentoFatura($dataLancamento);
            if ($venc) {
                return self::normalizaData($venc);
            }
        }

        return $dataLancamento;
    }

    /**
     * Diz se um movimento (na data informada) deve ser contado, considerando a
     * data de referência do saldo inicial do banco. Movimentos até a data de
     * referência (inclusive) já estão embutidos no saldo_inicial e não contam.
     * Sem data de referência (ou sem banco), conta normalmente.
     */
    private static function aposCorte(DateTime $data, $banco_id, array $bancos): bool
    {
        if (!empty($banco_id) && isset($bancos[$banco_id]) && !empty($bancos[$banco_id]->saldo_inicial_data)) {
            $corte = self::normalizaData(new DateTime(substr($bancos[$banco_id]->saldo_inicial_data, 0, 10)));
            return $data > $corte;
        }
        return true;
    }

    private static function normalizaData(DateTime $data): DateTime
    {
        return (clone $data)->setTime(0, 0, 0);
    }
}
