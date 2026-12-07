<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * RendimentoJob
 *
 * Job agendável (Administração → Agendamentos) / cron. Rode uma vez por dia:
 *
 *   php cmd.php "class=RendimentoJob&method=run"
 *
 * A cada execução:
 *  1. Atualiza a taxa CDI (CdiService::atualizar, busca no Banco Central).
 *  2. Para cada conta que rende, credita o rendimento BRUTO dos dias úteis
 *     ainda não creditados (a série CDI só tem dia útil). O rendimento é
 *     composto: cada dia rende sobre o saldo acumulado do dia anterior.
 *
 * O IR não é descontado aqui — é provisionado no SaldoService (retido só no
 * resgate). O cálculo usa o saldo de abertura da janela a creditar, o que é
 * exato quando o job roda diariamente (1 dia por vez).
 */
class RendimentoJob implements AdiantiJob
{
    public static function run()
    {
        CdiService::atualizar();

        $hoje = (new DateTime('today'))->format('Y-m-d');

        // Coleta as contas que rendem (de todos os usuários).
        TTransaction::open('bolso');
        $crit = new TCriteria;
        $crit->add(new TFilter('rende', '=', 1));
        $crit->add(new TFilter('ativo', '=', 1));
        $contas = [];
        foreach ((new TRepository('Banco'))->load($crit) as $b) {
            if (empty($b->cdi_percentual)) {
                continue;
            }
            // Data do primeiro aporte desta conta (base quando nunca creditou).
            $primeiroAporte = Aporte::where('banco_id', '=', $b->id)->orderBy('data_ref', 'asc')->first();
            if (!$primeiroAporte || empty($primeiroAporte->data_ref)) {
                continue; // sem aporte: nada aplicado ainda
            }

            $conta = new stdClass;
            $conta->id         = $b->id;
            $conta->usuario_id = $b->usuario_id;
            $conta->pct        = (float) $b->cdi_percentual;
            $conta->aplicacao  = substr($primeiroAporte->data_ref, 0, 10);
            $contas[] = $conta;
        }
        TTransaction::close();

        foreach ($contas as $conta) {
            self::creditarConta($conta, $hoje);
        }
    }

    private static function creditarConta(stdClass $conta, string $hoje): void
    {
        // Último dia já creditado (ou a data de aplicação, se nunca creditou).
        TTransaction::open('bolso');
        $ultimo = Rendimento::where('banco_id', '=', $conta->id)->orderBy('data_ref', 'desc')->first();
        $base = ($ultimo && !empty($ultimo->data_ref)) ? substr($ultimo->data_ref, 0, 10) : $conta->aplicacao;

        // Dias úteis (com CDI) ainda não creditados.
        $dias = CdiTaxa::where('data_ref', '>', $base)
            ->where('data_ref', '<=', $hoje)
            ->orderBy('data_ref', 'asc')
            ->load();
        TTransaction::close();

        if (empty($dias)) {
            return;
        }

        // Saldo de abertura: saldo em conta desta conta na data base.
        $contasSaldo = SaldoService::calcularSaldoPorBanco($conta->usuario_id, new DateTime($base));
        $saldo = 0;
        foreach ($contasSaldo as $cs) {
            if ($cs->id == $conta->id) {
                $saldo = $cs->saldoEmConta;
                break;
            }
        }

        TTransaction::open('bolso');
        try {
            foreach ($dias as $dia) {
                $taxa = (float) $dia->taxa_dia;                 // % a.d.
                $rend = (int) round($saldo * ($taxa / 100) * ($conta->pct / 100));

                if ($rend == 0) {
                    continue; // saldo zerado/negativo: nada a creditar
                }

                $r = new Rendimento;
                $r->banco_id       = $conta->id;
                $r->usuario_id     = $conta->usuario_id;
                $r->data_ref       = substr($dia->data_ref, 0, 10);
                $r->valor_bruto    = $rend;
                $r->cdi_percentual = $conta->pct;
                $r->taxa_dia       = $taxa;
                $r->store();

                $saldo += $rend; // compõe para o próximo dia
            }
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }
    }
}
