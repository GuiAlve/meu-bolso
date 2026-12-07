<?php

use Adianti\Control\TPage;
use Adianti\Registry\TSession;
use Adianti\Widget\Form\TEntry;
use Adianti\Widget\Form\THidden;
use Adianti\Widget\Form\TLabel;

/**
 * Define o teto mensal de parcelas (meta 'parcela_mes'): quanto, no máximo,
 * se aceita ter comprometido por mês somando todas as parcelas do mês.
 */
class MetaParcelaForm extends TPage
{
    private $form;

    use Adianti\Base\AdiantiStandardFormTrait;

    const CHAVE = 'parcela_mes';

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase('bolso');
        $this->setActiveRecord('Meta');

        parent::setTargetContainer('adianti_right_panel');

        $this->form = new BootstrapFormBuilder('form_meta_parcela');

        $valor = new TEntry('valor');
        $valor->setNumericMask(2, ',', '.', false);
        $valor->setSize('100%');
        $valor->setProperty('inputmode', 'decimal');
        $valor->setProperty('autocomplete', 'off');

        $this->form->addFields([new TLabel('Teto mensal de parcelas (R$)')], [$valor]);

        $dica = new TElement('div');
        $dica->style = 'font-size:0.8rem; color:#777; margin:6px 2px 0;';
        $dica->add('Soma de todas as parcelas que caem num mês não deveria passar deste valor. Deixe 0 para desativar.');
        $this->form->addContent([$dica]);

        $this->form->addHeaderActionLink('Fechar', new TAction([$this, 'onClose']), 'fa:times red');

        $btn_save = $this->form->addAction('Salvar meta', new TAction([$this, 'onSave']), 'fa:save green');
        $btn_save->class = 'btn btn-sm btn-success';

        parent::add($this->form);
    }

    public function onEdit($param)
    {
        try {
            TTransaction::open($this->database);

            $valorAtual = Meta::obterValor(TSession::getValue('userid'), self::CHAVE);

            $obj = new stdClass;
            $obj->valor = $valorAtual > 0 ? Dinheiro::formatoSimples($valorAtual) : '';
            TForm::sendData('form_meta_parcela', $obj, '', false);

            TTransaction::close();
        } catch (Exception $e) {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }
    }

    public function onNovo($param)
    {
        $this->onEdit($param);
    }

    public function onSave($param)
    {
        try {
            TTransaction::open($this->database);

            $data = $this->form->getData();

            $meta = Meta::obterRegistro(TSession::getValue('userid'), self::CHAVE);
            $meta->valor = Dinheiro::somenteNumeros($data->valor);
            $meta->store();

            TTransaction::close();

            $pos_action = new TAction(['DashboardParcelamentos', 'onReload']);
            new TMessage('info', 'Meta salva com sucesso', $pos_action);
            TScript::create('Template.closeRightPanel()');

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
