<?php

/**
 * Imposto de renda sobre rendimentos de renda fixa (tabela regressiva).
 * Incide apenas sobre o rendimento, nunca sobre o principal, e é retido só
 * no resgate — aqui serve para provisionar o IR estimado.
 */
class ImpostoRenda
{
    /**
     * Alíquota regressiva conforme o número de dias aplicado.
     *   até 180 dias .......... 22,5%
     *   181 a 360 dias ........ 20,0%
     *   361 a 720 dias ........ 17,5%
     *   acima de 720 dias ..... 15,0%
     *
     * @param int $dias Dias corridos desde a aplicação.
     * @return float Alíquota (ex.: 0.225).
     */
    public static function aliquota(int $dias): float
    {
        if ($dias <= 180) {
            return 0.225;
        }
        if ($dias <= 360) {
            return 0.20;
        }
        if ($dias <= 720) {
            return 0.175;
        }
        return 0.15;
    }

    /**
     * Alíquota média ponderada pelo valor de cada aporte, usando o tempo
     * aplicado (dias) de cada um até a data de referência. Serve quando o
     * principal é formado por vários aportes com datas diferentes.
     *
     * @param array    $aportes Lista de ['valor'=>centavos, 'data'=>'Y-m-d'].
     * @param DateTime  $hoje
     * @return float    Alíquota média (0 se não houver aportes com valor).
     */
    public static function aliquotaPonderada(array $aportes, DateTime $hoje): float
    {
        $somaValor = 0;
        $somaPonderada = 0.0;
        foreach ($aportes as $ap) {
            $valor = (int) ($ap['valor'] ?? 0);
            if ($valor <= 0 || empty($ap['data'])) {
                continue;
            }
            $dias = (int) (new DateTime($ap['data']))->diff($hoje)->format('%a');
            $somaValor     += $valor;
            $somaPonderada += $valor * self::aliquota($dias);
        }
        return $somaValor > 0 ? $somaPonderada / $somaValor : 0.0;
    }

    /**
     * IR provisionado, em centavos, sobre um rendimento bruto (centavos).
     *
     * @param int    $rendimentoBrutoCentavos
     * @param int    $diasAplicado
     * @param string $regime 'tributavel' ou 'isento'
     * @return int   Centavos de IR (0 quando isento).
     */
    public static function provisao(int $rendimentoBrutoCentavos, int $diasAplicado, string $regime = 'tributavel'): int
    {
        if ($regime === 'isento' || $rendimentoBrutoCentavos <= 0) {
            return 0;
        }
        return (int) round($rendimentoBrutoCentavos * self::aliquota($diasAplicado));
    }
}
