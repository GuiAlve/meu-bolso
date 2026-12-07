<?php

use Adianti\Registry\TSession;
use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Dashboard de análise de despesas (sem recorte mensal fixo): onde, quanto e com
 * que frequência se gasta. Oferece KPIs, ranking por categoria (mais caras /
 * mais e menos usadas), maiores despesas, débito x crédito, gasto por categoria
 * (donut) e evolução do gasto mês a mês. O período é configurável.
 */
class DashboardDespesas extends TPage
{
    public function __construct($param = null)
    {
        parent::__construct();

        $periodo = isset($param['periodo']) ? (string) $param['periodo'] : '12'; // meses; '0' = tudo

        // ---- Filtro de período ----
        $this->form = new TForm('form_dash_despesas');

        $opcoes = ['3' => 'Últimos 3 meses', '6' => 'Últimos 6 meses', '12' => 'Últimos 12 meses', '0' => 'Tudo'];
        $comboPeriodo = new TCombo('periodo');
        $comboPeriodo->addItems($opcoes);
        $comboPeriodo->setValue($periodo);
        $comboPeriodo->setSize('100%');

        $btn = new TButton('btn_search');
        $btn->setAction(new TAction([$this, 'onSearch']), 'Atualizar');
        $btn->setImage('fa:search');
        $btn->class = 'btn btn-primary w-100';

        $this->form->setFields([$comboPeriodo, $btn]);

        $mkLabel = function($texto) {
            $lbl = new TElement('label');
            $lbl->style = 'font-size:0.8rem; color:#666; display:block; margin-bottom:3px;';
            $lbl->add($texto);
            return $lbl;
        };
        $colPer = new TElement('div');
        $colPer->class = 'col-8 col-md-4 col-lg-3';
        $colPer->add($mkLabel('Período'));
        $colPer->add($comboPeriodo);
        $colBtn = new TElement('div');
        $colBtn->class = 'col-4 col-md-3 col-lg-2 mt-4';
        $colBtn->add($btn);
        $filterRow = new TElement('div');
        $filterRow->class = 'row g-2 align-items-end';
        $filterRow->add($colPer);
        $filterRow->add($colBtn);
        $filterCard = new TElement('div');
        $filterCard->class = 'card p-2 shadow-sm';
        $filterCard->style = 'margin: 0 10px 12px 10px;';
        $filterCard->add($filterRow);
        $this->form->add($filterCard);

        // ---- Carrega despesas do período ----
        $inicio = null;
        if ($periodo !== '0') {
            $inicio = (new DateTime('first day of this month'))
                ->modify('-' . ((int) $periodo - 1) . ' months')->setTime(0, 0, 0);
        }
        $fim = (new DateTime('today'))->setTime(23, 59, 59);

        TTransaction::open('bolso');

        $crit = new TCriteria;
        $crit->add(new TFilter('usuario_id', '=', TSession::getValue('userid')));
        if ($inicio) {
            $crit->add(new TFilter('data_hora', '>=', $inicio->format('Y-m-d H:i:s')));
        }
        $crit->add(new TFilter('data_hora', '<=', $fim->format('Y-m-d H:i:s')));
        $despesas = (new TRepository('Despesa'))->load($crit);

        // Cache de categorias
        $catCache = [];
        $getCat = function($id) use (&$catCache) {
            if (!isset($catCache[$id])) {
                $catCache[$id] = new Categoria($id);
            }
            return $catCache[$id];
        };

        $total = 0;
        $qtd   = count($despesas);
        $porCategoria = [];   // nome => ['total','qtd','cor']
        $porMes       = [];   // Y-m => total
        $porForma     = ['debito' => 0, 'credito' => 0];
        $maiores      = [];   // despesas individuais
        $maiorUnica   = null;

        foreach ($despesas as $d) {
            $valor = (int) $d->valor;
            $total += $valor;

            $cat  = $getCat($d->categoria_id);
            $nome = $cat->nome ?? 'Sem categoria';
            if (!isset($porCategoria[$nome])) {
                $porCategoria[$nome] = ['total' => 0, 'qtd' => 0, 'cor' => $cat->cor ?? '#999999'];
            }
            $porCategoria[$nome]['total'] += $valor;
            $porCategoria[$nome]['qtd']   += 1;

            $mes = substr($d->data_hora, 0, 7); // Y-m
            $porMes[$mes] = ($porMes[$mes] ?? 0) + $valor;

            $forma = ($d->forma_pagamento === 'credito') ? 'credito' : 'debito';
            $porForma[$forma] += $valor;

            $item = new stdClass;
            $item->descricao = $d->descricao ?: '(sem descrição)';
            $item->categoria = $nome;
            $item->cor       = $cat->cor ?? '#999999';
            $item->forma     = $forma;
            $item->valor     = $valor;
            $item->data      = substr($d->data_hora, 0, 10);
            $maiores[] = $item;

            if ($maiorUnica === null || $valor > $maiorUnica->valor) {
                $maiorUnica = $item;
            }
        }

        TTransaction::close();

        // ---- Derivados ----
        $ticketMedio = $qtd > 0 ? (int) round($total / $qtd) : 0;
        $nMeses      = max(1, count($porMes));
        $mediaMensal = (int) round($total / $nMeses);

        // Categoria mais cara (maior total) e mais usada (maior qtd)
        $catMaisCara = null; $catMaisUsada = null;
        foreach ($porCategoria as $nome => $info) {
            if ($catMaisCara === null || $info['total'] > $porCategoria[$catMaisCara]['total']) {
                $catMaisCara = $nome;
            }
            if ($catMaisUsada === null || $info['qtd'] > $porCategoria[$catMaisUsada]['qtd']) {
                $catMaisUsada = $nome;
            }
        }

        // Ordenações
        $catsPorTotal = $porCategoria; arsort($catsPorTotal); // mantém chaves
        $catsPorTotal = array_map(null, array_keys($catsPorTotal), $catsPorTotal);

        $catsPorQtd = $porCategoria;
        uasort($catsPorQtd, fn($a, $b) => $b['qtd'] <=> $a['qtd']);

        usort($maiores, fn($a, $b) => $b->valor <=> $a->valor);
        $topMaiores = array_slice($maiores, 0, 10);

        ksort($porMes);

        // ======== RENDER ========
        $vbox = new TVBox;
        $vbox->style = 'width:100%; max-width:100%; box-sizing:border-box; padding:10px; overflow-x:hidden;';
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $vbox->add($this->form);

        $panel = new TPanelGroup('<i class="fa-solid fa-magnifying-glass-chart fa-2x" style="margin-right:8px;"></i><b style="font-size:24px;">Análise de despesas</b>');
        $vbox->add($panel);

        if ($qtd === 0) {
            $vazio = new TElement('div');
            $vazio->style = 'text-align:center; color:#9e9e9e; padding:40px 0;';
            $vazio->add('Nenhuma despesa no período selecionado.');
            $panel->add($vazio);
            parent::add($vbox);
            return;
        }

        // KPIs
        $kpis =
            self::card('Total gasto', $total, '#c62828') .
            self::card('Média por mês', $mediaMensal, '#ef6c00') .
            self::card('Gasto médio por despesa', $ticketMedio, '#6a1b9a') .
            self::cardTexto('Lançamentos', (string) $qtd, '#1565c0');
        $panel->add("<div class='row g-2 g-md-3'>{$kpis}</div>");

        // Insights (destaques)
        $insights =
            self::cardTexto('Categoria mais cara', htmlspecialchars($catMaisCara, ENT_QUOTES) . '<br><small style="color:#c62828;">' . self::brl($porCategoria[$catMaisCara]['total']) . '</small>', '#c62828', 'col-12 col-md-4') .
            self::cardTexto('Categoria mais usada', htmlspecialchars($catMaisUsada, ENT_QUOTES) . '<br><small style="color:#1565c0;">' . $porCategoria[$catMaisUsada]['qtd'] . ' lançamentos</small>', '#1565c0', 'col-6 col-md-4') .
            self::cardTexto('Maior despesa', htmlspecialchars($maiorUnica->descricao, ENT_QUOTES) . '<br><small style="color:#c62828;">' . self::brl($maiorUnica->valor) . '</small>', '#c62828', 'col-6 col-md-4');
        $panel->add("<div class='row g-2 g-md-3' style='margin-top:8px;'>{$insights}</div>");

        // Débito x Crédito
        $totFormas = max(1, $porForma['debito'] + $porForma['credito']);
        $pctDeb = round($porForma['debito'] / $totFormas * 100);
        $pctCre = round($porForma['credito'] / $totFormas * 100);
        $formasHtml =
            self::cardTexto('Débito', self::brl($porForma['debito']) . '<br><small style="color:#777;">' . $pctDeb . '%</small>', '#2e7d32', 'col-6') .
            self::cardTexto('Crédito', self::brl($porForma['credito']) . '<br><small style="color:#777;">' . $pctCre . '%</small>', '#ef6c00', 'col-6');
        $panel->add("<div class='row g-2 g-md-3' style='margin-top:8px;'>{$formasHtml}</div>");

        // Donut por categoria
        $dataPie = [['Categoria', 'Total']];
        $pieColors = [];
        foreach ($catsPorTotal as $row) {
            $nome = $row[0]; $info = $row[1];
            $dataPie[]   = [$nome, round($info['total'] / 100, 2)];
            $pieColors[] = $info['cor'];
        }
        $pieCard = new TElement('div');
        $pieCard->class = 'card p-3 shadow-sm';
        $pieCard->style = 'margin-top:16px; overflow:hidden; max-width:100%;';
        $pieCard->add('<h5 style="margin-bottom:10px;">Gasto por categoria</h5>');
        $pie = new THtmlRenderer('app/resources/dashboard_despesas_pie.html');
        $pie->enableSection('main', [
            'data' => json_encode($dataPie), 'colors' => json_encode($pieColors),
            'width' => '100%', 'height' => '400px', 'uniqid' => uniqid()
        ]);
        $pieCard->add($pie);
        $panel->add($pieCard);

        // Evolução mensal (barras)
        if (count($porMes) > 1) {
            $dataBar = [['Mês', 'Gasto']];
            foreach ($porMes as $ym => $val) {
                $label = DateTime::createFromFormat('Y-m-d', $ym . '-01')->format('m/y');
                $dataBar[] = [$label, round($val / 100, 2)];
            }
            $barCard = new TElement('div');
            $barCard->class = 'card p-3 shadow-sm';
            $barCard->style = 'margin-top:16px; overflow:hidden; max-width:100%;';
            $barCard->add('<h5 style="margin-bottom:10px;">Evolução do gasto por mês</h5>');
            $bar = new THtmlRenderer('app/resources/dashboard_barras.html');
            $bar->enableSection('main', [
                'data' => json_encode($dataBar), 'cor' => '#c62828',
                'width' => '100%', 'height' => '320px', 'uniqid' => uniqid()
            ]);
            $barCard->add($bar);
            $panel->add($barCard);
        }

        // Tabela: ranking por categoria
        $panel->add(self::tabelaCategorias($catsPorTotal, $total));

        // Mais usadas / Menos usadas (por frequência)
        $panel->add(self::listasFrequencia($catsPorQtd));

        // Maiores despesas
        $panel->add(self::tabelaMaiores($topMaiores));

        parent::add($vbox);
    }

