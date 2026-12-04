<?php

/**
 * Gera as receitas concretas do mês atual a partir dos modelos de receita
 * recorrente (ex.: salário). Espelha o DespesaRecorrenteService.
 */
class ReceitaRecorrenteService
{
    public static function gerarReceitas()
    {
        TTransaction::open('bolso');

        $repo = new TRepository('ReceitaRecorrente');
        $criteria = new TCriteria;

        $usuarioId = TSession::getValue('userid');
        $criteria->add(new TFilter('usuario_id', '=', $usuarioId));

        $modelos  = $repo->load($criteria);
        $mesAtual = date('m');
        $anoAtual = date('Y');

        foreach ($modelos as $modelo) {
            // Dia e hora originais do modelo
            $dia  = date('d', strtotime($modelo->data_hora));
            $hora = date('H:i:s', strtotime($modelo->data_hora));

            // Data/hora no mês e ano atuais
            $dataLancamento = sprintf('%04d-%02d-%02d %s', $anoAtual, $mesAtual, $dia, $hora);

            if ($modelo->ultima_geracao == null) {
                $modelo->ultima_geracao = date('yyyy-mm-dd');
            }

            // Já gerou receita para esse mês/ano?
            $ultimaGeracao    = date('Ym', strtotime($modelo->ultima_geracao));
            $mesAnoLancamento = date('Ym', strtotime($dataLancamento));

            if ($ultimaGeracao == $mesAnoLancamento) {
                continue;
            }

            $receita = new Receita;
            $receita->valor        = $modelo->valor;
            $receita->categoria_id = $modelo->categoria_id;
            $receita->descricao    = $modelo->descricao;
            $receita->banco_id     = $modelo->banco_id;
            $receita->usuario_id   = $modelo->usuario_id;
            $receita->recorrente_id = $modelo->id;
            $receita->data_hora    = $dataLancamento;
            $receita->store();

            // Atualiza ultima_geracao
            $modelo->ultima_geracao = $dataLancamento;
            $modelo->store();
        }

        TTransaction::close();
    }
}
