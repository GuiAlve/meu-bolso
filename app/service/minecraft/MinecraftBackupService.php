<?php

use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * MinecraftBackupService
 *
 * Serviço de backup do mundo do servidor Minecraft: empacotamento remoto via
 * AWS SSM Run Command, envio/consulta/remoção no S3 e as políticas de backup
 * automático (por uptime) e de retenção.
 *
 * Extraído de MinecraftServer para isolar a lógica de backup/SSM/S3 (SRP): o
 * controller cuida apenas da orquestração (UI, sessões, controle da EC2) e
 * delega para cá. Reaproveita as constantes de identidade/infra do controller
 * (INSTANCE_ID, AWS_PROFILE, DATABASE), que são compartilhadas com a EC2.
 *
 * @version    8.1
 * @package    service
 * @subpackage minecraft
 * @author     Guilherme Muller
 */
class MinecraftBackupService
{
    // Backup automático: só dispara com a instância online há pelo menos este
    // tempo (segundos) e respeitando o mesmo intervalo mínimo entre backups.
    // 2h = 7200s.
    const BACKUP_MIN_UPTIME = 7200;

    // Retenção: a limpeza remove backups mais antigos que este prazo (dias),
    // preservando sempre o mais recente (para nunca ficar sem nenhum). Padrão 7.
    const BACKUP_RETENTION_DAYS = 7;

    /**
     * Carrega a configuração de backup (caminho do mundo, bucket S3 e serviço
     * systemd) do cadastro de instância. Usa o registro mais recente que tenha
     * os campos essenciais preenchidos — funciona também via cron (sem usuário
     * logado). Autocontido (abre/fecha a própria transação).
     *
     * @return array|null ['mundo_path' => ..., 's3_bucket' => ..., 'servico' => ...]
     */
    public static function getConfig()
    {
        $cfg = null;

        TTransaction::open(MinecraftServer::DATABASE);

        $criteria = new TCriteria();
        $criteria->setProperty('order', 'id');
        $criteria->setProperty('direction', 'desc');

        $repo    = new TRepository('MinecraftInstancia');
        $objects = $repo->load($criteria);

        foreach ($objects as $obj)
        {
            $mundo  = trim((string) $obj->mundo_path);
            $bucket = trim((string) $obj->s3_bucket);

            if ($mundo !== '' && $bucket !== '')
            {
                $cfg = [
                    'mundo_path' => $mundo,
                    's3_bucket'  => $bucket,
                    'servico'    => trim((string) $obj->servico_systemd),
                ];
                break;
            }
        }

        TTransaction::close();

        return $cfg;
    }

