<?php

use Adianti\Widget\Form\TDate;
use Adianti\Widget\Wrapper\TDBCombo;
use Adianti\Widget\Wrapper\TDBSelect;

class DespesasLista extends TPage
{
    use Adianti\Base\AdiantiStandardListTrait;

    public function __construct()
    {
        parent::__construct();

        DespesaRecorrenteService::gerarDespesas();

        $this->setDatabase('bolso');
        $this->setActiveRecord('Despesa');
        $criteria = new TCriteria();
        $criteria->add( new TFilter( 'usuario_id', '=', TSession::getValue('userid')));
        $this->setCriteria($criteria);

        $this->setDefaultOrder('created_at', 'desc');
        $this->setLimit(100);

        $this->addFilterField('descricao', 'like', 'descricao');
        $this->addFilterField('(SELECT nome FROM banco WHERE id = banco_id)', 'like', 'banco');
        $this->addFilterField('MONTH(data_hora)', '=', 'filtro_mes');
        $this->addFilterField('YEAR(data_hora)', '=', 'filtro_ano');
        $this->addFilterField('data_hora', 'like', 'data');
        $this->addFilterField('(SELECT id FROM categoria WHERE id = categoria_id)', '=', 'categoria');
        $this->addFilterField('valor', '=', 'valor',
            function($valor) {
                $valor = preg_replace("/[^0-9]/", "", $valor);
                return (int) $valor;
            }
        );

        $filtros = TSession::getValue(__CLASS__.'_filter_data');
        if (empty($filtros->filtro_mes) AND empty($filtros->filtro_ano)) {

            $inicio = date('Y-m-01') . ' 00:00:00';
            $fim    = date('Y-m-t') . ' 23:59:59';

            $criteria->add(new TFilter('data_hora', '>=', $inicio));
            $criteria->add(new TFilter('data_hora', '<=', $fim));

            $this->setCriteria($criteria);
        }

        $this->setOrderCommand('banco->nome', '(SELECT nome FROM banco WHERE banco_id = banco.id)');
        $this->setOrderCommand('categoria->nome', '(SELECT nome FROM categoria WHERE categoria_id = categoria.id)');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->width  = '100%';

        $col_id        = new TDataGridColumn('id', 'ID', 'right', '0px');
        $col_valor     = new TDataGridColumn('valor', 'Valor (R$)', 'center');
        $col_categoria = new TDataGridColumn('categoria_id', 'Categoria', 'center');
        $col_data      = new TDataGridColumn('data_hora', 'Data', 'center', '10%');
        $col_descricao = new TDataGridColumn('descricao', 'Descrição', 'center');
        $col_conta     = new TDataGridColumn('banco->nome', 'Conta', 'center');

        // Rótulos usados nas visualizações alternativas (CSS content: attr(data-label))
        $col_valor->setDataProperty('data-label', 'Valor');
        $col_categoria->setDataProperty('data-label', 'Categoria');
        $col_descricao->setDataProperty('data-label', 'Descrição');
        $col_conta->setDataProperty('data-label', 'Conta');
        $col_data->setDataProperty('data-label', 'Data');

        $col_valor->setAction(new TAction([$this, 'onReload']), ['order' => 'valor']);
        $col_categoria->setAction(new TAction([$this, 'onReload']), ['order' => 'categoria->nome']);
        $col_data->setAction(new TAction([$this, 'onReload']), ['order' => 'data_hora']);
        $col_descricao->setAction(new TAction([$this, 'onReload']), ['order' => 'descricao']);
        $col_conta->setAction(new TAction([$this, 'onReload']), ['order' => 'banco->nome']);

        // Valor em verde
        $col_valor->setTransformer(function($valor, $object) {
            $parcela = $object ? ($object->parcela ?? '') : '';
            $formatado = 'R$ ' . number_format($valor / 100, 2, ',', '.');
            return "<span style='color:rgb(240, 49, 49)'>$formatado</span>" . "<span style='color:rgba(177, 177, 177, 1);'> $parcela";
        });

        $col_data->setTransformer(function($value){
            $dt = TDate::date2br($value);
            return $dt;
        });

        // Marca lançamentos automáticos (recorrentes) e despesas no crédito
        $col_descricao->setTransformer(function($value, $object) {
            $descricao = htmlspecialchars((string) $value, ENT_QUOTES);

            $badges = '';

            if ($object && !empty($object->recorrente_id)) {
                $badges .= "<span title='Lançamento automático (despesa recorrente)' style='
                    margin-left: 6px;
                    background-color: #6f42c1;
                    color: #fff;
                    padding: 2px 8px;
                    border-radius: 12px;
                    font-size: 0.75em;
                    font-weight: 600;
                    display: inline-block;
                    vertical-align: middle;
                '><i class='fas fa-sync-alt' style='margin-right: 4px;'></i>Automático</span>";
            }

            if ($object && ($object->forma_pagamento ?? 'debito') === 'credito') {
                $badges .= "<span title='Pago no crédito (debita no vencimento da fatura)' style='
                    margin-left: 6px;
                    background-color: #ef6c00;
                    color: #fff;
                    padding: 2px 8px;
                    border-radius: 12px;
                    font-size: 0.75em;
                    font-weight: 600;
                    display: inline-block;
                    vertical-align: middle;
                '><i class='far fa-credit-card' style='margin-right: 4px;'></i>Crédito</span>";
            }

            return $descricao . $badges;
        });

        $col_categoria->setTransformer(function($value) {
            if (!$value) {
                return '';
            }

            $categoria = new Categoria($value);

            $bgcolor = $categoria->cor ?? '#999999'; // cor padrão caso não tenha
            $color = '#fff'; // texto branco para contraste

            $categoriaNome = htmlspecialchars($categoria->nome, ENT_QUOTES);
            return "<span style='
                background-color: {$bgcolor};
                color: {$color};
                padding: 4px 10px;
                border-radius: 12px;
                font-size: 0.9em;
                font-weight: 600;
                display: inline-block;
                min-width: 80px;
                text-align: center;
            '>{$categoriaNome}</span>";
        });

        $col_valor->setTotalFunction( function($values) {
            return $soma = array_sum((array) $values);
        });

        $col_conta->setTotalFunction( function($value) {
            return $value;
        });

        $action1 = new TDataGridAction(['DespesaForm', 'onEdit'],   ['key' => '{id}'] );
        $this->datagrid->addAction($action1, 'Editar',   'far:edit blue');

        $action2 = new TDataGridAction([$this, 'onDelete'], ['key' => '{id}']);
        $this->datagrid->addAction($action2, 'Excluir', 'far:trash-alt red');

        $this->datagrid->addColumn($col_valor);
        $this->datagrid->addColumn($col_categoria);
        $this->datagrid->addColumn($col_descricao);
        $this->datagrid->addColumn($col_conta);
        $this->datagrid->addColumn($col_data);

        $this->datagrid->createModel();

        //fim da datagrid

        $this->form = new TForm('form_despesas_lista');
        $this->form->setProperty('onkeydown', 'if(event.keyCode == 13) { event.preventDefault(); return false; }');

        // ---------- Campos de filtro ----------
        $valor      = new TEntry('valor');
        $data       = new TDate('data');
        $banco      = new TEntry('banco');
        $categoria  = new TDBCombo('categoria', 'bolso', 'Categoria', 'id', 'nome');
        $descricao  = new TEntry('descricao');

        $filtro_mes = new TCombo('filtro_mes');
        $filtro_mes->addItems([
            '1'=>'Jan', '2'=>'Fev', '3'=>'Mar', '4'=>'Abr',
            '5'=>'Mai', '6'=>'Jun', '7'=>'Jul', '8'=>'Ago',
            '9'=>'Set','10'=>'Out','11'=>'Nov','12'=>'Dez'
        ]);

        $filtro_ano = new TCombo('filtro_ano');
        $anos = [];
        for ($i = date('Y')+3; $i >= date('Y')-5; $i--) {
            $anos[$i] = $i;
        }
        $filtro_ano->addItems($anos);

        $valor->setNumericMask(2, ',', '.', true);
        $data->setMask('dd/mm/yyyy');
        $data->setDatabaseMask('yyyy-mm-dd');

        foreach ([$valor, $data, $banco, $categoria, $descricao, $filtro_mes, $filtro_ano] as $campo) {
            $campo->setSize('100%');
        }

        // garante que o filtro_data exista na sessão
        $filtros = TSession::getValue(__CLASS__.'_filter_data');
        if (empty($filtros)) {
            $filtros = new stdClass;
            TSession::setValue(__CLASS__.'_filter_data', $filtros);
        }

        // ---------- Barra de ferramentas: Filtros + alternar visualização ----------
        $filterCount = (int) TSession::getValue(__CLASS__.'_filter_counter');

        $toolbar = new TElement('div');
        $toolbar->{'class'} = 'despesas-toolbar';

        $btnFiltros = new TElement('button');
        $btnFiltros->{'type'}    = 'button';
        $btnFiltros->{'class'}   = 'despesas-btn despesas-btn-filtros' . ($filterCount > 0 ? ' has-filters' : '');
        $btnFiltros->{'onclick'} = "document.getElementById('despesas-filtros-drawer').classList.add('open');";
        $btnFiltros->add(TElement::tag('i', '', ['class' => 'fas fa-filter']));
        $btnFiltros->add(TElement::tag('span', 'Filtros'));
        if ($filterCount > 0) {
            $btnFiltros->add(TElement::tag('span', $filterCount, ['class' => 'despesas-filtros-badge']));
        }

        // alternar Lista / Cards — preferência persistida em cookie e lida aqui no PHP
        $view = (isset($_COOKIE['despesas_view']) && $_COOKIE['despesas_view'] === 'cards') ? 'cards' : 'lista';

        $jsSetView = function($target) {
            return
                "var w=document.querySelector('.despesas-list');" .
                "w.classList.remove('view-lista','view-cards');" .
                "w.classList.add('view-{$target}');" .
                "document.cookie='despesas_view={$target};path=/;max-age=31536000';" .
                "this.parentNode.querySelectorAll('.despesas-viewbtn').forEach(function(b){b.classList.remove('active');});" .
                "this.classList.add('active');";
        };

        $viewToggle = new TElement('div');
        $viewToggle->{'class'} = 'despesas-viewtoggle';

        $btnLista = new TElement('button');
        $btnLista->{'type'}    = 'button';
        $btnLista->{'class'}   = 'despesas-viewbtn' . ($view === 'lista' ? ' active' : '');
        $btnLista->{'title'}   = 'Lista';
        $btnLista->{'onclick'} = $jsSetView('lista');
        $btnLista->add(TElement::tag('i', '', ['class' => 'fas fa-list']));

        $btnCards = new TElement('button');
        $btnCards->{'type'}    = 'button';
        $btnCards->{'class'}   = 'despesas-viewbtn' . ($view === 'cards' ? ' active' : '');
        $btnCards->{'title'}   = 'Cartões';
        $btnCards->{'onclick'} = $jsSetView('cards');
        $btnCards->add(TElement::tag('i', '', ['class' => 'fas fa-th-large']));

        $viewToggle->add($btnLista);
        $viewToggle->add($btnCards);

        $toolbar->add($btnFiltros);
        $toolbar->add($viewToggle);

        $this->form->add($toolbar);
        $this->form->add($this->datagrid);

        // ---------- Drawer de filtros ----------
        $drawer = new TElement('div');
        $drawer->{'id'}    = 'despesas-filtros-drawer';
        $drawer->{'class'} = 'despesas-filtros-drawer';

        $backdrop = new TElement('div');
        $backdrop->{'class'}   = 'despesas-filtros-backdrop';
        $backdrop->{'onclick'} = "document.getElementById('despesas-filtros-drawer').classList.remove('open');";

        $panelFiltros = new TElement('div');
        $panelFiltros->{'class'} = 'despesas-filtros-panel';

        $headerFiltros = new TElement('div');
        $headerFiltros->{'class'} = 'despesas-filtros-header';
        $headerFiltros->add(TElement::tag('span', 'Filtros'));

        $btnClose = new TElement('button');
        $btnClose->{'type'}    = 'button';
        $btnClose->{'class'}   = 'despesas-filtros-close';
        $btnClose->{'onclick'} = "document.getElementById('despesas-filtros-drawer').classList.remove('open');";
        $btnClose->add(TElement::tag('i', '', ['class' => 'fas fa-times']));
        $headerFiltros->add($btnClose);

        $bodyFiltros = new TElement('div');
        $bodyFiltros->{'class'} = 'despesas-filtros-body';

        $fieldRow = function($labelText, $widget) {
            $row = new TElement('div');
            $row->{'class'} = 'despesas-filtro-row';
            $lbl = new TElement('label');
            $lbl->add($labelText);
            $row->add($lbl);
            $row->add($widget);
            return $row;
        };

        $bodyFiltros->add($fieldRow('Descrição', $descricao));
        $bodyFiltros->add($fieldRow('Valor', $valor));
        $bodyFiltros->add($fieldRow('Categoria', $categoria));
        $bodyFiltros->add($fieldRow('Conta', $banco));
        $bodyFiltros->add($fieldRow('Data', $data));

        $rowPeriodo = new TElement('div');
        $rowPeriodo->{'class'} = 'despesas-filtro-row despesas-filtro-duo';
        $rowPeriodo->add($fieldRow('Mês', $filtro_mes));
        $rowPeriodo->add($fieldRow('Ano', $filtro_ano));
        $bodyFiltros->add($rowPeriodo);

        $footerFiltros = new TElement('div');
        $footerFiltros->{'class'} = 'despesas-filtros-footer';

        $btnLimpar = new TButton('limpar_filtros');
        $btnLimpar->setAction(new TAction([$this, 'onClear']), 'Limpar');
        $btnLimpar->setImage('fas:eraser');

        $btnAplicar = new TButton('aplicar_filtros');
        $btnAplicar->setAction(new TAction([$this, 'onSearch'], ['static' => '1']), 'Aplicar');
        $btnAplicar->setImage('fas:search');
        $btnAplicar->addStyleClass('btn-primary');

        $footerFiltros->add($btnLimpar);
        $footerFiltros->add($btnAplicar);

        $panelFiltros->add($headerFiltros);
        $panelFiltros->add($bodyFiltros);
        $panelFiltros->add($footerFiltros);

        $drawer->add($backdrop);
        $drawer->add($panelFiltros);

        $this->form->add($drawer);

        // registra os campos e botões no formulário
        $this->form->addField($valor);
        $this->form->addField($categoria);
        $this->form->addField($descricao);
        $this->form->addField($banco);
        $this->form->addField($data);
        $this->form->addField($filtro_mes);
        $this->form->addField($filtro_ano);
        $this->form->addField($btnLimpar);
        $this->form->addField($btnAplicar);

        $this->form->setData(TSession::getValue(__CLASS__.'_filter_data'));

        $panel = new TPanelGroup('<i class="fa-solid fa-minus fa-2x" style="margin-right: 8px;"></i><b style="font-size: 24px; ">Despesas</b>');
        $panel->add($this->form);
        $panel->getBody()->style = "overflow-x:auto;";

        $panel->addHeaderActionLink('<b>Novo</b>', new TAction(['DespesaForm', 'onNovo'], ['register_state' => 'false']), 'fa:plus green');

        // Wrapper que escopa as visualizações (lista / cartões). view-* define o modo atual.
        $wrapper = new TElement('div');
        $wrapper->{'class'} = 'despesas-list view-' . $view;
        $wrapper->add($panel);

        parent::add($wrapper);
    }

