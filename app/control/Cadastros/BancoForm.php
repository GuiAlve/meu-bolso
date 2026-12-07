<?php

use Adianti\Validator\TRequiredValidator;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\TForm;
use Adianti\Wrapper\BootstrapFormBuilder;
use Adianti\Widget\Form\TLabel;
use Adianti\Widget\Form\TButton;
use Adianti\Widget\Form\TCombo;
use Adianti\Widget\Form\TDate;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TUniqueSearch;
use Adianti\Widget\Wrapper\TDBEntry;
use Adianti\Widget\Wrapper\TDBUniqueSearch;

class BancoForm extends TPage
{
    private $form;

    use Adianti\Base\AdiantiStandardFormTrait;

    public function __construct()
    {
        parent::__construct();
        $this->setDatabase('bolso');
        $this->setActiveRecord('Banco');

        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('banco_form');
        $this->form->setFormTitle('Cadastro de Banco');
        $this->form->setProperty('style', 'margin:0;border:0');
        $this->form->addHeaderActionLink('Fechar', new TAction([$this, 'onClose']), 'fa:times red');
        $this->form->setClientValidation(true);

        // Campos
        $id             = new TEntry('id');
        $nome           = new TEntry('nome');
        $agencia        = new TEntry('agencia');
        $conta          = new TEntry('conta');
        $saldo_inicial  = new TEntry('saldo_inicial');
        $saldo_inicial_data = new TDate('saldo_inicial_data');
        $dia_fechamento = new TCombo('dia_fechamento');
        $dia_vencimento = new TCombo('dia_vencimento');
        $rende             = new TCombo('rende');
        $cdi_percentual    = new TEntry('cdi_percentual');
        $regime_tributario = new TCombo('regime_tributario');
        $rendimento_data_aplicacao = new TDate('rendimento_data_aplicacao');

        // Dias do mês (1..31) para fechamento/vencimento do cartão
        $dias = [];
        for ($d = 1; $d <= 31; $d++) {
            $dias[(string) $d] = (string) $d;
        }
        $dia_fechamento->addItems($dias);
        $dia_vencimento->addItems($dias);
        $dia_fechamento->setDefaultOption(true);
        $dia_vencimento->setDefaultOption(true);

        $rende->addItems(['0' => 'Não', '1' => 'Sim']);
        $rende->setValue('0');
        $regime_tributario->addItems(['tributavel' => 'Tributável (renda fixa)', 'isento' => 'Isento (poupança/LCI/LCA)']);
        $regime_tributario->setValue('tributavel');

        $cdi_percentual->setProperty('inputmode', 'decimal');
        $cdi_percentual->setProperty('autocomplete', 'off');
        $cdi_percentual->setProperty('placeholder', 'ex.: 120');

        $rendimento_data_aplicacao->setMask('dd/mm/yyyy');
        $rendimento_data_aplicacao->setDatabaseMask('yyyy-mm-dd');

        $id->setEditable(false);
        $nome->addValidation('Nome', new TRequiredValidator);
        $nome->setId('nome');
        $agencia->setId('agencia');
        $conta->setId('conta');

        $saldo_inicial->setNumericMask(2, ',', '.', false);
        $saldo_inicial->setProperty('inputmode', 'decimal');
        $saldo_inicial->setProperty('autocomplete', 'off');

        $saldo_inicial_data->setMask('dd/mm/yyyy');
        $saldo_inicial_data->setDatabaseMask('yyyy-mm-dd');

        // Tamanhos
        $id->setSize('30%');
        $nome->setSize('100%');
        $agencia->setSize('50%');
        $conta->setSize('50%');
        $saldo_inicial->setSize('100%');
        $saldo_inicial_data->setSize('100%');
        $dia_fechamento->setSize('100%');
        $dia_vencimento->setSize('100%');
        $rende->setSize('100%');
        $cdi_percentual->setSize('100%');
        $regime_tributario->setSize('100%');
        $rendimento_data_aplicacao->setSize('100%');

        // Layout
        $this->form->addFields([new TLabel('ID')], [$id]);
        $this->form->addFields([new TLabel('<b>Nome*</b>')], [$nome]);
        $this->form->addFields([new TLabel('Agência')], [$agencia]);
        $this->form->addFields([new TLabel('Conta')], [$conta]);
        $this->form->addFields([new TLabel('Saldo inicial (R$)')], [$saldo_inicial], [new TLabel('Nesta data')], [$saldo_inicial_data]);
        $this->form->addContent(['<div style="font-size:0.8rem;color:#777;margin:-6px 0 8px 0;">Quanto esta conta tinha na data informada. O sistema conta só os lançamentos depois dessa data. Deixe a data em branco para considerar todo o histórico.</div>']);
        $this->form->addFields([new TLabel('Cartão: fechamento')], [$dia_fechamento], [new TLabel('Cartão: vencimento')], [$dia_vencimento]);
        $this->form->addContent(['<div style="font-size:0.8rem;color:#777;margin:-6px 0 8px 0;">Dias do mês do cartão de crédito. Deixe em branco se esta conta não tem cartão.</div>']);

        $this->form->addContent(['<hr style="margin:10px 0;"><b>Rendimento</b>']);
        $this->form->addFields([new TLabel('Rende?')], [$rende], [new TLabel('% do CDI')], [$cdi_percentual]);
        $this->form->addFields([new TLabel('Regime')], [$regime_tributario], [new TLabel('Aplicado desde')], [$rendimento_data_aplicacao]);
        $this->form->addContent(['<div style="font-size:0.8rem;color:#777;margin:-6px 0 8px 0;">Para contas que rendem (ex.: 120% do CDI). A data de aplicação define a alíquota de IR e a partir de quando o rendimento é creditado. IR é estimado (retido só no resgate); contas isentas não têm IR.</div>']);

        parent::add($this->form);
    }

