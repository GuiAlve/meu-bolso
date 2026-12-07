<?php

use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Wrapper\TDBCombo;

class AporteLista extends TPage
{
    use Adianti\Base\AdiantiStandardListTrait;

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase('bolso');
        $this->setActiveRecord('Aporte');
        $criteria = new TCriteria();
        $criteria->add(new TFilter('usuario_id', '=', TSession::getValue('userid')));
        $this->setCriteria($criteria);

        $this->setDefaultOrder('data_ref', 'desc');
        $this->setLimit(100);

        $this->addFilterField('descricao', 'like', 'descricao');
        $this->addFilterField('banco_id', '=', 'banco_id');
        $this->addFilterField('valor', '=', 'valor',
            function($valor) {
                return (int) preg_replace("/[^0-9]/", "", $valor);
            }
        );

        $this->setOrderCommand('banco->nome', '(SELECT nome FROM banco WHERE banco_id = banco.id)');

        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->width = '100%';

        $col_valor     = new TDataGridColumn('valor', 'Valor (R$)', 'center');
        $col_data      = new TDataGridColumn('data_ref', 'Aplicado em', 'center', '15%');
        $col_conta     = new TDataGridColumn('banco->nome', 'Conta', 'center');
        $col_descricao = new TDataGridColumn('descricao', 'Descrição', 'center');

        $col_valor->setDataProperty('data-label', 'Valor');
        $col_data->setDataProperty('data-label', 'Aplicado em');
        $col_conta->setDataProperty('data-label', 'Conta');
        $col_descricao->setDataProperty('data-label', 'Descrição');

        $col_valor->setAction(new TAction([$this, 'onReload']), ['order' => 'valor']);
        $col_data->setAction(new TAction([$this, 'onReload']), ['order' => 'data_ref']);

        $col_valor->setTransformer(function($valor) {
            return "<span style='color:#2e7d32;'>R$ " . number_format($valor / 100, 2, ',', '.') . "</span>";
        });
        $col_data->setTransformer(function($value) {
            return TDate::date2br($value);
        });

        $col_valor->setTotalFunction(function($values) {
            return array_sum((array) $values);
        });

        $action1 = new TDataGridAction(['AporteForm', 'onEdit'], ['key' => '{id}']);
        $this->datagrid->addAction($action1, 'Editar', 'far:edit blue');

        $action2 = new TDataGridAction([$this, 'onDelete'], ['key' => '{id}']);
        $this->datagrid->addAction($action2, 'Excluir', 'far:trash-alt red');

        $this->datagrid->addColumn($col_valor);
        $this->datagrid->addColumn($col_data);
        $this->datagrid->addColumn($col_conta);
        $this->datagrid->addColumn($col_descricao);

        $this->datagrid->createModel();

        // Filtros inline
        $this->form = new TForm;
        $this->form->setProperty('onkeydown', 'if(event.keyCode == 13) { event.preventDefault(); return false; }');
        $this->form->add($this->datagrid);

        $valor     = new TEntry('valor');
        $descricao = new TEntry('descricao');
        $banco     = new TDBCombo('banco_id', 'bolso', 'Banco', 'id', 'nome');

        $valor->setNumericMask(2, ',', '.', true);
        $banco->setDefaultOption(true);

        foreach ([$valor, $descricao, $banco] as $f) {
            $f->tabindex = -1;
        }
        $valor->exitOnEnter();
        $descricao->exitOnEnter();
        $valor->setExitAction(new TAction([$this, 'onSearch'], ['static' => '1']));
        $descricao->setExitAction(new TAction([$this, 'onSearch'], ['static' => '1']));
        $banco->setChangeAction(new TAction([$this, 'onSearch'], ['static' => '1']));

        $tr = new TElement('tr');
        $this->datagrid->prependRow($tr);
        $tr->add(TElement::tag('td', ''));            // editar
        $tr->add(TElement::tag('td', ''));            // excluir
        $tr->add(TElement::tag('td', $valor));
        $tr->add(TElement::tag('td', ''));            // data (sem filtro)
        $tr->add(TElement::tag('td', $banco));
        $tr->add(TElement::tag('td', $descricao));

        $this->form->addField($valor);
        $this->form->addField($descricao);
        $this->form->addField($banco);
        $this->form->setData(TSession::getValue(__CLASS__ . '_filter_data'));

        $vbox = new TVBox();
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $panel = new TPanelGroup('<i class="fa-solid fa-sack-dollar fa-2x" style="margin-right:8px;"></i><b style="font-size:24px;">Aportes</b>');
        $vbox->add($panel);
        $panel->add($this->form);
        $panel->getBody()->style = "overflow-x:auto;";

        $panel->addHeaderActionLink('<b>Novo</b>', new TAction(['AporteForm', 'onNovo'], ['register_state' => 'false']), 'fa:plus green');

        parent::add($panel);
    }

    public static function onDelete($param)
    {
        $action = new TAction([__CLASS__, 'deleteUnica']);
        $action->setParameters(['key' => $param['key']]);
        new TQuestion('Tem certeza que deseja excluir este aporte?', $action);
    }

    public static function deleteUnica($param)
    {
        try {
            TTransaction::open('bolso');
            $aporte = new Aporte($param['key']);
            $aporte->delete();
            TTransaction::close();

            new TMessage('info', 'Aporte excluído com sucesso');
            TApplication::loadPage(__CLASS__, 'onReload');
        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }
}
