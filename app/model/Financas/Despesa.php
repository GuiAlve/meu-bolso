<?php

use Adianti\Database\TRecord;

class Despesa extends TRecord
{
    const TABLENAME  = 'despesa';
    const PRIMARYKEY = 'id';
    const IDPOLICY   = 'max';

    const CREATEDBY  = 'usuario_id';
    const CREATEDAT  = 'created_at';

    private $categoria;
    private $banco;

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);

        parent::addAttribute('valor');
        parent::addAttribute('categoria_id');
        parent::addAttribute('data_hora');
        parent::addAttribute('descricao');
        parent::addAttribute('banco_id');
        parent::addAttribute('forma_pagamento');   // 'debito' | 'credito'
        parent::addAttribute('parcela');
        parent::addAttribute('parcelamento_registro');
        parent::addAttribute('usuario_id');
        parent::addAttribute('recorrente_id');
        parent::addAttribute('created_at');
        parent::addAttribute('updated_at');
    }

    public function get_categoria()
    {
        if (empty($this->categoria)) {
            $this->categoria = new Categoria($this->categoria_id);
        }
        return $this->categoria;
    }

    public function get_banco()
    {
        if (empty($this->banco)) {
            $this->banco = new Banco($this->banco_id);
        }
        return $this->banco;
    }

    public function isCredito(): bool
    {
        return $this->forma_pagamento === 'credito';
    }

    /**
     * Data em que a despesa de fato sai da conta.
     *  - Débito: a própria data do lançamento.
     *  - Crédito: o vencimento da fatura do cartão. Se o banco não tiver cartão
     *    configurado, usa a data do lançamento (comporta-se como débito).
     */
    public function getDataEfetiva(): DateTime
    {
        $dataLancamento = new DateTime(substr((string) $this->data_hora, 0, 10));
        $dataLancamento->setTime(0, 0, 0);

        if ($this->isCredito() && !empty($this->banco_id)) {
            $venc = $this->get_banco()->calcularVencimentoFatura($dataLancamento);
            if ($venc) {
                return $venc;
            }
        }

        return $dataLancamento;
    }

}