    // ---------- Blocos de tabela ----------

    private static function tabelaCategorias(array $catsPorTotal, int $total): TElement
    {
        $grid = new BootstrapDatagridWrapper(new TDataGrid);
        $grid->width = '100%';

        $c_nome  = new TDataGridColumn('nome', 'Categoria', 'left');
        $c_qtd   = new TDataGridColumn('qtd', 'Lançamentos', 'center');
        $c_total = new TDataGridColumn('total', 'Total', 'center');
        $c_media = new TDataGridColumn('media', 'Ticket médio', 'center');
        $c_pct   = new TDataGridColumn('pct', '% do total', 'center');

        foreach (['Categoria'=>$c_nome,'Lançamentos'=>$c_qtd,'Total'=>$c_total,'Ticket médio'=>$c_media,'% do total'=>$c_pct] as $lbl=>$col) {
            $col->setDataProperty('data-label', $lbl);
        }

        $c_nome->setTransformer(function($v, $o) {
            $nome = htmlspecialchars($v, ENT_QUOTES);
            return "<span style='background-color:{$o->cor}; color:#fff; padding:3px 10px; border-radius:12px; font-size:0.85em; font-weight:600;'>{$nome}</span>";
        });
        $c_total->setTransformer(fn($v) => self::brl($v));
        $c_media->setTransformer(fn($v) => self::brl($v));
        $c_pct->setTransformer(function($v) {
            return "<div style='background:#eee;border-radius:8px;height:10px;width:120px;overflow:hidden;display:inline-block;vertical-align:middle;'>
                        <div style='width:{$v}%;background:#c62828;height:10px;'></div>
                    </div> <span style='font-size:0.85em;color:#555;'>{$v}%</span>";
        });

        $grid->addColumn($c_nome);
        $grid->addColumn($c_qtd);
        $grid->addColumn($c_total);
        $grid->addColumn($c_media);
        $grid->addColumn($c_pct);
        $grid->createModel();

        foreach ($catsPorTotal as $row) {
            $nome = $row[0]; $info = $row[1];
            $item = new stdClass;
            $item->nome  = $nome;
            $item->cor   = $info['cor'];
            $item->qtd   = $info['qtd'];
            $item->total = $info['total'];
            $item->media = $info['qtd'] > 0 ? (int) round($info['total'] / $info['qtd']) : 0;
            $item->pct   = $total > 0 ? round($info['total'] / $total * 100) : 0;
            $grid->addItem($item);
        }

        $card = new TElement('div');
        $card->class = 'card p-3 shadow-sm';
        $card->style = 'margin-top:16px; overflow-x:auto;';
        $card->add('<h5 style="margin-bottom:10px;">Por categoria (ranking por total)</h5>');
        $card->add($grid);
        return $card;
    }

