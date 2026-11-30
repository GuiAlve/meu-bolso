<?php

use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;

/**
 * MinecraftBackupList
 *
 * Lista (ActiveRecord) os backups do mundo Minecraft registrados na base — nome
 * do arquivo, caminho no S3, data e tamanho. O botão "Fazer backup" dispara um
 * novo backup via SSM (MinecraftServer::onBackup) e recarrega esta tela.
 *
 * @author  Guilherme Muller
 */
class MinecraftBackupList extends TPage
{
    use Adianti\Base\AdiantiStandardListTrait;

    protected $form;
    protected $datagrid;
    protected $pageNavigation;

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase('bolso');
        $this->setActiveRecord('MinecraftBackup');
        $this->setDefaultOrder('iniciado_em', 'desc');
        $this->setLimit(20);

        // lista os backups da instância (recurso compartilhado: todos os usuários),
        // ocultando os excluídos (soft delete)
        $criteria = new TCriteria();
        $criteria->add(new TFilter('instance_id', '=', MinecraftServer::INSTANCE_ID));
        $criteria->add(new TFilter('excluido_em', 'IS', NULL));
        $this->setCriteria($criteria);

        // O status/tamanho dos backups pendentes é atualizado pelo job
        // MinecraftBackupJob (ver MinecraftServer::reconcile), não no load da tela.
        $this->buildDatagrid();

        $this->pageNavigation = new TPageNavigation();
        $this->pageNavigation->setAction(new TAction([$this, 'onReload']));
        $this->pageNavigation->enableCounters();

        $panel = new TPanelGroup('<i class="fa-solid fa-cloud-arrow-up" style="margin-right:8px; color:#5b8731;"></i><b style="font-size:18px;">Backups do mundo</b>');
        $panel->addHeaderActionLink('<b>Fazer backup</b>', new TAction(['MinecraftServer', 'onBackup'], ['origin' => __CLASS__, 'register_state' => 'false']), 'fa:cloud-arrow-up green');
        $panel->add($this->form);
        $panel->addFooter($this->pageNavigation);
        $panel->getBody()->style = 'overflow-x:auto;';

        $vbox = new TVBox;
        $vbox->style = 'width:100%';
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $vbox->add($panel);