    public function onSave($param)
    {
        try {
            TTransaction::open('bolso');

            $this->form->validate();
            $data = $this->form->getData();

            $banco = new Banco();
            $banco->fromArray((array) $data);

            // Saldo em reais (mascarado) -> centavos
            $banco->saldo_inicial = Dinheiro::somenteNumeros((string) $data->saldo_inicial);

            // Data de referência: vazia vira NULL
            $banco->saldo_inicial_data = !empty($data->saldo_inicial_data) ? $data->saldo_inicial_data : null;

            // Dias do cartão: vazio vira NULL
            $banco->dia_fechamento = $data->dia_fechamento !== '' ? $data->dia_fechamento : null;
            $banco->dia_vencimento = $data->dia_vencimento !== '' ? $data->dia_vencimento : null;

            // Rendimento
            $banco->rende = !empty($data->rende) ? 1 : 0;
            $banco->cdi_percentual = $data->cdi_percentual !== '' && $data->cdi_percentual !== null
                ? (float) str_replace(',', '.', (string) $data->cdi_percentual)
                : null;
            $banco->regime_tributario = !empty($data->regime_tributario) ? $data->regime_tributario : 'tributavel';
            $banco->rendimento_data_aplicacao = !empty($data->rendimento_data_aplicacao) ? $data->rendimento_data_aplicacao : null;

            $banco->store();

            TTransaction::close();

            BancoForm::onClose();

            $pos_action = new TAction(['BancoLista', 'onReload']);

            TScript::create('Template.closeRightPanel()');

            new TMessage('info', 'Banco salvo com sucesso!', $pos_action);

        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onEdit($param)
    {
        try {
            TTransaction::open('bolso');

            $data = new Banco($param['id']);

            $this->form->setFormTitle("Banco - " . $data->nome);

            // Centavos -> reais (mascarado) para exibição
            $data->saldo_inicial = Dinheiro::formatoSimples($data->saldo_inicial);

            // Data de referência: db (yyyy-mm-dd) -> br (dd/mm/yyyy)
            if (!empty($data->saldo_inicial_data)) {
                $data->saldo_inicial_data = TDate::date2br($data->saldo_inicial_data);
            }
            if (!empty($data->rendimento_data_aplicacao)) {
                $data->rendimento_data_aplicacao = TDate::date2br($data->rendimento_data_aplicacao);
            }
            if ($data->cdi_percentual !== null && $data->cdi_percentual !== '') {
                $data->cdi_percentual = str_replace('.', ',', (string) (float) $data->cdi_percentual);
            }

            TForm::sendData('banco_form', $data, '', false);

            $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'fa:save green');

            TTransaction::close();
        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }
    
    public static function onClose()
    {
        TScript::create('Template.closeRightPanel()');
    }

    public function onNovo()
    {
        $this->form->clear();
        $this->form->addAction('Salvar', new TAction([$this, 'onSave']), 'fa:save green');
    }
}
    