<?php

use Adianti\Registry\TSession;
use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Dashboard de análise de parcelamentos: agrupa as despesas por
 * `parcelamento_registro` (cada grupo é uma compra parcelada) e mostra o quanto
 * ainda falta pagar, o compromisso de cada mês à frente, a maior compra, a maior
 * parcela e o acompanhamento da meta de teto mensal de parcelas.
 */
class DashboardParcelamentos extends TPage
{
    public function __construct($param = null)
    {
        parent::__construct();

        $userId = TSession::getValue('userid');

        $hoje     = (new DateTime('today'))->setTime(23, 59, 59);
        $mesAtual = date('Y-m');

        TTransaction::open('bolso');

        // Todas as despesas parceladas do usuário
        $crit = new TCriteria;
        $crit->add(new TFilter('usuario_id', '=', $userId));
        $crit->add(new TFilter('parcelamento_registro', 'is not', null));
        $despesas = (new TRepository('Despesa'))->load($crit);

        $metaMensal = Meta::obterValor($userId, MetaParcelaForm::CHAVE);

        // Cache de categorias
        $catCache = [];
        $getCat = function($id) use (&$catCache) {
            if (!isset($catCache[$id])) {
                $catCache[$id] = new Categoria($id);
            }
            return $catCache[$id];
        };

        $grupos         = [];   // registro => dados da compra
        $comprometidoMes = [];  // Y-m => total (todas as parcelas)
        $totalGeral     = 0;
        $emAberto       = 0;    // parcelas deste mês em diante
        $maiorParcela   = null; // stdClass da maior parcela individual

        foreach ($despesas as $d) {
            $reg   = $d->parcelamento_registro;
            $valor = (int) $d->valor;
            $data  = substr((string) $d->data_hora, 0, 10);
            $mes   = substr((string) $d->data_hora, 0, 7);

            $totalGeral += $valor;
            $comprometidoMes[$mes] = ($comprometidoMes[$mes] ?? 0) + $valor;
            if ($mes >= $mesAtual) {
                $emAberto += $valor;
            }

            $cat  = $getCat($d->categoria_id);
            $nome = $cat->nome ?? 'Sem categoria';

            if (!isset($grupos[$reg])) {
                $grupos[$reg] = [
                    'descricao'   => $d->descricao ?: '(sem descrição)',
                    'categoria'   => $nome,
                    'cor'         => $cat->cor ?? '#999999',
                    'total'       => 0,
                    'parcelas'    => 0,
                    'pagas'       => 0,
                    'valorParc'   => $valor,
                    'primeira'    => $data,
                    'ultima'      => $data,
                ];
            }
            $g = &$grupos[$reg];
            $g['total']    += $valor;
            $g['parcelas'] += 1;
            if ($data <= $hoje->format('Y-m-d')) {
                $g['pagas'] += 1;
            }
            if ($data < $g['primeira']) { $g['primeira'] = $data; $g['valorParc'] = $valor; }
            if ($data > $g['ultima'])   { $g['ultima']   = $data; }
            unset($g);

            if ($maiorParcela === null || $valor > $maiorParcela->valor) {
                $maiorParcela = (object) [
                    'descricao' => $d->descricao ?: '(sem descrição)',
                    'valor'     => $valor,
                    'data'      => $data,
                ];
            }
        }

        TTransaction::close();

        $vbox = new TVBox;
        $vbox->style = 'width:100%; max-width:100%; box-sizing:border-box; padding:10px; overflow-x:hidden;';
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));

        $panel = new TPanelGroup('<i class="fa-solid fa-credit-card fa-2x" style="margin-right:8px;"></i><b style="font-size:24px;">Parcelamentos</b>');
        $panel->addHeaderActionLink('<b>Definir meta</b>', new TAction(['MetaParcelaForm', 'onEdit'], ['register_state' => 'false']), 'fa:bullseye orange');
        $vbox->add($panel);

        if (empty($grupos)) {
            $vazio = new TElement('div');
            $vazio->style = 'text-align:center; color:#9e9e9e; padding:40px 0;';
            $vazio->add('Nenhuma compra parcelada lançada. Lance uma despesa com mais de uma parcela para ver a análise aqui.');
            $panel->add($vazio);
            parent::add($vbox);
            return;
        }

        // ---- Derivados ----
        // Maior compra parcelada
        $maiorCompra = null;
        foreach ($grupos as $g) {
            if ($maiorCompra === null || $g['total'] > $maiorCompra['total']) {
                $maiorCompra = $g;
            }
        }

        // Meses deste mês em diante (compromisso futuro)
        $mesesFrente = [];
        foreach ($comprometidoMes as $mes => $val) {
            if ($mes >= $mesAtual) {
                $mesesFrente[$mes] = $val;
            }
        }
        ksort($mesesFrente);

        $compromissoEsteMes = $comprometidoMes[$mesAtual] ?? 0;
        $piorMes = null; $piorMesValor = 0;
        foreach ($mesesFrente as $mes => $val) {
            if ($val > $piorMesValor) { $piorMesValor = $val; $piorMes = $mes; }
        }

        $labelMes = function($ym) {
            return DateTime::createFromFormat('Y-m-d', $ym . '-01')->format('m/Y');
        };

        // ---- KPIs ----
        $kpis =
            self::card('Total em parcelamentos', $totalGeral, '#6a1b9a') .
            self::card('Em aberto (deste mês em diante)', $emAberto, '#c62828') .
            self::card('Compromisso deste mês', $compromissoEsteMes, '#ef6c00') .
            self::cardTexto('Compras parceladas', (string) count($grupos), '#1565c0');
        $panel->add("<div class='row g-2 g-md-3'>{$kpis}</div>");

        // ---- Insights ----
        $insights =
            self::cardTexto('Maior compra parcelada', htmlspecialchars($maiorCompra['descricao'], ENT_QUOTES) . '<br><small style="color:#6a1b9a;">' . self::brl($maiorCompra['total']) . ' em ' . $maiorCompra['parcelas'] . 'x</small>', '#6a1b9a', 'col-12 col-md-4') .
            self::cardTexto('Maior parcela', htmlspecialchars($maiorParcela->descricao, ENT_QUOTES) . '<br><small style="color:#c62828;">' . self::brl($maiorParcela->valor) . '</small>', '#c62828', 'col-6 col-md-4') .
            self::cardTexto('Mês mais pesado à frente', ($piorMes ? $labelMes($piorMes) : '—') . '<br><small style="color:#ef6c00;">' . self::brl($piorMesValor) . '</small>', '#ef6c00', 'col-6 col-md-4');
        $panel->add("<div class='row g-2 g-md-3' style='margin-top:8px;'>{$insights}</div>");

        // ---- Meta ----
        $panel->add(self::blocoMeta($metaMensal, $compromissoEsteMes, $mesesFrente, $labelMes));

        // ---- Compromisso por mês (barras) ----
        if (count($mesesFrente) >= 1) {
            $dataBar = [['Mês', 'Parcelas']];
            foreach ($mesesFrente as $ym => $val) {
                $dataBar[] = [$labelMes($ym), round($val / 100, 2)];
            }
            $barCard = new TElement('div');
            $barCard->class = 'card p-3 shadow-sm';
            $barCard->style = 'margin-top:16px; overflow:hidden; max-width:100%;';
            $barCard->add('<h5 style="margin-bottom:10px;">Compromisso com parcelas por mês (deste mês em diante)</h5>');
            $bar = new THtmlRenderer('app/resources/dashboard_barras.html');
            $bar->enableSection('main', [
                'data' => json_encode($dataBar), 'cor' => '#6a1b9a',
                'width' => '100%', 'height' => '320px', 'uniqid' => uniqid()
            ]);
            $barCard->add($bar);
            $panel->add($barCard);
        }

        // ---- Tabela de compras parceladas ----
        $panel->add(self::tabelaCompras($grupos));

        parent::add($vbox);
    }

    /**
     * Recarrega o dashboard (usado como pos_action apos salvar a meta).
     * Toda a montagem ja ocorre no construtor; aqui so existe para ser um
     * callback valido do TAction.
     */
    public function onReload($param = null)
    {
    }

    // ---------- Blocos ----------

    private static function blocoMeta(int $metaMensal, int $compromissoEsteMes, array $mesesFrente, callable $labelMes): TElement
    {
        $card = new TElement('div');
        $card->class = 'card p-3 shadow-sm';
        $card->style = 'margin-top:16px;';

        if ($metaMensal <= 0) {
            $card->add('<h5 style="margin-bottom:6px;">Meta de teto mensal</h5>');
            $card->add('<div style="color:#777;">Nenhuma meta definida. Clique em <b>Definir meta</b> no topo para estabelecer quanto, no máximo, você aceita comprometer por mês com parcelas.</div>');
            return $card;
        }

        $pct    = (int) round($compromissoEsteMes / $metaMensal * 100);
        $largura = min(100, $pct);
        $cor    = $compromissoEsteMes > $metaMensal ? '#c62828' : ($pct >= 80 ? '#ef6c00' : '#2e7d32');
        $status = $compromissoEsteMes > $metaMensal
            ? 'Estourou a meta deste mês em ' . self::brl($compromissoEsteMes - $metaMensal)
            : 'Dentro da meta — folga de ' . self::brl($metaMensal - $compromissoEsteMes);

        $html  = '<h5 style="margin-bottom:6px;">Meta de teto mensal: ' . self::brl($metaMensal) . '</h5>';
        $html .= "<div style='font-size:0.9rem;color:#555;margin-bottom:6px;'>Este mês: <b>" . self::brl($compromissoEsteMes) . "</b> ({$pct}% da meta)</div>";
        $html .= "<div style='background:#eee;border-radius:8px;height:16px;width:100%;overflow:hidden;'>
                    <div style='width:{$largura}%;background:{$cor};height:16px;'></div>
                  </div>";
        $html .= "<div style='font-size:0.85rem;color:{$cor};font-weight:600;margin-top:6px;'>{$status}</div>";

        // Meses à frente que estouram a meta
        $estouros = [];
        foreach ($mesesFrente as $ym => $val) {
            if ($val > $metaMensal) {
                $estouros[] = $labelMes($ym) . ' (' . self::brl($val) . ')';
            }
        }
        if ($estouros) {
            $html .= "<div style='font-size:0.85rem;color:#c62828;margin-top:8px;'><i class='fa fa-triangle-exclamation'></i> Meses acima da meta: " . implode(', ', $estouros) . '</div>';
        }

        $card->add($html);
        return $card;
    }

    private static function tabelaCompras(array $grupos): TElement
    {
        // ordena por total desc
        uasort($grupos, fn($a, $b) => $b['total'] <=> $a['total']);

        $grid = new BootstrapDatagridWrapper(new TDataGrid);
        $grid->width = '100%';

        $c_desc  = new TDataGridColumn('descricao', 'Compra', 'left');
        $c_cat   = new TDataGridColumn('categoria', 'Categoria', 'center');
        $c_total = new TDataGridColumn('total', 'Total', 'center');
        $c_parc  = new TDataGridColumn('parcelasTxt', 'Parcelas', 'center');
        $c_vparc = new TDataGridColumn('valorParc', 'Valor da parcela', 'center');
        $c_per   = new TDataGridColumn('periodo', 'Período', 'center');

        foreach (['Compra'=>$c_desc,'Categoria'=>$c_cat,'Total'=>$c_total,'Parcelas'=>$c_parc,'Valor da parcela'=>$c_vparc,'Período'=>$c_per] as $lbl=>$col) {
            $col->setDataProperty('data-label', $lbl);
        }

        $c_cat->setTransformer(function($v, $o) {
            $nome = htmlspecialchars($v, ENT_QUOTES);
            return "<span style='background-color:{$o->cor}; color:#fff; padding:3px 10px; border-radius:12px; font-size:0.85em; font-weight:600;'>{$nome}</span>";
        });
        $c_total->setTransformer(fn($v) => "<span style='color:#6a1b9a;font-weight:600;'>" . self::brl($v) . "</span>");
        $c_vparc->setTransformer(fn($v) => self::brl($v));

        $grid->addColumn($c_desc);
        $grid->addColumn($c_cat);
        $grid->addColumn($c_total);
        $grid->addColumn($c_parc);
        $grid->addColumn($c_vparc);
        $grid->addColumn($c_per);
        $grid->createModel();

        foreach ($grupos as $g) {
            $item = new stdClass;
            $item->descricao   = $g['descricao'];
            $item->categoria   = $g['categoria'];
            $item->cor         = $g['cor'];
            $item->total       = $g['total'];
            $item->parcelasTxt = $g['pagas'] . '/' . $g['parcelas'] . ' pagas';
            $item->valorParc   = $g['valorParc'];
            $item->periodo     = TDate::date2br($g['primeira']) . ' → ' . TDate::date2br($g['ultima']);
            $grid->addItem($item);
        }

        $card = new TElement('div');
        $card->class = 'card p-3 shadow-sm';
        $card->style = 'margin-top:16px; overflow-x:auto;';
        $card->add('<h5 style="margin-bottom:10px;">Compras parceladas</h5>');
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
}
