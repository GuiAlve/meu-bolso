<?php

use Adianti\Database\TRecord;

/**
 * MinecraftBackup
 *
 * Histórico de backups do mundo Minecraft disparados via AWS SSM Run Command.
 * Cada registro corresponde a um comando SSM que empacota o world e envia ao S3.
 */
class MinecraftBackup extends TRecord
{
    const TABLENAME  = 'minecraft_backup';
    const PRIMARYKEY = 'id';
    const IDPOLICY   = 'max';

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);

        parent::addAttribute('instance_id');
        parent::addAttribute('command_id');
        parent::addAttribute('nome');
        parent::addAttribute('s3_key');
        parent::addAttribute('tamanho_bytes');
        parent::addAttribute('status');
        parent::addAttribute('automatico');
        parent::addAttribute('mensagem');
        parent::addAttribute('iniciado_em');
        parent::addAttribute('concluido_em');
        parent::addAttribute('excluido_em');
        parent::addAttribute('usuario_id');
    }
}
