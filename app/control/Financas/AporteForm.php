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

class AporteForm extends TPage
{
    private $form;

    use Adianti\Base\AdiantiStandardFormTrait;

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase('bolso');
        $this->setActiveRecord('Aporte');

        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_aporte');

        $id        = new THidden('id');
        $valor     = new TEntry('valor');
        $data_ref  = new TDate('data_ref');
        $descricao = new TEntry('descricao');

        // Só contas que rendem
        $criteria = new TCriteria();
        $criteria->add(new TFilter('usuario_id', '=', TSession::getValue('userid')));
        $criteria->add(new TFilter('ativo', '=', '1'));
        $criteria->add(new TFilter('rende', '=', '1'));
        $banco = new TDBCombo('banco_id', 'bolso', 'Banco', 'id', 'nome', '', $criteria);

        $valor->setNumericMask(2, ',', '.', false);
        $valor->setSize('100%');
        $valor->setProperty('inputmode', 'decimal');
        $valor->setProperty('autocomplete', 'off');

        $banco->setSize('100%');

        $data_ref->setSize('100%');
        $data_ref->setMask('dd/mm/yyyy');
        $data_ref->setDatabaseMask('yyyy/mm/dd');

        $descricao->setSize('100%');
        $descricao->setProperty('autocomplete', 'off');

        $this->form->addFields([$id]);
        $this->form->addFields([new TLabel('Conta')], [$banco]);
        $this->form->addFields([new TLabel('Valor aplicado (R$)')], [$valor], [new TLabel('Data da aplicação')], [$data_ref]);
        $this->form->addFields([new TLabel('Descrição')], [$descricao]);

        $this->form->addHeaderActionLink('Fechar', new TAction([$this, 'onClose']), 'fa:times red');

        $btn_save = $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'fa:save green');
        $btn_save->class = 'btn btn-sm btn-success';

        parent::add($this->form);
    }

    public function onEdit($param)
    {
        try {
            TTransaction::open($this->database);

            if (!empty($param['key'])) {
                $aporte = new Aporte($param['key']);
                $aporte->valor    = Dinheiro::formatoSimples($aporte->valor);
                $aporte->data_ref = TDate::date2br($aporte->data_ref);
                TForm::sendData('form_aporte', $aporte, '', false);
            } elseif (!empty($param['banco_id'])) {
                // Novo aporte já com a conta escolhida (vindo da tela de Contas)
                $obj = new stdClass;
                $obj->banco_id = $param['banco_id'];
                TForm::sendData('form_aporte', $obj, '', false);
            }

            TTransaction::close();
        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onNovo($param)
    {
        if (!empty($param['banco_id'])) {
            $obj = new stdClass;
            $obj->banco_id = $param['banco_id'];
            TForm::sendData('form_aporte', $obj, '', false);
        }
    }

    public function onSave($param)
    {
        try {
            TTransaction::open($this->database);

            $data = $this->form->getData();
            $this->form->validate();

            if (empty($data->data_ref)) {
                $data->data_ref = date('Y-m-d');
            }

            $aporte = new Aporte();
            $aporte->fromArray((array) $data);
            $aporte->valor = Dinheiro::somenteNumeros($aporte->valor);
            $aporte->store();

            TTransaction::close();

            $pos_action = new TAction(['AporteLista', 'onReload']);
            new TMessage('info', 'Aporte salvo com sucesso', $pos_action);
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