    /**
     * Executa o backup do mundo: valida a config, monta um script que empacota
     * o world (tar) e o envia ao S3 — executado dentro da EC2 via AWS SSM Run
     * Command — e registra o backup como "pendente". O status final é atualizado
     * por reconcilePending().
     *
     * Retorna a mensagem de sucesso. Lança Exception em caso de erro; o chamador
     * (controller) cuida da apresentação (TMessage/echo) e do rollback.
     *
     * @param int      $automatico 1 = disparado pelo job automático, 0 = manual.
     * @param int|null $usuarioId  Usuário que disparou (null quando automático).
     * @param string   $state      Estado atual da instância (precisa ser 'running').
     * @return string
     */
    public static function runBackup($automatico = 0, $usuarioId = null, $state = '')
    {
        $cfg = self::getConfig();

        if (!$cfg)
        {
            throw new Exception('Configure o caminho do mundo e o bucket S3 em "Configurar instância" antes de fazer backup.');
        }

        $mundo   = self::sanitizePath($cfg['mundo_path']);
        $servico = self::sanitizeToken($cfg['servico']);
        $bucket  = self::normalizeBucket($cfg['s3_bucket']);

        if ($mundo === null)
        {
            throw new Exception('Caminho do mundo inválido: ' . $cfg['mundo_path']);
        }
        if ($bucket === null)
        {
            throw new Exception('Bucket S3 inválido: ' . $cfg['s3_bucket']);
        }

        // o SSM só executa com a instância ligada (agente ativo)
        if ($state !== 'running')
        {
            throw new Exception('O servidor precisa estar ligado para fazer backup (estado atual: ' . $state . ').');
        }

        $ts      = date('Ymd-His');
        $nome    = "mc-world-{$ts}.tar.gz";
        $file    = "/tmp/{$nome}";
        $destino = "s3://{$bucket}/{$nome}";
        $parent  = rtrim(dirname($mundo), '/');
        $base    = basename($mundo);

        // script executado dentro da EC2 pelo agente SSM (como root)
        $lines   = [
            'set -e',
            'FILE=' . escapeshellarg($file),
        ];

        if ($servico !== '')
        {
            $lines[] = 'SVC=' . escapeshellarg($servico);
            // garante que o serviço volte a subir mesmo se o tar/upload falhar
            $lines[] = "trap 'systemctl start \"\$SVC\" >/dev/null 2>&1 || true' EXIT";
            $lines[] = 'systemctl stop "$SVC"';
        }

        $lines[] = sprintf('tar -czf "$FILE" -C %s %s', escapeshellarg($parent), escapeshellarg($base));
        $lines[] = sprintf('aws s3 cp "$FILE" %s', escapeshellarg($destino));
        $lines[] = 'rm -f "$FILE"';
        $lines[] = 'echo ' . escapeshellarg('backup-ok ' . $destino);

        $commandId = self::sendSsmCommand($lines);

        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string) $commandId))
        {
            throw new Exception('Falha ao enviar comando SSM: ' . $commandId);
        }

        // registra o backup como pendente; status atualizado por reconcilePending()
        TTransaction::open(MinecraftServer::DATABASE);
        $backup = new MinecraftBackup;
        $backup->instance_id = MinecraftServer::INSTANCE_ID;
        $backup->command_id  = $commandId;
        $backup->nome        = $nome;
        $backup->s3_key      = $destino;
        $backup->status      = 'pendente';
        $backup->automatico  = $automatico;
        $backup->iniciado_em = date('Y-m-d H:i:s');
        $backup->usuario_id  = $usuarioId;
        $backup->store();
        TTransaction::close();

        return 'Backup iniciado. O arquivo será enviado para ' . $destino;
    }

    /**
     * Decide e, se for o caso, dispara o backup automático a partir do tempo em
     * que a instância está online (uptime, em segundos, medido pelo chamador a
     * partir da sessão aberta). Só dispara com uptime >= BACKUP_MIN_UPTIME e se
     * o último backup (não-falho) também for mais antigo que esse intervalo.
     *
     * Retorna uma mensagem descritiva do que foi feito (ou por que foi ignorado),
     * para o chamador registrar em log.
     *
     * @param int $uptimeSeconds
     * @return string
     */
    public static function runAuto($uptimeSeconds)
    {
        // 1. online há tempo suficiente?
        if ($uptimeSeconds < self::BACKUP_MIN_UPTIME)
        {
            return 'Online há ' . floor($uptimeSeconds / 60) . ' min; aguardando ' . (self::BACKUP_MIN_UPTIME / 3600) . 'h.';
        }

        // 2. respeita o intervalo mínimo desde o último backup (não-falho). Inclui
        // de propósito os excluídos (soft delete): "lembra" que houve backup mesmo
        // após o arquivo sair do S3, evitando refazer logo em seguida.
        TTransaction::open(MinecraftServer::DATABASE);
        $critB = new TCriteria();
        $critB->add(new TFilter('instance_id', '=', MinecraftServer::INSTANCE_ID));
        $critB->add(new TFilter('status', '!=', 'erro'));
        $critB->setProperty('order', 'iniciado_em');
        $critB->setProperty('direction', 'desc');
        $backups = (new TRepository('MinecraftBackup'))->load($critB);
        $ultimo  = $backups[0] ?? null;
        TTransaction::close();

        if ($ultimo)
        {
            $desde = time() - strtotime($ultimo->iniciado_em);
            if ($desde < self::BACKUP_MIN_UPTIME)
            {
                return 'Último backup há ' . floor($desde / 60) . ' min; ainda dentro do intervalo.';
            }
        }

        // 3. condições satisfeitas: dispara o backup (automático, sem usuário)
        $msg = self::runBackup(1, null, 'running');

        return 'Disparando backup automático (online há ' . floor($uptimeSeconds / 3600) . 'h). ' . $msg;
    }

    /**
     * Limpeza de retenção: exclui (soft delete + remoção do S3) todos os backups
     * mais antigos que BACKUP_RETENTION_DAYS, preservando sempre o mais recente
     * (para nunca ficar sem nenhum backup).
     *
     * Retorna as linhas de log da execução (unidas por \n). Lança Exception em
     * erro não tratado; o chamador cuida do rollback e da apresentação.
     *
     * @return string
     */
    public static function cleanup()
    {
        $lines = [];

        // carrega os backups ativos (não excluídos), do mais novo para o mais antigo
        TTransaction::open(MinecraftServer::DATABASE);

        $criteria = new TCriteria();
        $criteria->add(new TFilter('instance_id', '=', MinecraftServer::INSTANCE_ID));
        $criteria->add(new TFilter('excluido_em', 'IS', NULL));
        $criteria->setProperty('order', 'iniciado_em');
        $criteria->setProperty('direction', 'desc');

        $backups = (new TRepository('MinecraftBackup'))->load($criteria);

        TTransaction::close();

        if (count($backups) <= 1)
        {
            return 'Nada a limpar (há no máximo 1 backup).';
        }

        $limite    = time() - (self::BACKUP_RETENTION_DAYS * 86400);
        $removidos = 0;

        // índice 0 = mais recente: sempre preservado. Avalia os demais.
        for ($i = 1; $i < count($backups); $i++)
        {
            $b = $backups[$i];

            // ainda dentro do prazo de retenção: mantém
            if (strtotime($b->iniciado_em) >= $limite)
            {
                continue;
            }

            // remove o arquivo do S3 (se houver); em caso de falha, não marca
            // como excluído — tenta de novo na próxima execução
            if (!empty($b->s3_key))
            {
                $erro = self::deleteS3Object($b->s3_key);
                if ($erro !== null)
                {
                    $lines[] = 'Falha ao remover ' . $b->s3_key . ': ' . $erro;
                    continue;
                }
            }

            TTransaction::open(MinecraftServer::DATABASE);
            $b->excluido_em = date('Y-m-d H:i:s');
            $b->store();
            TTransaction::close();

            $removidos++;
        }

        $lines[] = "Limpeza concluída: {$removidos} backup(s) antigo(s) removido(s).";

        return implode("\n", $lines);
    }

    /**
     * Atualiza o status dos backups pendentes consultando o SSM
     * (get-command-invocation). Ao concluir com sucesso, busca o tamanho do
     * arquivo no S3. Chamado pelo job (via MinecraftServer::reconcile).
     *
     * Nunca propaga exceção: reconciliação é best-effort (não pode derrubar o job).
     */
    public static function reconcilePending()
    {
        try
        {
            TTransaction::open(MinecraftServer::DATABASE);

            $criteria = new TCriteria();
            $criteria->add(new TFilter('instance_id', '=', MinecraftServer::INSTANCE_ID));
            $criteria->add(new TFilter('status', '=', 'pendente'));
            $criteria->add(new TFilter('excluido_em', 'IS', NULL));

            $repo      = new TRepository('MinecraftBackup');
            $pendentes = $repo->load($criteria);

            foreach ($pendentes as $backup)
            {
                if (empty($backup->command_id))
                {
                    continue;
                }

                $command = sprintf(
                    'aws ssm get-command-invocation --command-id %s --instance-id %s --profile %s --query "[Status,StandardErrorContent,StandardOutputContent]" --output json 2>&1',
                    escapeshellarg($backup->command_id),
                    escapeshellarg(MinecraftServer::INSTANCE_ID),
                    escapeshellarg(MinecraftServer::AWS_PROFILE)
                );

                $data = json_decode((string) shell_exec($command), true);

                // invocação ainda não registrada ou erro transitório: mantém pendente
                if (!is_array($data))
                {
                    continue;
                }

                $ssmStatus = $data[0] ?? '';
                $stderr    = $data[1] ?? '';
                $stdout    = $data[2] ?? '';

                if ($ssmStatus === 'Success')
                {
                    $backup->status        = 'sucesso';
                    $backup->mensagem      = trim((string) $stdout);
                    $backup->tamanho_bytes = self::fetchS3Size($backup->s3_key);
                    $backup->concluido_em  = date('Y-m-d H:i:s');
                    $backup->store();
                }
                elseif (in_array($ssmStatus, ['Failed', 'Cancelled', 'TimedOut'], true))
                {
                    $backup->status       = 'erro';
                    $backup->mensagem     = trim((string) ($stderr ?: $stdout ?: $ssmStatus));
                    $backup->concluido_em = date('Y-m-d H:i:s');
                    $backup->store();
                }
                // Pending / InProgress: mantém pendente
            }

            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
        }
    }

    /**
     * Gera uma URL pré-assinada (temporária) para baixar um objeto do S3.
     * Requer que o profile tenha s3:GetObject no bucket. Retorna null em erro.
     */
    public static function presignUrl($s3uri, $expires = 300)
    {
        if (!preg_match('#^s3://[^/]+/.+#i', (string) $s3uri))
        {
            return null;
        }

        $command = sprintf(
            'aws s3 presign %s --expires-in %d --profile %s 2>&1',
            escapeshellarg($s3uri),
            (int) $expires,
            escapeshellarg(MinecraftServer::AWS_PROFILE)
        );

        $out = trim((string) shell_exec($command));

        return preg_match('#^https?://#i', $out) ? $out : null;
    }

    /**
     * Remove um objeto do S3. Retorna null em caso de sucesso, ou a mensagem de erro.
     */
    public static function deleteS3Object($s3uri)
    {
        if (!preg_match('#^s3://[^/]+/.+#i', (string) $s3uri))
        {
            return 'Caminho S3 inválido: ' . $s3uri;
        }

        $command = sprintf(
            'aws s3 rm %s --profile %s 2>&1',
            escapeshellarg($s3uri),
            escapeshellarg(MinecraftServer::AWS_PROFILE)
        );

        $out = trim((string) shell_exec($command));

        // "delete: s3://..." em caso de sucesso; vazio se o objeto já não existia
        if ($out === '' || stripos($out, 'delete:') === 0)
        {
            return null;
        }

        return $out;
    }

    /**
     * Envia um script (array de linhas de shell) para a EC2 via SSM Run Command.
     * Retorna o CommandId (ou a mensagem de erro do AWS CLI).
     */
    private static function sendSsmCommand(array $lines)
    {
        $params = json_encode([
            'commands'         => array_values($lines),
            'executionTimeout' => ['3600'],
        ]);

        // usa arquivo temporário (file://) para evitar problemas de escaping do JSON
        $tmp = tempnam(sys_get_temp_dir(), 'ssm_');
        file_put_contents($tmp, $params);

        $command = sprintf(
            'aws ssm send-command --instance-ids %s --document-name %s --comment %s --parameters %s --profile %s --query "Command.CommandId" --output text 2>&1',
            escapeshellarg(MinecraftServer::INSTANCE_ID),
            escapeshellarg('AWS-RunShellScript'),
            escapeshellarg('Backup do mundo Minecraft'),
            escapeshellarg('file://' . $tmp),
            escapeshellarg(MinecraftServer::AWS_PROFILE)
        );

        $output = shell_exec($command);
        @unlink($tmp);

        return trim((string) $output);
    }

    /** Consulta o tamanho (bytes) de um objeto no S3 a partir da URI s3://bucket/chave. */
    private static function fetchS3Size($s3uri)
    {
        if (!preg_match('#^s3://([^/]+)/(.+)$#', (string) $s3uri, $m))
        {
            return null;
        }

        $command = sprintf(
            'aws s3api head-object --bucket %s --key %s --profile %s --query ContentLength --output text 2>&1',
            escapeshellarg($m[1]),
            escapeshellarg($m[2]),
            escapeshellarg(MinecraftServer::AWS_PROFILE)
        );

        $out = trim((string) shell_exec($command));

        return ctype_digit($out) ? (int) $out : null;
    }

    /** Valida um caminho absoluto simples (sem aspas/espaços). Retorna null se inválido. */
    private static function sanitizePath($path)
    {
        $path = trim((string) $path);

        if ($path === '' || $path[0] !== '/')
        {
            return null;
        }
        if (!preg_match('#^/[A-Za-z0-9_./-]+$#', $path))
        {
            return null;
        }

        return rtrim($path, '/');
    }

    /** Valida um token simples (nome de serviço systemd). Retorna '' se ausente/inválido. */
    private static function sanitizeToken($token)
    {
        $token = trim((string) $token);

        if ($token === '')
        {
            return '';
        }

        return preg_match('/^[A-Za-z0-9_.@-]+$/', $token) ? $token : '';
    }

    /** Normaliza o destino S3 para "bucket/prefixo" (sem s3://, sem barras nas pontas). */
    private static function normalizeBucket($bucket)
    {
        $bucket = trim((string) $bucket);
        $bucket = preg_replace('#^s3://#i', '', $bucket);
        $bucket = trim($bucket, '/');

        if ($bucket === '')
        {
            return null;
        }
        if (!preg_match('#^[A-Za-z0-9_.\-/]+$#', $bucket))
        {
            return null;
        }

        return $bucket;
    }
}
