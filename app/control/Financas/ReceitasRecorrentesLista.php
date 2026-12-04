<?php

use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Wrapper\TDBCombo;

class ReceitasRecorrentesLista extends TPage
{
    use Adianti\Base\AdiantiStandardListTrait;

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase('bolso');
        $this->setActiveRecord('ReceitaRecorrente');
        $criteria = new TCriteria();
        $criteria->add(new TFilter('usuario_id', '=', TSession::getValue('userid')));
        $this->setCriteria($criteria);

        $this->setDefaultOrder('created_at', 'desc');
        $this->setLimit(100);

        $this->addFilterField('descricao', 'like', 'descricao');
        $this->addFilterField('(SELECT nome FROM banco WHERE id = banco_id)', 'like', 'banco');
        $this->addFilterField('valor', '=', 'valor',
            function($valor) {
                $valor = preg_replace("/[^0-9]/", "", $valor);
                return (int) $valor;
            }
        );

        $this->setOrderCommand('banco->nome', '(SELECT nome FROM banco WHERE banco_id = banco.id)');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->width = '100%';

        $col_valor     = new TDataGridColumn('valor', 'Valor (R$)', 'center');
        $col_categoria = new TDataGridColumn('categoria_id', 'Categoria', 'center');
        $col_data      = new TDataGridColumn('data_hora', 'Dia', 'center', '10%');
        $col_descricao = new TDataGridColumn('descricao', 'Descrição', 'center');
        $col_conta     = new TDataGridColumn('banco->nome', 'Conta', 'center');

        $col_valor->setDataProperty('data-label', 'Valor');
        $col_categoria->setDataProperty('data-label', 'Categoria');
        $col_descricao->setDataProperty('data-label', 'Descrição');
        $col_conta->setDataProperty('data-label', 'Conta');
        $col_data->setDataProperty('data-label', 'Dia');

        $col_valor->setAction(new TAction([$this, 'onReload']), ['order' => 'valor']);
        $col_descricao->setAction(new TAction([$this, 'onReload']), ['order' => 'descricao']);
        $col_data->setAction(new TAction([$this, 'onReload']), ['order' => 'data_hora']);

        // Valor em verde (receita)
        $col_valor->setTransformer(function($valor) {
            $formatado = 'R$ ' . number_format($valor / 100, 2, ',', '.');
            return "<span style='color:#2e7d32;'>$formatado</span>";
        });

        // Mostra só o dia do mês (recorrência mensal)
        $col_data->setTransformer(function($value) {
            return 'Dia ' . date('d', strtotime($value));
        });

        $col_categoria->setTransformer(function($value) {
            if (!$value) {
                return '';
            }

            $categoria = new CategoriaReceita($value);
            $bgcolor = $categoria->cor ?? '#999999';

            $categoriaNome = htmlspecialchars((string) $categoria->nome, ENT_QUOTES);
            return "<span style='
                background-color: {$bgcolor};
                color: #fff;
                padding: 4px 10px;
                border-radius: 12px;
                font-size: 0.9em;
                font-weight: 600;
                display: inline-block;
                min-width: 80px;
                text-align: center;
            '>{$categoriaNome}</span>";
        });

        $col_valor->setTotalFunction(function($values) {
            return array_sum((array) $values);
        });

        $action1 = new TDataGridAction(['ReceitaRecorrenteForm', 'onEdit'], ['key' => '{id}']);
        $this->datagrid->addAction($action1, 'Editar', 'far:edit blue');

        $action2 = new TDataGridAction([$this, 'onDelete'], ['key' => '{id}']);
        $this->datagrid->addAction($action2, 'Excluir', 'far:trash-alt red');

        $this->datagrid->addColumn($col_valor);
        $this->datagrid->addColumn($col_categoria);
        $this->datagrid->addColumn($col_descricao);
        $this->datagrid->addColumn($col_conta);
        $this->datagrid->addColumn($col_data);

        $this->datagrid->createModel();

        $this->form = new TForm;
        $this->form->setProperty('onkeydown', 'if(event.keyCode == 13) { event.preventDefault(); return false; }');
        $this->form->add($this->datagrid);

        $valor     = new TEntry('valor');
        $banco     = new TEntry('banco');
        $descricao = new TEntry('descricao');

        $valor->setNumericMask(2, ',', '.', true);

        $valor->tabindex     = -1;
        $banco->tabindex     = -1;
        $descricao->tabindex = -1;

        $valor->exitOnEnter();
        $banco->exitOnEnter();
        $descricao->exitOnEnter();

        $valor->setExitAction(new TAction([$this, 'onSearch'], ['static' => '1']));
        $banco->setExitAction(new TAction([$this, 'onSearch'], ['static' => '1']));
        $descricao->setExitAction(new TAction([$this, 'onSearch'], ['static' => '1']));

        $tr = new TElement('tr');
        $this->datagrid->prependRow($tr);

        $tr->add(TElement::tag('td', ''));          // ação editar
        $tr->add(TElement::tag('td', ''));          // ação excluir
        $tr->add(TElement::tag('td', $valor));
        $tr->add(TElement::tag('td', ''));          // categoria (sem filtro)
        $tr->add(TElement::tag('td', $descricao));
        $tr->add(TElement::tag('td', $banco));
        $tr->add(TElement::tag('td', ''));          // dia (sem filtro)

        $this->form->addField($valor);
        $this->form->addField($descricao);
        $this->form->addField($banco);

        $this->form->setData(TSession::getValue(__CLASS__ . '_filter_data'));

        $vbox = new TVBox();
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $panel = new TPanelGroup('<i class="fa-solid fa-rotate-right fa-2x" style="margin-right: 8px;"></i><b style="font-size: 24px;">Receitas recorrentes</b>');

        $vbox->add($panel);
        $panel->add($this->form);
        $panel->getBody()->style = "overflow-x:auto;";

        $panel->addHeaderActionLink('<b>Novo</b>', new TAction(['ReceitaRecorrenteForm', 'onNovo'], ['register_state' => 'false']), 'fa:plus green');

        parent::add($panel);
    }

    public static function onDelete($param)
    {
        $action = new TAction([__CLASS__, 'deleteUnica']);
        $action->setParameters(['key' => $param['key']]);

        new TQuestion('Você tem certeza que deseja excluir esta receita recorrente?', $action);
    }

    public static function deleteUnica($param)
    {
        try {
            TTransaction::open('bolso');

            $receita = new ReceitaRecorrente($param['key']);
            $receita->delete();

            TTransaction::close();

            new TMessage('info', 'Receita recorrente excluída com sucesso');
            TApplication::loadPage(__CLASS__, 'onReload');

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }
}