    private static function listasFrequencia(array $catsPorQtd): TElement
    {
        $mais = array_slice($catsPorQtd, 0, 5, true);
        $menos = array_slice(array_reverse($catsPorQtd, true), 0, 5, true);

        $render = function($titulo, $lista) {
            $html = "<h6 style='margin:4px 0 8px;'>{$titulo}</h6><ul style='list-style:none;padding:0;margin:0;'>";
            foreach ($lista as $nome => $info) {
                $nomeEsc = htmlspecialchars($nome, ENT_QUOTES);
                $html .= "<li style='display:flex;justify-content:space-between;padding:4px 0;border-bottom:1px solid #f0f0f0;'>
                            <span><span style='display:inline-block;width:10px;height:10px;border-radius:50%;background:{$info['cor']};margin-right:6px;'></span>{$nomeEsc}</span>
                            <span style='color:#555;'>{$info['qtd']}x</span>
                          </li>";
            }
            return $html . "</ul>";
        };

        $colA = new TElement('div');
        $colA->class = 'col-12 col-md-6';
        $colA->add($render('Mais usadas (frequência)', $mais));
        $colB = new TElement('div');
        $colB->class = 'col-12 col-md-6';
        $colB->add($render('Menos usadas (frequência)', $menos));

        $row = new TElement('div');
        $row->class = 'row g-3';
        $row->add($colA);
        $row->add($colB);

        $card = new TElement('div');
        $card->class = 'card p-3 shadow-sm';
        $card->style = 'margin-top:16px;';
        $card->add($row);
        return $card;
    }

