<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * Busca a taxa CDI diária na API do Banco Central (série SGS 12) e guarda em
 * cdi_taxa. A série só traz dias úteis, então a presença da linha já indica
 * que o dia rende. Falha de rede é logada e ignorada (o job tenta de novo depois).
 */
class CdiService
{
    const SGS_URL = 'https://api.bcb.gov.br/dados/serie/bcdata.sgs.12/dados';

    /**
     * Garante que cdi_taxa esteja atualizada até hoje, buscando no BCB os dias
     * que faltam a partir do último dia guardado.
     *
     * @return int Quantidade de dias novos gravados.
     */
    public static function atualizar(): int
    {
        TTransaction::open('bolso');
        try {
            // Último dia já guardado
            $ultima = CdiTaxa::where('1', '=', '1')->orderBy('data_ref', 'desc')->first();
            $hoje   = new DateTime('today');

            if ($ultima && !empty($ultima->data_ref)) {
                $inicio = (new DateTime(substr($ultima->data_ref, 0, 10)))->modify('+1 day');
            } else {
                // Primeira carga: começa na aplicação mais antiga das contas que
                // rendem, limitada a ~400 dias para não puxar histórico demais.
                $inicio = self::menorDataAplicacao() ?? (clone $hoje)->modify('-90 days');
                $limite = (clone $hoje)->modify('-400 days');
                if ($inicio < $limite) {
                    $inicio = $limite;
                }
            }

            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }

        if ($inicio > $hoje) {
            return 0; // já está em dia
        }

        $dados = self::buscarBcb($inicio, $hoje);
        if ($dados === null) {
            return 0; // falha de rede: tenta de novo na próxima execução
        }

        $novos = 0;
        TTransaction::open('bolso');
        try {
            foreach ($dados as $linha) {
                // BCB retorna data em dd/mm/yyyy e valor como string em % a.d.
                $data  = DateTime::createFromFormat('d/m/Y', $linha['data'] ?? '');
                $valor = isset($linha['valor']) ? (float) $linha['valor'] : null;
                if (!$data || $valor === null) {
                    continue;
                }
                $ymd = $data->format('Y-m-d');

                $existe = CdiTaxa::where('data_ref', '=', $ymd)->first();
                if ($existe) {
                    continue;
                }

                $taxa = new CdiTaxa;
                $taxa->data_ref = $ymd;
                $taxa->taxa_dia = $valor;
                $taxa->store();
                $novos++;
            }
            TTransaction::close();
        } catch (Exception $e) {
            TTransaction::rollback();
            throw $e;
        }

        return $novos;
    }

    /**
     * Chama a API do BCB para o intervalo informado.
     *
     * @return array|null Lista de {data, valor} ou null em caso de falha.
     */
    private static function buscarBcb(DateTime $inicio, DateTime $fim): ?array
    {
        $url = self::SGS_URL . '?formato=json'
            . '&dataInicial=' . $inicio->format('d/m/Y')
            . '&dataFinal='   . $fim->format('d/m/Y');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            self::log("Falha ao buscar CDI no BCB (HTTP {$code}): {$err}");
            return null;
        }

        $json = json_decode($body, true);
        if (!is_array($json)) {
            self::log('Resposta do BCB não é um JSON de lista.');
            return null;
        }

        return $json;
    }

    /**
     * Menor data de aplicação entre as contas que rendem. Requer transação aberta.
     */
    private static function menorDataAplicacao(): ?DateTime
    {
        $crit = new TCriteria;
        $crit->add(new TFilter('rende', '=', 1));
        $crit->add(new TFilter('rendimento_data_aplicacao', 'is not', null));
        $crit->setProperty('order', 'rendimento_data_aplicacao asc');
        $crit->setProperty('limit', 1);

        $banco = (new TRepository('Banco'))->load($crit)[0] ?? null;
        if ($banco && !empty($banco->rendimento_data_aplicacao)) {
            return new DateTime(substr($banco->rendimento_data_aplicacao, 0, 10));
        }
        return null;
    }

    private static function log(string $msg): void
    {
        try {
            error_log('[CdiService] ' . $msg);
        } catch (Exception $e) {
            // sem log disponível: ignora
        }
    }
}
