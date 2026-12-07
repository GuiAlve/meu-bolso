<?php

use Adianti\Database\TRecord;

class Rendimento extends TRecord
{
    const TABLENAME  = 'rendimento';
    const PRIMARYKEY = 'id';
    const IDPOLICY   = 'max';

    const CREATEDBY  = 'usuario_id';
    const CREATEDAT  = 'created_at';

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);

        parent::addAttribute('banco_id');
        parent::addAttribute('usuario_id');
        parent::addAttribute('data_ref');       // Y-m-d do dia creditado ('data' é reservado no Adianti)
        parent::addAttribute('valor_bruto');    // centavos, antes do IR
        parent::addAttribute('cdi_percentual');
        parent::addAttribute('taxa_dia');
        parent::addAttribute('created_at');
    }
}
