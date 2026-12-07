<?php

class Banco extends TRecord
{
    const TABLENAME = 'banco';
    const PRIMARYKEY = 'id';
    const IDPOLICY = 'max'; // {max, serial}

    const CREATEDBY  = 'usuario_id';

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('agencia');
        parent::addAttribute('nome');
        parent::addAttribute('conta');
        parent::addAttribute('saldo_inicial');      // centavos: saldo base da conta
        parent::addAttribute('saldo_inicial_data'); // data de referência do saldo inicial (conta só o que vem depois)
        parent::addAttribute('dia_fechamento');   // dia do mês em que a fatura do cartão fecha
        parent::addAttribute('dia_vencimento');   // dia do mês em que a fatura do cartão vence
        parent::addAttribute('rende');                     // 1 = conta rende (CDI)
        parent::addAttribute('cdi_percentual');            // ex.: 120 = 120% do CDI
        parent::addAttribute('regime_tributario');         // 'tributavel' | 'isento'
        parent::addAttribute('rendimento_data_aplicacao'); // data de aplicação (base do IR e do rendimento)
        parent::addAttribute('ativo');
        parent::addAttribute('usuario_id');
        parent::addAttribute('created_at');
        parent::addAttribute('updated_at');
    }

    public function desativar()
    {
        $this->ativo = 0;
        $this->store();
    }

    /**
     * Indica se o banco tem um cartão de crédito configurado
     * (dias de fechamento e vencimento preenchidos).
     */
    public function temCartao(): bool
    {
        return !empty($this->dia_fechamento) && !empty($this->dia_vencimento);
    }

    /**
     * Calcula a data em que a fatura que contém uma compra no crédito irá VENCER
     * (ou seja, a data em que o dinheiro realmente sai da conta).
     *
     * Regra:
     *  - A compra entra na fatura que fecha no dia `dia_fechamento`. Se a compra
     *    acontece até o dia de fechamento (inclusive), cai na fatura que fecha
     *    naquele mês; caso contrário, cai na fatura do mês seguinte.
     *  - O vencimento é o dia `dia_vencimento` da mesma fatura. Se o dia de
     *    vencimento for anterior ou igual ao de fechamento, o vencimento cai no
     *    mês seguinte ao do fechamento (vencimento depois do fechamento).
     *
     * Dias 29/30/31 são ajustados para o último dia do mês quando necessário.
     *
     * @param  DateTimeInterface|string $dataCompra
     * @return DateTime|null  null quando o banco não tem cartão configurado.
     */
    public function calcularVencimentoFatura($dataCompra): ?DateTime
    {
        if (!$this->temCartao()) {
            return null;
        }

        $compra = $dataCompra instanceof DateTimeInterface
            ? DateTime::createFromFormat('Y-m-d', $dataCompra->format('Y-m-d'))
            : new DateTime(substr((string) $dataCompra, 0, 10));
        $compra->setTime(0, 0, 0);

        $fechamento = (int) $this->dia_fechamento;
        $vencimento = (int) $this->dia_vencimento;

        // Mês/ano em que a fatura fecha.
        $anoFech = (int) $compra->format('Y');
        $mesFech = (int) $compra->format('n');
        if ((int) $compra->format('j') > $fechamento) {
            // Passou do fechamento: vai para a fatura do mês seguinte.
            $mesFech++;
            if ($mesFech > 12) { $mesFech = 1; $anoFech++; }
        }

        // O vencimento vem depois do fechamento; se o dia de vencimento for
        // menor/igual ao de fechamento, ele cai no mês seguinte.
        $anoVenc = $anoFech;
        $mesVenc = $mesFech;
        if ($vencimento <= $fechamento) {
            $mesVenc++;
            if ($mesVenc > 12) { $mesVenc = 1; $anoVenc++; }
        }

        $dia = min($vencimento, (int) date('t', mktime(0, 0, 0, $mesVenc, 1, $anoVenc)));

        return (new DateTime())->setDate($anoVenc, $mesVenc, $dia)->setTime(0, 0, 0);
    }

}
