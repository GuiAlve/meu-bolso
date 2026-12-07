<?php

use Adianti\Control\TPage;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Registry\TSession;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Wrapper\TDBCombo;

class ReceitaRecorrenteForm extends TPage
{
    private $form;

    use Adianti\Base\AdiantiStandardFormTrait;

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase('bolso');
        $this->setActiveRecord('ReceitaRecorrente');

        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_receita_recorrente');

        // Campos
        $id        = new THidden('id');
        $valor     = new TEntry('valor');
        $descricao = new TEntry('descricao');
        $criteria  = new TCriteria();
        $criteria->add(new TFilter('usuario_id', '=', TSession::getValue('userid')));
        $categoria = new TDBCombo('categoria_id', 'bolso', 'CategoriaReceita', 'id', 'nome', '', $criteria);
        $data_hora = new TDate('data_hora');
        $criteria->add(new TFilter('ativo', '=', '1'));
        $banco     = new TDBCombo('banco_id', 'bolso', 'Banco', 'id', 'nome', '', $criteria);

        $valor->setNumericMask(2, ',', '.', false);
        $valor->setSize('100%');
        $valor->setProperty('autocomplete', 'off');
        $valor->setProperty('inputmode', 'decimal');

        $descricao->setSize('100%');
        $descricao->setProperty('autocomplete', 'off');

        $categoria->setSize('100%');
        $banco->setSize('100%');

        $data_hora->setSize('100%');
        $data_hora->setMask('dd/mm/yyyy');
        $data_hora->setDatabaseMask('yyyy/mm/dd');

        $this->form->addFields([$id]);
        $this->form->addFields([new TLabel('Valor (R$)', '#000', '14px', ''), $valor], [new TLabel('Categoria'), $categoria]);
        $this->form->addFields([new TLabel('Descrição'), $descricao]);
        $this->form->addFields([new TLabel('Banco'), $banco]);
        $this->form->addFields([new TLabel('Dia de lançamento'), $data_hora]);
        $this->form->addContent(['<div style="font-size:0.8rem;color:#777;margin:-6px 0 8px 0;">O dia desta data define quando a receita cai todo mês (ex.: salário no dia 5).</div>']);

        $this->form->addHeaderActionLink('Fechar', new TAction([$this, 'onClose']), 'fa:times red');

        $btn_save = $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'fa:save green');
        $btn_save->class = 'btn btn-sm btn-success';

        parent::add($this->form);
    }

    public function onEdit($param)
    {
        try {
            TTransaction::open($this->database);

            $receita = new ReceitaRecorrente($param['key']);

            $receita->valor = Dinheiro::formatoSimples($receita->valor);
            $receita->data_hora = TDate::date2br($receita->data_hora);

            TForm::sendData('form_receita_recorrente', $receita, '', false);
            TTransaction::close();

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onNovo($param)
    {

    }

    public function onSave($param)
    {
        try {
            TTransaction::open($this->database);

            $data = $this->form->getData();
            $this->form->validate();

            if (empty($data->data_hora)) {
                $data->data_hora = date('Y-m-d H:i:s');
            }

            $receita = new ReceitaRecorrente();
            $receita->fromArray((array) $data);

            $receita->valor = Dinheiro::somenteNumeros($receita->valor);
            $receita->store();

            TTransaction::close();

            $pos_action = new TAction(['ReceitasRecorrentesLista', 'onReload']);
            new TMessage('info', 'Registro salvo com sucesso', $pos_action);
            TScript::create('Template.closeWindow()');

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public static function onClose($param)
    {
        TScript::create("Template.closeRightPanel()");
    }
}