    private static function tabelaMaiores(array $maiores): TElement
    {
        $grid = new BootstrapDatagridWrapper(new TDataGrid);
        $grid->width = '100%';

        $c_desc  = new TDataGridColumn('descricao', 'Descrição', 'left');
        $c_cat   = new TDataGridColumn('categoria', 'Categoria', 'center');
        $c_forma = new TDataGridColumn('forma', 'Pagamento', 'center');
        $c_data  = new TDataGridColumn('data', 'Data', 'center');
        $c_valor = new TDataGridColumn('valor', 'Valor', 'center');

        foreach (['Descrição'=>$c_desc,'Categoria'=>$c_cat,'Pagamento'=>$c_forma,'Data'=>$c_data,'Valor'=>$c_valor] as $lbl=>$col) {
            $col->setDataProperty('data-label', $lbl);
        }

        $c_cat->setTransformer(function($v, $o) {
            $nome = htmlspecialchars($v, ENT_QUOTES);
            return "<span style='background-color:{$o->cor}; color:#fff; padding:3px 10px; border-radius:12px; font-size:0.85em; font-weight:600;'>{$nome}</span>";
        });
        $c_forma->setTransformer(fn($v) => $v === 'credito' ? 'Crédito' : 'Débito');
        $c_data->setTransformer(fn($v) => TDate::date2br($v));
        $c_valor->setTransformer(fn($v) => "<span style='color:#c62828;font-weight:600;'>" . self::brl($v) . "</span>");

        $grid->addColumn($c_desc);
        $grid->addColumn($c_cat);
        $grid->addColumn($c_forma);
        $grid->addColumn($c_data);
        $grid->addColumn($c_valor);
        $grid->createModel();

        foreach ($maiores as $m) {
            $grid->addItem($m);
        }

        $card = new TElement('div');
        $card->class = 'card p-3 shadow-sm';
        $card->style = 'margin-top:16px; overflow-x:auto;';
        $card->add('<h5 style="margin-bottom:10px;">Maiores despesas</h5>');
        $card->add($grid);
        return $card;
    }

    // ---------- Helpers ----------

    private static function brl(int $centavos): string
    {
        return 'R$ ' . number_format($centavos / 100, 2, ',', '.');
    }

    private static function card($titulo, $valorCentavos, $cor, $colClass = 'col-6 col-md-3')
    {
        return self::cardTexto($titulo, self::brl((int) $valorCentavos), $cor, $colClass);
    }

    private static function cardTexto($titulo, $html, $cor, $colClass = 'col-6 col-md-3')
    {
        return "
            <div class='{$colClass}'>
                <div class='card p-2 text-center shadow-sm h-100'>
                    <div style='font-size: 0.95rem; color: #666;'>{$titulo}</div>
                    <div style='font-size: 1.15rem; color: {$cor}; font-weight: bold;'>{$html}</div>
                </div>
            </div>";
    }

    public function onSearch($param)
    {
        AdiantiCoreApplication::loadPage(__CLASS__, '', ['periodo' => $param['periodo'] ?? '12']);
    }
}
