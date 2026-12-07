<?php

use Adianti\Database\TRecord;

/**
 * Meta financeira simples, guardada como chave/valor por usuário.
 * Ex.: chave 'parcela_mes' = teto de quanto pode ficar comprometido por mês
 * somando todas as parcelas que caem no mês (em centavos).
 */
class Meta extends TRecord
{
    const TABLENAME  = 'meta';
    const PRIMARYKEY = 'id';
    const IDPOLICY   = 'max';

    const CREATEDAT  = 'created_at';

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);

        parent::addAttribute('usuario_id');
        parent::addAttribute('chave');
        parent::addAttribute('valor');       // centavos
        parent::addAttribute('created_at');
        parent::addAttribute('updated_at');
    }

    /**
     * Valor (em centavos) de uma meta do usuário, ou 0 se não definida.
     * Precisa de uma transação aberta.
     */
    public static function obterValor($usuarioId, string $chave): int
    {
        $objs = self::where('usuario_id', '=', $usuarioId)
                    ->where('chave', '=', $chave)->load();

        return $objs ? (int) $objs[0]->valor : 0;
    }

    /**
     * Carrega a meta existente (ou uma nova em branco) para gravação/upsert.
     */
    public static function obterRegistro($usuarioId, string $chave): Meta
    {
        $objs = self::where('usuario_id', '=', $usuarioId)
                    ->where('chave', '=', $chave)->load();

        if ($objs) {
            return $objs[0];
        }

        $meta = new Meta();
        $meta->usuario_id = $usuarioId;
        $meta->chave      = $chave;
        return $meta;
    }
}