    public function onClear($param)
    {
        // limpa os filtros guardados na sessão
        TSession::setValue(__CLASS__.'_filter_data', null);
        TSession::setValue(__CLASS__.'_filter_counter', 0);
        TSession::setValue('Despesa_filter_data', null);
        TSession::setValue('Despesa_filter', null);

        // o trait guarda o filtro aplicado por nome E por índice numérico
        foreach (['descricao', 'banco', 'filtro_mes', 'filtro_ano', 'data', 'categoria', 'valor'] as $k) {
            TSession::setValue('Despesa_filter_'.$k, null);
            TSession::setValue('Despesa_'.$k, '');
        }
        for ($i = 0; $i < 20; $i++) {
            TSession::setValue('Despesa_filter_'.$i, null);
        }

        // recarrega limpo (volta ao padrão do mês atual)
        TApplication::loadPage(__CLASS__, 'onReload');
    }

public static function onDelete($param)
{
    TTransaction::open('bolso');
    $despesa = new Despesa($param['key']);
    TTransaction::close();

    if (!empty($despesa->parcelamento_registro)) {
        // Deletar todas as parcelas do mesmo grupo
        $action = new TAction([__CLASS__, 'deleteParcelamento']);
        $action->setParameters(['registro' => $despesa->parcelamento_registro]);

        new TQuestion('Essa despesa faz parte de um parcelamento. Deseja excluir TODAS as parcelas?', $action);
    } else {
        // Deletar apenas essa despesa
        $action = new TAction([__CLASS__, 'deleteUnica']);
        $action->setParameters(['key' => $despesa->id]);

        new TQuestion('Você tem certeza que deseja excluir esta despesa?', $action);
    }
}

    public static function deleteUnica($param)
    {
        try {
            TTransaction::open('bolso');

            $despesa = new Despesa($param['key']);
            $despesa->delete();

            TTransaction::close();

            new TMessage('info', 'Despesa excluída com sucesso');
            TApplication::loadPage(__CLASS__, 'onReload');

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public static function deleteParcelamento($param)
    {
        try {
            TTransaction::open('bolso');

            $registro = $param['registro'];
            $despesas = Despesa::where('parcelamento_registro', '=', $registro)->load();

            foreach ($despesas as $despesa) {
                $despesa->delete();
            }

            TTransaction::close();

            new TMessage('info', 'Todas as parcelas foram excluídas com sucesso');
            TApplication::loadPage(__CLASS__, 'onReload');

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }
}
