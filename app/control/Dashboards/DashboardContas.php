<?php

use Adianti\Registry\TSession;

/**
 * Dashboard de contas: mostra cada banco com o saldo guardado (saldo em conta),
 * o comprometido em faturas de crédito e o disponível real. Separado do
 * dashboard de Receitas x Despesas.
 */
class DashboardContas extends TPage
{
    public function __construct($param = null)
    {
        parent::__construct();

        $userId = TSession::getValue('userid');
        $contas = SaldoService::calcularSaldoPorBanco($userId);

        $totalConta        = 0;
        $totalComprometido = 0;
        $totalDisponivel   = 0;
        $totalRendimento   = 0;
        $totalIr           = 0;
        $totalLiquido      = 0;
        foreach ($contas as $c) {
            $totalConta        += $c->saldoEmConta;
            $totalComprometido += $c->comprometido;
            $totalDisponivel   += $c->disponivel;
            $totalRendimento   += $c->rendimento;
            $totalIr           += $c->ir;
            $totalLiquido      += $c->liquido;
        }

        // Cards de totais
        $corDisponivel = $totalDisponivel < 0 ? '#e53935' : '#2e7d32';
        $cards =
            self::card('Saldo em conta (total)', $totalConta, '#1565c0', 'col-6 col-md-4') .
            self::card('Comprometido (total)', $totalComprometido, '#ef6c00', 'col-6 col-md-4') .
            self::card('Disponível real (total)', $totalDisponivel, $corDisponivel, 'col-6 col-md-4') .
            self::card('Rendeu bruto (total)', $totalRendimento, '#2e7d32', 'col-6 col-md-4') .
            self::card('IR estimado (total)', $totalIr, '#ef6c00', 'col-6 col-md-4') .
            self::card('Líquido se resgatar (total)', $totalLiquido, '#1565c0', 'col-6 col-md-4');

        $panel = new TPanelGroup('<i class="fa-solid fa-building-columns fa-2x" style="margin-right:8px;"></i><b style="font-size:24px;">Contas</b>');
        $panel->addHeaderActionLink('<b>Novo banco</b>', new TAction(['BancoForm', 'onNovo'], ['register_state' => 'false']), 'fa:plus green');
        $panel->addHeaderActionLink('Aportes', new TAction(['AporteLista', 'onReload']), 'fa:sack-dollar blue');
        $panel->add("<div class='row g-2 g-md-3'>{$cards}</div>");

        // Grid por conta
        if (!empty($contas)) {
            $grid = new BootstrapDatagridWrapper(new TDataGrid);
            $grid->width = '100%';

            $fmt = function($valor) {
                return 'R$ ' . number_format($valor / 100, 2, ',', '.');
            };

            $col_nome     = new TDataGridColumn('nome', 'Conta', 'left');
            $col_inicial  = new TDataGridColumn('saldoInicial', 'Saldo inicial', 'center');
            $col_conta    = new TDataGridColumn('saldoEmConta', 'Saldo em conta', 'center');
            $col_compr    = new TDataGridColumn('comprometido', 'Comprometido', 'center');
            $col_disp     = new TDataGridColumn('disponivel', 'Disponível', 'center');
            $col_rend     = new TDataGridColumn('rendimento', 'Rendeu', 'center');
            $col_ir       = new TDataGridColumn('ir', 'IR estim.', 'center');
            $col_liq      = new TDataGridColumn('liquido', 'Líquido', 'center');

            $col_nome->setDataProperty('data-label', 'Conta');
            $col_inicial->setDataProperty('data-label', 'Saldo inicial');
            $col_conta->setDataProperty('data-label', 'Saldo em conta');
            $col_compr->setDataProperty('data-label', 'Comprometido');
            $col_disp->setDataProperty('data-label', 'Disponível');
            $col_rend->setDataProperty('data-label', 'Rendeu');
            $col_ir->setDataProperty('data-label', 'IR estimado');
            $col_liq->setDataProperty('data-label', 'Líquido');

            $col_inicial->setTransformer($fmt);
            $col_conta->setTransformer(function($value) use ($fmt) {
                return "<span style='color:#1565c0; font-weight:600;'>" . $fmt($value) . "</span>";
            });
            $col_compr->setTransformer(function($value) use ($fmt) {
                $cor = $value > 0 ? '#ef6c00' : '#777';
                return "<span style='color:{$cor};'>" . $fmt($value) . "</span>";
            });
            $col_disp->setTransformer(function($value) use ($fmt) {
                $cor = $value < 0 ? '#e53935' : '#2e7d32';
                return "<span style='color:{$cor}; font-weight:600;'>" . $fmt($value) . "</span>";
            });
            $col_rend->setTransformer(function($value) use ($fmt) {
                $cor = $value > 0 ? '#2e7d32' : '#777';
                return "<span style='color:{$cor};'>" . $fmt($value) . "</span>";
            });
            $col_ir->setTransformer(function($value) use ($fmt) {
                $cor = $value > 0 ? '#ef6c00' : '#777';
                return "<span style='color:{$cor};'>" . $fmt($value) . "</span>";
            });
            $col_liq->setTransformer(function($value) use ($fmt) {
                $cor = $value < 0 ? '#e53935' : '#1565c0';
                return "<span style='color:{$cor}; font-weight:600;'>" . $fmt($value) . "</span>";
            });

            $grid->addColumn($col_nome);
            $grid->addColumn($col_inicial);
            $grid->addColumn($col_conta);
            $grid->addColumn($col_compr);
            $grid->addColumn($col_disp);
            $grid->addColumn($col_rend);
            $grid->addColumn($col_ir);
            $grid->addColumn($col_liq);

            // Editar o banco direto daqui
            $acao_editar = new TDataGridAction(['BancoForm', 'onEdit'], ['id' => '{id}', 'register_state' => 'false']);
            $grid->addAction($acao_editar, 'Editar banco', 'far:edit blue');

            // Adicionar um aporte já com a conta preenchida
            $acao_aporte = new TDataGridAction(['AporteForm', 'onNovo'], ['banco_id' => '{id}', 'register_state' => 'false']);
            $grid->addAction($acao_aporte, 'Novo aporte', 'fa:sack-dollar green');

            $grid->createModel();
            foreach ($contas as $c) {
                $grid->addItem($c);
            }

            $cardGrid = new TElement('div');
            $cardGrid->class = 'card p-3 shadow-sm';
            $cardGrid->style = 'margin-top:15px; overflow-x:auto;';
            $cardGrid->add($grid);

            $panel->add($cardGrid);
        } else {
            $vazio = new TElement('div');
            $vazio->style = 'text-align:center; color:#9e9e9e; padding:30px 0;';
            $vazio->add('Nenhuma conta cadastrada. Cadastre um banco e informe o saldo inicial.');
            $panel->add($vazio);
        }

        // Projeção do saldo no tempo (salário/receitas futuras e vencimento de faturas)
        $projecao = SaldoService::projetar($userId, (new DateTime('today'))->modify('+3 months'));

        $timelineCard = new TElement('div');
        $timelineCard->class = 'card p-3 shadow-sm';
        $timelineCard->style = 'margin-top:15px; overflow:hidden; max-width:100%;';

        $timelineTitle = new TElement('h5');
        $timelineTitle->style = 'margin-bottom:4px;';
        $timelineTitle->add('Projeção do saldo (próximos 3 meses)');
        $timelineCard->add($timelineTitle);

        $timelineSub = new TElement('div');
        $timelineSub->style = 'font-size:0.8rem; color:#777; margin-bottom:10px;';
        $timelineSub->add('Saldo ao longo do tempo, aplicando salário/receitas futuras, aportes e o vencimento das faturas de crédito.');
        $timelineCard->add($timelineSub);

        if (count($projecao) > 1) {
            $dataLine = [['Data', 'Saldo projetado']];
            foreach ($projecao as $p) {
                $dataLine[] = [$p['label'], round($p['saldo'] / 100, 2)];
            }

            $timeline = new THtmlRenderer('app/resources/dashboard_saldo_timeline.html');
            $timeline->enableSection('main', [
                'data'   => json_encode($dataLine),
                'cor'    => '#1565c0',
                'width'  => '100%',
                'height' => '340px',
                'uniqid' => uniqid()
            ]);
            $timelineCard->add($timeline);
        } else {
            $vazioProj = new TElement('div');
            $vazioProj->style = 'text-align:center; color:#9e9e9e; padding:30px 0;';
            $vazioProj->add('Sem lançamentos futuros para projetar. Lance o salário ou despesas com data futura para ver a projeção.');
            $timelineCard->add($vazioProj);
        }

        $panel->add($timelineCard);

        $vbox = new TVBox;
        $vbox->style = 'width:100%; max-width:100%; box-sizing:border-box; padding:10px; overflow-x:hidden;';
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $vbox->add($panel);

        parent::add($vbox);
    }

    private static function card($titulo, $valorCentavos, $cor, $colClass = 'col-6 col-md-4')
    {
        $valor = number_format($valorCentavos / 100, 2, ',', '.');

        return "
            <div class='{$colClass}'>
                <div class='card p-2 text-center shadow-sm h-100'>
                    <div style='font-size: 0.95rem; color: #666;'>{$titulo}</div>
                    <div style='font-size: 1.2rem; color: {$cor}; font-weight: bold;'>R$ {$valor}</div>
                </div>
            </div>";
    }
}
