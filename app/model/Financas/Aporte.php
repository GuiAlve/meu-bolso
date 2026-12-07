<?php

use Adianti\Database\TRecord;

class Aporte extends TRecord
{
    const TABLENAME  = 'aporte';
    const PRIMARYKEY = 'id';
    const IDPOLICY   = 'max';

    const CREATEDBY  = 'usuario_id';
    const CREATEDAT  = 'created_at';

    private $banco;

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);

        parent::addAttribute('banco_id');
        parent::addAttribute('usuario_id');
        parent::addAttribute('valor');       // centavos aplicados
        parent::addAttribute('data_ref');    // data de aplicação ('data' é reservado no Adianti)
        parent::addAttribute('descricao');
        parent::addAttribute('created_at');
        parent::addAttribute('updated_at');
    }

    public function get_banco()
    {
        if (empty($this->banco)) {
            $this->banco = new Banco($this->banco_id);
        }
        return $this->banco;
    }
}
