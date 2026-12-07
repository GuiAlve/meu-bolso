<?php

use Adianti\Database\TRecord;

class CdiTaxa extends TRecord
{
    const TABLENAME  = 'cdi_taxa';
    const PRIMARYKEY = 'id';
    const IDPOLICY   = 'max';

    const CREATEDAT  = 'created_at';

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);

        parent::addAttribute('data_ref');   // Y-m-d do dia útil ('data' é reservado no Adianti)
        parent::addAttribute('taxa_dia');   // % ao dia (como publicado pelo BCB)
        parent::addAttribute('created_at');
    }
}