        parent::add($vbox);
    }

    /**
     * Monta a datagrid com os backups (nome, caminho, data, tamanho e status).
     */
    private function buildDatagrid()
    {
        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->width = '100%';
        $this->datagrid->disableDefaultClick();

        $col_nome    = new TDataGridColumn('nome',          'Arquivo',  'left',   '32%');
        $col_origem  = new TDataGridColumn('automatico',    'Origem',   'center', '14%');
        $col_data    = new TDataGridColumn('iniciado_em',   'Data',     'center', '20%');
        $col_tam     = new TDataGridColumn('tamanho_bytes', 'Tamanho',  'right',  '14%');
        $col_status  = new TDataGridColumn('status',        'Status',   'center', '20%');

        $col_data->setTransformer(function($value) {
            $ts = strtotime((string) $value);
            return $ts ? date('d/m/Y H:i', $ts) : htmlspecialchars((string) $value);
        });

        $col_origem->setTransformer(function($value) {
            if ($value)
            {
                return '<span style="display:inline-flex; align-items:center; gap:6px; color:#478fca; font-weight:600;"><i class="fa-solid fa-robot"></i> Automático</span>';
            }
            return '<span style="display:inline-flex; align-items:center; gap:6px; color:#6c757d;"><i class="fa-solid fa-hand-pointer"></i> Manual</span>';
        });

        $col_tam->setTransformer(function($value) {
            return ($value === null || $value === '') ? '—' : self::formatBytes((int) $value);
        });

        $col_status->setTransformer(function($value) {
            $map = [
                'sucesso'  => ['#28a745', 'fa-circle-check',         'Concluído'],
                'erro'     => ['#dc3545', 'fa-circle-xmark',         'Falhou'],
                'pendente' => ['#fd7e14', 'fa-circle-notch fa-spin', 'Em andamento'],
            ];
            [$color, $icon, $label] = $map[$value] ?? ['#6c757d', 'fa-circle', $value];

            return sprintf(
                '<span style="display:inline-flex; align-items:center; gap:6px; color:%s; font-weight:600;"><i class="fa-solid %s"></i> %s</span>',
                $color,
                $icon,
                htmlspecialchars((string) $label)
            );
        });

        $col_nome->setAction(new TAction([$this, 'onReload']),    ['order' => 'nome']);
        $col_data->setAction(new TAction([$this, 'onReload']),    ['order' => 'iniciado_em']);
        $col_tam->setAction(new TAction([$this, 'onReload']),     ['order' => 'tamanho_bytes']);

        $this->datagrid->addColumn($col_nome);
        $this->datagrid->addColumn($col_origem);
        $this->datagrid->addColumn($col_data);
        $this->datagrid->addColumn($col_tam);
        $this->datagrid->addColumn($col_status);

        // ação de download: só para backups concluídos (arquivo existe no S3)
        $action_download = new TDataGridAction([__CLASS__, 'onDownload'], ['key' => '{id}', 'register_state' => 'false']);
        $action_download->setDisplayCondition([$this, 'backupConcluido']);
        $this->datagrid->addAction($action_download, 'Baixar', 'fa:download blue');

        // ação de excluir: remove o objeto do S3 e o registro
        $action_delete = new TDataGridAction([__CLASS__, 'onDelete'], ['key' => '{id}', 'register_state' => 'false']);
        $this->datagrid->addAction($action_delete, 'Excluir', 'far:trash-alt red');

        $this->datagrid->createModel();

        // o trait espera a datagrid dentro de um TForm
        $this->form = new TForm('form_list_minecraft_backup');
        $this->form->add($this->datagrid);
    }

    /**
     * Só exibe o botão de download para backups concluídos com sucesso.
     */
    public function backupConcluido($object)
    {
        return isset($object->status) && $object->status === 'sucesso';
    }

    /**
     * Gera um link temporário (pré-assinado) e baixa o arquivo do S3.
     */
    public static function onDownload($param)
    {
        try
        {
            TTransaction::open('bolso');
            $backup = new MinecraftBackup($param['key']);
            TTransaction::close();

            if (empty($backup->s3_key))
            {
                throw new Exception('Este backup não possui arquivo no S3.');
            }

            $url = MinecraftBackupService::presignUrl($backup->s3_key);

            if (empty($url))
            {
                throw new Exception('Não foi possível gerar o link de download. Verifique a permissão s3:GetObject.');
            }

            // abre o download em nova aba (link expira em alguns minutos)
            TScript::create("window.open('" . addslashes($url) . "', '_blank');");
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * Pede confirmação antes de excluir o backup.
     */
    public function onDelete($param)
    {
        try
        {
            TTransaction::open('bolso');
            $backup = new MinecraftBackup($param['key']);
            TTransaction::close();

            $nome = $backup->nome ?: ('backup #' . $param['key']);
            $acao = new TAction([__CLASS__, 'onDeleteConfirmed'], ['key' => $param['key']]);

            new TQuestion("Deseja realmente excluir <b>{$nome}</b>? O arquivo será removido do S3 e não poderá ser recuperado.", $acao);
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * Remove o objeto do S3 e marca o registro como excluído (soft delete).
     * O registro é mantido para que o backup automático "lembre" que houve backup.
     */
    public static function onDeleteConfirmed($param)
    {
        try
        {
            TTransaction::open('bolso');
            $backup = new MinecraftBackup($param['key']);

            // remove o arquivo do S3 (se houver); erro de remoção interrompe o processo
            if (!empty($backup->s3_key))
            {
                $erro = MinecraftBackupService::deleteS3Object($backup->s3_key);
                if ($erro !== null)
                {
                    throw new Exception('Falha ao remover do S3: ' . $erro);
                }
            }

            // soft delete: mantém a linha, apenas marca a data de exclusão
            $backup->excluido_em = date('Y-m-d H:i:s');
            $backup->store();
            TTransaction::close();

            $pos_action = new TAction([__CLASS__, 'onReload']);
            new TMessage('info', 'Backup excluído com sucesso.', $pos_action);
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * Formata um tamanho em bytes como B/KB/MB/GB.
     */
    private static function formatBytes($bytes)
    {
        $bytes = max(0, (int) $bytes);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i     = 0;

        while ($bytes >= 1024 && $i < count($units) - 1)
        {
            $bytes /= 1024;
            $i++;
        }

        return ($i === 0)
            ? $bytes . ' ' . $units[$i]
            : number_format($bytes, 2, ',', '.') . ' ' . $units[$i];
    }
}
