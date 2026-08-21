<?php

use Adianti\Registry\TSession;
use Adianti\Database\TTransaction;
use Adianti\Database\TRepository;
use Adianti\Database\TCriteria;
use Adianti\Database\TFilter;
use Adianti\Widget\Form\TDate;

/**
 * MinecraftServer
 *
 * Controla a instância EC2 do servidor de Minecraft e lista o histórico de sessões.
 *
 * @version    8.1
 * @package    control
 * @subpackage admin
 * @author     Guilherme Muller
 * @copyright  Copyright (c) 2006 Adianti Solutions Ltd. (http://www.adianti.com.br)
 * @license    https://adiantiframework.com.br/license-template
 */
class MinecraftServer extends TPage
{
    use Adianti\Base\AdiantiStandardListTrait;

    const INSTANCE_ID = 'i-0a57e67d17372c828';
    const AWS_PROFILE = 'minha-conta-pessoal';
    const DATABASE    = 'bolso';

    // Tarifa padrão da instância EC2, em US$ por hora (usada se não houver cadastro).
    const COST_PER_HOUR = 0.10;

    // Backup automático: só dispara com a instância online há pelo menos este tempo
    // (segundos) e respeitando o mesmo intervalo mínimo entre backups. 2h = 7200s.
    const BACKUP_MIN_UPTIME = 7200;

    // Retenção: a limpeza remove backups mais antigos que este prazo (dias),
    // preservando sempre o mais recente (para nunca ficar sem nenhum).
    const BACKUP_RETENTION_DAYS = 7;

    protected $form;
    protected $datagrid;
    protected $controlForm;
    protected $pageNavigation;
    protected $totalSegundos = 0;
    protected $totalCusto    = 0.0;

    public function __construct()
    {
        parent::__construct();

        $this->setDatabase(self::DATABASE);
        $this->setActiveRecord('MinecraftSessao');

        // datagrid geral: exibe as sessões de todos os usuários
        $criteria = new TCriteria();
        $this->setCriteria($criteria);

        $this->setDefaultOrder('hora_inicio', 'desc');
        $this->setLimit(20);

        // filtros do cabeçalho da datagrid: intervalo de datas (de/até) sobre a data de início
        $this->addFilterField('hora_inicio', '>=', 'f_inicio', function($value) {
            return $value . ' 00:00:00';
        });
        $this->addFilterField('hora_inicio', '<=', 'f_fim', function($value) {
            return $value . ' 23:59:59';
        });

        // filtros de período (mês/ano) baseados na data de início
        $this->addFilterField('MONTH(hora_inicio)', '=', 'filtro_mes');
        $this->addFilterField('YEAR(hora_inicio)',  '=', 'filtro_ano');

        // por padrão, mostra apenas o mês atual
        $filtros = TSession::getValue(__CLASS__.'_filter_data');
        if (empty($filtros->filtro_mes) AND empty($filtros->filtro_ano))
        {
            $criteria->add(new TFilter('MONTH(hora_inicio)', '=', date('n')));
            $criteria->add(new TFilter('YEAR(hora_inicio)',  '=', date('Y')));
            $this->setCriteria($criteria);
        }

        // calcula duração e custo (proporcional a segundos/minutos) para cada linha
        $this->setTransformer(function($objects) {
            $rate = self::getConfiguredRate();
            $nomes = [];

            foreach ((array) $objects as $sessao) {
                $inicioTs = strtotime($sessao->hora_inicio);

                // nome do usuário dono da sessão (com cache para evitar buscas repetidas)
                $uid = $sessao->usuario_id;
                if ($uid && !isset($nomes[$uid])) {
                    $user = SystemUser::find($uid);
                    $nomes[$uid] = $user ? $user->name : '—';
                }
                $sessao->usuario_nome = $uid ? $nomes[$uid] : '—';

                if (!empty($sessao->hora_fim)) {
                    $segundos = (int) $sessao->duracao_segundos;
                    $custo    = (float) $sessao->custo_estimado;
                } else {
                    // sessão ainda aberta: estima até o horário atual
                    $segundos = max(0, time() - $inicioTs);
                    $custo    = ($segundos / 3600) * $rate;
                }

                $sessao->tempo_fmt = self::formatDuration($segundos);
                $sessao->custo_fmt = 'US$ ' . number_format($custo, 4, '.', ',');

                // acumula para os totalizadores no fim da datagrid
                $this->totalSegundos += $segundos;
                $this->totalCusto    += $custo;
            }
        });

        // linha de totais no rodapé da datagrid
        $this->setAfterLoadCallback(function($datagrid) {
            $tfoot = new TElement('tfoot');
            $tfoot->{'class'} = 'tdatagrid_footer';

            $row = new TElement('tr');
            $row->{'style'} = 'font-weight:bold; background:#f8f9fa;';
            $tfoot->add($row);
            $datagrid->add($tfoot);

            $tdLabel = new TElement('td');
            $tdLabel->{'colspan'} = 3;
            $tdLabel->{'style'}   = 'text-align:right;';
            $tdLabel->add('Total');

            $tdTempo = new TElement('td');
            $tdTempo->{'style'} = 'text-align:center;';
            $tdTempo->add(self::formatDuration($this->totalSegundos));

            $tdCusto = new TElement('td');
            $tdCusto->{'style'} = 'text-align:right;';
            $tdCusto->add('US$ ' . number_format($this->totalCusto, 4, '.', ','));

            $row->add($tdLabel);
            $row->add($tdTempo);
            $row->add($tdCusto);
        });

        $this->buildControlForm();
        $this->buildDatagrid();

        $this->pageNavigation = new TPageNavigation();
        $this->pageNavigation->setAction(new TAction([$this, 'onReload']));
        $this->pageNavigation->enableCounters();

        $panel = new TPanelGroup('<i class="fa-solid fa-clock-rotate-left" style="margin-right:8px;"></i><b style="font-size:18px;">Histórico de sessões</b>');
        $panel->addHeaderActionLink('<b>Configurar instância</b>', new TAction(['MinecraftInstanciaForm', 'onEdit'], ['register_state' => 'false']), 'fa:server green');
        $panel->add($this->form);
        $panel->addFooter($this->pageNavigation);
        $panel->getBody()->style = 'overflow-x:auto;';

        $vbox = new TVBox;
        $vbox->style = 'width:100%';
        $vbox->add(new TXMLBreadCrumb('menu.xml', __CLASS__));
        $vbox->add($this->controlForm);
        $vbox->add($panel);

        parent::add($vbox);
    }

    /**
     * Monta o card de controle da instância EC2 (status, IP e botões ligar/desligar).
     */
    private function buildControlForm()
    {
        $this->controlForm = new BootstrapFormBuilder('form_ec2_start');
        $this->controlForm->setFormTitle('<i class="fa-solid fa-cube" style="color:#5b8731"></i>&nbsp; Servidor Minecraft');

        // Apenas leitura do estado para exibição. A reconciliação de sessões e de
        // backups pendentes NÃO roda aqui (evita segurar a página em chamadas AWS):
        // é feita pelo job MinecraftBackupJob (ver MinecraftServer::reconcile).
        $status = self::getInstanceStatus(self::INSTANCE_ID);

        $badge  = self::getStatusBadge($status['state']);

        $card = new TElement('div');
        $card->style = 'padding:20px; border-radius:8px; background:#f8f9fa; border:1px solid #e3e6ea; margin-bottom:16px;';

        $row = new TElement('div');
        $row->style = 'display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:16px;';

        $statusBlock = new TElement('div');
        $statusBlock->add('<div style="font-size:12px; color:#888; text-transform:uppercase; letter-spacing:.5px;">Status</div>');
        $statusBlock->add($badge);

        $ipBlock = new TElement('div');
        $ipBlock->style = 'text-align:right;';
        $ipBlock->add('<div style="font-size:12px; color:#888; text-transform:uppercase; letter-spacing:.5px;">IP público</div>');
        $ipBlock->add('<div style="font-size:22px; font-weight:600; font-family:monospace;">' . htmlspecialchars($status['ip'] ?: '—') . '</div>');

        $row->add($statusBlock);
        $row->add($ipBlock);
        $card->add($row);

        // linha com o status do último backup do mundo
        $card->add(self::buildBackupInfo());

        $this->controlForm->addContent([$card]);

        $this->controlForm->addAction('Atualizar status', new TAction([__CLASS__, 'onRefreshStatus']), 'fa:sync blue', 'btn_reload_ec2');

        if ($status['state'] === 'stopped')
        {
            $this->controlForm->addAction('Ligar', new TAction([__CLASS__, 'onStart']), 'fa:play green');
        }

        if ($status['state'] === 'running')
        {
            $this->controlForm->addAction('Desligar', new TAction([__CLASS__, 'onStop']), 'fa:power-off red');
            // backup só é possível com a instância ligada (SSM exige o agente ativo)
            $this->controlForm->addAction('Fazer backup', new TAction([__CLASS__, 'onBackup']), 'fa:database purple');
        }

        if (in_array($status['state'], ['pending', 'stopping']))
        {
            TScript::create("setTimeout(function(){ document.getElementById('btn_reload_ec2').click(); }, 5000);");
        }
    }

    /**
     * Monta a datagrid (estilo Adianti) com a linha de filtros no cabeçalho.
     */
    private function buildDatagrid()
    {
        $this->datagrid = new BootstrapDatagridWrapper(new TDataGrid);
        $this->datagrid->width = '100%';

        $col_usuario = new TDataGridColumn('usuario_nome', 'Usuário',        'left',   '20%');
        $col_inicio  = new TDataGridColumn('hora_inicio',  'Início',         'center', '20%');
        $col_fim     = new TDataGridColumn('hora_fim',     'Fim',            'center', '20%');
        $col_tempo   = new TDataGridColumn('tempo_fmt',    'Tempo',          'center', '20%');
        $col_custo   = new TDataGridColumn('custo_fmt',    'Custo estimado', 'right',  '20%');

        $formatDate = function($value) {
            if (empty($value)) {
                return "<span style='color:#fd7e14; font-weight:600;'>Em andamento</span>";
            }
            $ts = strtotime($value);
            return $ts ? date('d/m/Y H:i', $ts) : htmlspecialchars($value);
        };

        $col_inicio->setTransformer($formatDate);
        $col_fim->setTransformer($formatDate);

        $col_inicio->setAction(new TAction([$this, 'onReload']), ['order' => 'hora_inicio']);
        $col_fim->setAction(new TAction([$this, 'onReload']),    ['order' => 'hora_fim']);

        $this->datagrid->addColumn($col_usuario);
        $this->datagrid->addColumn($col_inicio);
        $this->datagrid->addColumn($col_fim);
        $this->datagrid->addColumn($col_tempo);
        $this->datagrid->addColumn($col_custo);

        $this->datagrid->createModel();

        // formulário que envolve a datagrid (necessário para os filtros)
        $this->form = new TForm('form_search_minecraft_sessao');
        $this->form->setProperty('onkeydown', 'if(event.keyCode == 13) { event.preventDefault(); return false; }');

        // combos de período (mês/ano)
        $filtro_mes = new TCombo('filtro_mes');
        $filtro_mes->setSize('100%');
        $filtro_mes->addItems([
            '1'=>'Jan', '2'=>'Fev', '3'=>'Mar', '4'=>'Abr',
            '5'=>'Mai', '6'=>'Jun', '7'=>'Jul', '8'=>'Ago',
            '9'=>'Set','10'=>'Out','11'=>'Nov','12'=>'Dez'
        ]);
        $filtro_mes->setChangeAction(new TAction([$this, 'onSearch'], ['static' => '1']));

        $filtro_ano = new TCombo('filtro_ano');
        $filtro_ano->setSize('100%');
        $anos = [];
        for ($i = date('Y')+1; $i >= date('Y')-5; $i--) {
            $anos[$i] = $i;
        }
        $filtro_ano->addItems($anos);
        $filtro_ano->setChangeAction(new TAction([$this, 'onSearch'], ['static' => '1']));

        // cards de resumo do período selecionado
        $this->form->add($this->buildSummaryCards());

        // linha com os filtros de período
        $box_periodo = new THBox;
        $box_periodo->style = 'margin: 6px 0 12px; gap: 10px; align-items: end;';
        $lblMes = new TLabel('Mês:');   $lblMes->setFontColor('#333');
        $lblAno = new TLabel('Ano:');   $lblAno->setFontColor('#333');
        $box_periodo->add($lblMes);
        $box_periodo->add($filtro_mes);
        $box_periodo->add($lblAno);
        $box_periodo->add($filtro_ano);
        $this->form->add($box_periodo);

        $this->form->add($this->datagrid);

        // campos de filtro do cabeçalho (por data exata)
        $f_inicio = new TDate('f_inicio');
        $f_fim    = new TDate('f_fim');

        $f_inicio->setProperty('title', 'Sessões a partir desta data');
        $f_fim->setProperty('title', 'Sessões até esta data');

        foreach ([$f_inicio, $f_fim] as $filtro) {
            $filtro->setMask('dd/mm/yyyy');
            $filtro->setDatabaseMask('yyyy-mm-dd');
            $filtro->setSize('100%');
            $filtro->tabindex = -1;
            $filtro->setExitAction(new TAction([$this, 'onSearch'], ['static' => '1']));
            $filtro->setChangeAction(new TAction([$this, 'onSearch'], ['static' => '1']));
        }

        // linha de filtros dentro do cabeçalho da datagrid
        $tr = new TElement('tr');
        $this->datagrid->prependRow($tr);

        $tr->add(TElement::tag('td', ''));
        $tr->add(TElement::tag('td', $f_inicio));
        $tr->add(TElement::tag('td', $f_fim));
        $tr->add(TElement::tag('td', ''));
        $tr->add(TElement::tag('td', ''));

        $this->form->addField($filtro_mes);
        $this->form->addField($filtro_ano);
        $this->form->addField($f_inicio);
        $this->form->addField($f_fim);

        // preenche os filtros; se for a carga inicial, seleciona o mês/ano atuais
        $filtros = TSession::getValue(__CLASS__.'_filter_data');
        if (empty($filtros)) {
            $filtros = new stdClass;
            $filtros->filtro_mes = date('n');
            $filtros->filtro_ano = date('Y');
        }
        $this->form->setData($filtros);
    }

    /**
     * Monta os cards de resumo (tempo e custo) do período (mês/ano) selecionado.
     */
    private function buildSummaryCards()
    {
        [$mes, $ano] = $this->getSelectedPeriod();

        $totalSegundos = 0;
        $totalCusto    = 0.0;

        try
        {
            TTransaction::open(self::DATABASE);

            $rate = self::getConfiguredRate();

            // resumo geral: soma o tempo e custo de todos os usuários no período
            $criteria = new TCriteria();
            $criteria->add(new TFilter('MONTH(hora_inicio)', '=', $mes));
            $criteria->add(new TFilter('YEAR(hora_inicio)',  '=', $ano));

            $repo    = new TRepository('MinecraftSessao');
            $sessoes = $repo->load($criteria);

            foreach ($sessoes as $sessao)
            {
                if (!empty($sessao->hora_fim))
                {
                    $totalSegundos += (int) $sessao->duracao_segundos;
                    $totalCusto    += (float) $sessao->custo_estimado;
                }
                else
                {
                    $seg = max(0, time() - strtotime($sessao->hora_inicio));
                    $totalSegundos += $seg;
                    $totalCusto    += ($seg / 3600) * $rate;
                }
            }

            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
        }

        $periodo = self::monthName($mes) . ' / ' . $ano;

        $wrap = new TElement('div');
        $wrap->style = 'display:flex; flex-wrap:wrap; gap:16px; margin-bottom:8px;';

        $wrap->add(self::summaryCard(
            'fa-clock', '#478fca', 'Tempo de uso — ' . $periodo, self::formatDuration($totalSegundos)
        ));
        $wrap->add(self::summaryCard(
            'fa-dollar-sign', '#28a745', 'Custo estimado — ' . $periodo, 'US$ ' . number_format($totalCusto, 4, '.', ',')
        ));

        return $wrap;
    }

    /**
     * Renderiza um card de resumo individual.
     */
    private static function summaryCard($icon, $color, $label, $value)
    {
        $card = new TElement('div');
        $card->style = 'flex:1; min-width:220px; padding:18px 20px; border-radius:8px; background:#f8f9fa; border:1px solid #e3e6ea; display:flex; align-items:center; gap:16px;';

        $iconBox = new TElement('div');
        $iconBox->style = "width:48px; height:48px; border-radius:8px; display:flex; align-items:center; justify-content:center; background:{$color}1a; color:{$color}; font-size:22px; flex-shrink:0;";
        $iconBox->add("<i class=\"fa-solid {$icon}\"></i>");

        $textBox = new TElement('div');
        $textBox->add('<div style="font-size:12px; color:#888; text-transform:uppercase; letter-spacing:.5px;">' . htmlspecialchars($label) . '</div>');
        $textBox->add('<div style="font-size:24px; font-weight:700; color:#333;">' . htmlspecialchars($value) . '</div>');

        $card->add($iconBox);
        $card->add($textBox);

        return $card;
    }

    /**
     * Retorna [mes, ano] selecionados nos filtros, ou o mês/ano atuais por padrão.
     */
    private function getSelectedPeriod()
    {
        $filtros = TSession::getValue(__CLASS__.'_filter_data');
        $mes = !empty($filtros->filtro_mes) ? (int) $filtros->filtro_mes : (int) date('n');
        $ano = !empty($filtros->filtro_ano) ? (int) $filtros->filtro_ano : (int) date('Y');

        return [$mes, $ano];
    }

    /**
     * Nome do mês em português.
     */
    private static function monthName($mes)
    {
        $nomes = [
            1=>'Janeiro', 2=>'Fevereiro', 3=>'Março',     4=>'Abril',
            5=>'Maio',    6=>'Junho',     7=>'Julho',     8=>'Agosto',
            9=>'Setembro',10=>'Outubro',  11=>'Novembro', 12=>'Dezembro'
        ];

        return $nomes[(int) $mes] ?? (string) $mes;
    }

    /**
     * Retorna a tarifa (US$/hora) configurada pelo usuário, ou a constante padrão.
     * Deve ser chamado dentro de uma transação aberta.
     */
    private static function getConfiguredRate()
    {
        $criteria = new TCriteria();
        $criteria->add(new TFilter('usuario_id', '=', TSession::getValue('userid')));
        $criteria->setProperty('order', 'id');
        $criteria->setProperty('direction', 'desc');

        $repo    = new TRepository('MinecraftInstancia');
        $objects = $repo->load($criteria);

        if (!empty($objects) && $objects[0]->custo_hora !== null)
        {
            return (float) $objects[0]->custo_hora;
        }

        return self::COST_PER_HOUR;
    }

    /**
     * Formata uma duração em segundos como "Xh Ymin", "Ymin Zs" ou "Zs".
     */
    private static function formatDuration($segundos)
    {
        $segundos = max(0, (int) $segundos);
        $h = intdiv($segundos, 3600);
        $m = intdiv($segundos % 3600, 60);
        $s = $segundos % 60;

        if ($h > 0)
        {
            return sprintf('%dh %02dmin', $h, $m);
        }
        if ($m > 0)
        {
            return sprintf('%dmin %02ds', $m, $s);
        }
        return sprintf('%ds', $s);
    }

    private static function getStatusBadge($state)
    {
        $map = [
            'running'  => ['#28a745', 'fa-circle-check', 'Online'],
            'stopped'  => ['#6c757d', 'fa-circle-stop',  'Offline'],
            'pending'  => ['#fd7e14', 'fa-circle-notch fa-spin', 'Iniciando'],
            'stopping' => ['#fd7e14', 'fa-circle-notch fa-spin', 'Desligando'],
        ];

        [$color, $icon, $label] = $map[$state] ?? ['#dc3545', 'fa-triangle-exclamation', $state];

        return sprintf(
            '<div style="display:inline-flex; align-items:center; gap:8px; font-size:22px; font-weight:600; color:%s;"><i class="fa-solid %s"></i> %s</div>',
            $color,
            $icon,
            htmlspecialchars($label)
        );
    }

    private static function getInstanceStatus($instance_id)
    {
        $command = sprintf(
            'aws ec2 describe-instances --instance-ids %s --profile %s --query "Reservations[0].Instances[0].[State.Name,PublicIpAddress,StateTransitionReason,LaunchTime]" --output json 2>&1',
            escapeshellarg($instance_id),
            escapeshellarg(self::AWS_PROFILE)
        );

        $output = shell_exec($command);
        $data   = json_decode($output, true);

        if (!is_array($data))
        {
            return ['state' => 'Erro: ' . trim((string) $output), 'ip' => null, 'reason' => null, 'launch' => null];
        }

        return [
            'state'  => $data[0] ?? 'Desconhecido',
            'ip'     => $data[1] ?? null,
            'reason' => $data[2] ?? null,
            'launch' => $data[3] ?? null,
        ];
    }

    /**
     * Fecha todas as sessões abertas da instância, gravando fim, duração e custo.
     *
     * @param int|null $fimTsPreferido Horário de término (timestamp). Se ausente ou
     *                                 anterior ao início, usa o horário atual.
     * @param int      $minIdleSeconds Só fecha sessões iniciadas há mais de N segundos
     *                                 (evita fechar sessão recém-aberta por corrida na AWS).
     */
    private static function closeOpenSessions($fimTsPreferido = null, $minIdleSeconds = 0)
    {
        try
        {
            TTransaction::open(self::DATABASE);

            // A sessão representa a instância EC2 (recurso único e compartilhado):
            // fecha todas as sessões abertas dela, independentemente de quem a abriu.
            $criteria = new TCriteria();
            $criteria->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
            $criteria->add(new TFilter('hora_fim', 'IS', NULL));
            $criteria->setProperty('order', 'hora_inicio');
            $criteria->setProperty('direction', 'desc');

            $repo    = new TRepository('MinecraftSessao');
            $sessoes = $repo->load($criteria);

            foreach ($sessoes as $sessao)
            {
                $inicioTs = strtotime($sessao->hora_inicio);

                // ignora sessões muito recentes (proteção contra corrida de status)
                if ($minIdleSeconds > 0 && (time() - $inicioTs) < $minIdleSeconds)
                {
                    continue;
                }

                $fimTs    = ($fimTsPreferido && $fimTsPreferido >= $inicioTs) ? $fimTsPreferido : time();
                $segundos = max(0, $fimTs - $inicioTs);
                $tarifa   = ($sessao->custo_hora !== null) ? (float) $sessao->custo_hora : self::COST_PER_HOUR;

                $sessao->hora_fim         = date('Y-m-d H:i:s', $fimTs);
                $sessao->duracao_segundos = $segundos;
                // custo proporcional ao tempo ligado (segundos), não só por hora cheia
                $sessao->custo_estimado   = round(($segundos / 3600) * $tarifa, 4);
                $sessao->store();
            }

            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
        }
    }

    /**
     * Ponto único de reconciliação com a AWS: sincroniza as sessões com o estado
     * real da instância e atualiza os backups pendentes (comandos SSM em curso).
     *
     * Antes isso rodava no carregamento de cada tela do Minecraft, segurando a
     * página em chamadas AWS. Agora é chamado apenas pelo job MinecraftBackupJob
     * (ver onAutoBackup), que roda a cada poucos minutos por cron.
     *
     * @param array|null $status Estado já lido (opcional). Se ausente, consulta a AWS.
     * @return array O estado da instância usado na reconciliação.
     */
    public static function reconcile($status = null)
    {
        if ($status === null)
        {
            $status = self::getInstanceStatus(self::INSTANCE_ID);
        }

        self::reconcileSessions($status);
        self::reconcileBackups();

        return $status;
    }

    /**
     * Reconcilia as sessões com o estado real da instância:
     *  - desligada  => fecha sessões que ficaram "Em andamento";
     *  - ligada     => se não houver sessão aberta (ex.: ligada fora do app),
     *                  abre uma usando o LaunchTime real da AWS.
     */
    private static function reconcileSessions($status)
    {
        $state = $status['state'] ?? '';

        $downStates = ['stopped', 'stopping', 'terminated', 'shutting-down'];
        $upStates   = ['running', 'pending'];

        if (in_array($state, $downStates, true))
        {
            // fecha órfãs iniciadas há mais de 2 min (evita corrida logo após "Ligar")
            self::closeOpenSessions(self::resolveStopTimestamp($status), 120);
        }
        elseif (in_array($state, $upStates, true))
        {
            // instância ligada: garante que exista uma sessão aberta
            self::openSessionFromLaunch($status);
        }
        // status desconhecido/erro: não mexe nas sessões
    }

    /**
     * Abre uma sessão para uma instância que já está ligada e não possui sessão
     * aberta (ex.: ligada pelo console da AWS), usando o LaunchTime como início.
     */
    private static function openSessionFromLaunch($status)
    {
        try
        {
            TTransaction::open(self::DATABASE);

            // Só pode existir uma sessão aberta por instância (recurso compartilhado):
            // verifica por instance_id, sem filtrar por usuário.
            $criteria = new TCriteria();
            $criteria->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
            $criteria->add(new TFilter('hora_fim', 'IS', NULL));

            $repo = new TRepository('MinecraftSessao');

            if ($repo->count($criteria) == 0)
            {
                $launchTs = self::resolveLaunchTimestamp($status);

                $sessao = new MinecraftSessao;
                $sessao->instance_id = self::INSTANCE_ID;
                $sessao->hora_inicio = date('Y-m-d H:i:s', $launchTs ?: time());
                $sessao->custo_hora  = self::getConfiguredRate();
                $sessao->usuario_id  = TSession::getValue('userid');
                $sessao->store();
            }

            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
        }
    }

    /**
     * Extrai o horário de parada (timestamp local) do StateTransitionReason da AWS.
     * Ex.: "User initiated (2026-07-22 15:30:00 GMT)". Retorna null se não encontrar.
     */
    private static function resolveStopTimestamp($status)
    {
        $reason = $status['reason'] ?? '';

        if (preg_match('/\((\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) GMT\)/', (string) $reason, $m))
        {
            try
            {
                $dt = new DateTime($m[1], new DateTimeZone('UTC'));
                $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
                return $dt->getTimestamp();
            }
            catch (Exception $e)
            {
                return null;
            }
        }

        return null;
    }

    /**
     * Converte o LaunchTime da AWS (ISO 8601 em UTC, ex.: "2026-07-22T15:30:00+00:00")
     * para timestamp no fuso local. Retorna null se ausente/inválido.
     */
    private static function resolveLaunchTimestamp($status)
    {
        $launch = $status['launch'] ?? '';

        if (empty($launch))
        {
            return null;
        }

        try
        {
            $dt = new DateTime((string) $launch);
            $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
            return $dt->getTimestamp();
        }
        catch (Exception $e)
        {
            return null;
        }
    }

    public static function onStart($param)
    {
        try
        {
            $command = sprintf(
                'aws ec2 start-instances --instance-ids %s --profile %s --output json 2>&1',
                escapeshellarg(self::INSTANCE_ID),
                escapeshellarg(self::AWS_PROFILE)
            );
            $output  = shell_exec($command);

            $data = json_decode($output, true);

            if (!is_array($data))
            {
                throw new Exception($output);
            }

            // A sessão é aberta automaticamente pelo reconcileSessions() no próximo
            // carregamento, usando o LaunchTime real da instância como início.
            new TMessage('info', 'Comando de início enviado. O servidor pode levar alguns minutos para ficar disponível.');
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
        }

        AdiantiCoreApplication::loadPage(__CLASS__);
    }

    public static function onStop($param)
    {
        try
        {
            $command = sprintf(
                'aws ec2 stop-instances --instance-ids %s --profile %s --output json 2>&1',
                escapeshellarg(self::INSTANCE_ID),
                escapeshellarg(self::AWS_PROFILE)
            );
            $output = shell_exec($command);

            $data = json_decode($output, true);

            if (!is_array($data))
            {
                throw new Exception($output);
            }

            self::closeOpenSessions();

            new TMessage('info', 'Comando de desligamento enviado.');
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
        }

        AdiantiCoreApplication::loadPage(__CLASS__);
    }

    /**
     * Recarrega a página inteira (reconsulta o status da EC2 na AWS).
     */
    public static function onRefreshStatus($param)
    {
        AdiantiCoreApplication::loadPage(__CLASS__);
    }

    // ------------------------------------------------------------------
    // Backup do mundo (AWS SSM Run Command -> S3)
    // ------------------------------------------------------------------

    /**
     * Renderiza a linha de status do último backup do mundo no card de controle.
     */
    private static function buildBackupInfo()
    {
        $wrap = new TElement('div');
        $wrap->style = 'margin-top:16px; padding-top:14px; border-top:1px solid #e3e6ea; font-size:13px; color:#555;';

        $texto = 'Nenhum backup realizado ainda.';
        $icon  = 'fa-database';
        $color = '#888';

        try
        {
            TTransaction::open(self::DATABASE);

            $criteria = new TCriteria();
            $criteria->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
            $criteria->add(new TFilter('excluido_em', 'IS', NULL));
            $criteria->setProperty('order', 'iniciado_em');
            $criteria->setProperty('direction', 'desc');
            $criteria->setProperty('limit', 1);

            $repo    = new TRepository('MinecraftBackup');
            $backups = $repo->load($criteria);

            if (!empty($backups))
            {
                $b   = $backups[0];
                $qdo = date('d/m/Y H:i', strtotime($b->iniciado_em));
                $map = [
                    'sucesso'  => ['#28a745', 'fa-circle-check',        'concluído'],
                    'erro'     => ['#dc3545', 'fa-circle-xmark',        'falhou'],
                    'pendente' => ['#fd7e14', 'fa-circle-notch fa-spin', 'em andamento'],
                ];
                [$color, $icon, $label] = $map[$b->status] ?? ['#888', 'fa-database', $b->status];
                $texto = sprintf('Último backup: <b>%s</b> (%s)', $qdo, htmlspecialchars($label));
                if ($b->status === 'erro' && !empty($b->mensagem))
                {
                    $texto .= ' — ' . htmlspecialchars(mb_substr((string) $b->mensagem, 0, 200));
                }
            }

            TTransaction::close();
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
        }

        $wrap->add(sprintf('<i class="fa-solid %s" style="color:%s; margin-right:6px;"></i>%s', $icon, $color, $texto));

        return $wrap;
    }

    /**
     * Carrega a configuração de backup (caminho do mundo, bucket S3 e serviço
     * systemd) do cadastro de instância. Usa o registro mais recente que tenha
     * os campos essenciais preenchidos — funciona também via cron (sem usuário
     * logado). Deve ser chamado dentro de uma transação aberta.
     *
     * @return array|null ['mundo_path' => ..., 's3_bucket' => ..., 'servico' => ...]
     */
    private static function getBackupConfig()
    {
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
                return [
                    'mundo_path' => $mundo,
                    's3_bucket'  => $bucket,
                    'servico'    => trim((string) $obj->servico_systemd),
                ];
            }
        }

        return null;
    }

    /**
     * Dispara o backup do mundo: monta um script que empacota o world e o envia
     * ao S3, executado dentro da EC2 via AWS SSM Run Command. Registra o backup
     * como "pendente"; o status final é atualizado por reconcileBackups().
     *
     * Chamável pela UI (botão) e pela CLI/cron:
     *   php cmd.php "class=MinecraftServer&method=onBackup"
     */
    public static function onBackup($param = null)
    {
        $isCli      = (php_sapi_name() === 'cli');
        $origin     = self::resolveOrigin($param);
        $automatico = (is_array($param) && !empty($param['auto'])) ? 1 : 0;

        try
        {
            TTransaction::open(self::DATABASE);
            $cfg = self::getBackupConfig();
            TTransaction::close();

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
            $estado = self::getInstanceStatus(self::INSTANCE_ID)['state'] ?? '';
            if ($estado !== 'running')
            {
                throw new Exception('O servidor precisa estar ligado para fazer backup (estado atual: ' . $estado . ').');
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

            // registra o backup como pendente; status atualizado no próximo load
            TTransaction::open(self::DATABASE);
            $backup = new MinecraftBackup;
            $backup->instance_id = self::INSTANCE_ID;
            $backup->command_id  = $commandId;
            $backup->nome        = $nome;
            $backup->s3_key      = $destino;
            $backup->status      = 'pendente';
            $backup->automatico  = $automatico;
            $backup->iniciado_em = date('Y-m-d H:i:s');
            $backup->usuario_id  = TSession::getValue('userid');
            $backup->store();
            TTransaction::close();

            $msg = 'Backup iniciado. O arquivo será enviado para ' . $destino;

            if ($isCli)
            {
                echo $msg . "\n";
                return;
            }

            new TMessage('info', $msg);
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();

            if ($isCli)
            {
                echo 'Erro: ' . $e->getMessage() . "\n";
                return;
            }

            new TMessage('error', $e->getMessage());
        }

        if (!$isCli)
        {
            AdiantiCoreApplication::loadPage($origin);
        }
    }

    /**
     * Backup automático baseado no tempo de sessão (não em horário fixo).
     *
     * Dispara um backup apenas se a instância estiver ligada há pelo menos
     * BACKUP_MIN_UPTIME e se o último backup (não-falho) também for mais antigo
     * que esse intervalo. Assim, rodando por cron a cada ~15-30 min, obtém-se o
     * primeiro backup ~2h após o servidor ligar e, se seguir online, a cada ~2h.
     *
     * Uso por cron:
     *   php cmd.php "class=MinecraftServer&method=onAutoBackup"
     */
    public static function onAutoBackup($param = null)
    {
        $isCli = (php_sapi_name() === 'cli');
        $log   = function($m) use ($isCli) { if ($isCli) { echo $m . "\n"; } };

        // 1. lê o estado real e reconcilia sessões + backups pendentes. Isso roda
        // em QUALQUER estado (inclusive desligada, para fechar sessões órfãs), já
        // que as telas não reconciliam mais no load.
        $status = self::reconcile();
        $state  = $status['state'] ?? '';

        // a partir daqui, o backup em si só faz sentido com a instância ligada
        if ($state !== 'running')
        {
            $log('Instância não está ligada (estado: ' . $state . '). Nada a fazer.');
            return;
        }

        try
        {
            TTransaction::open(self::DATABASE);

            // sessão aberta atual (início = LaunchTime real da instância)
            $critS = new TCriteria();
            $critS->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
            $critS->add(new TFilter('hora_fim', 'IS', NULL));
            $critS->setProperty('order', 'hora_inicio');
            $critS->setProperty('direction', 'desc');
            $sessoes = (new TRepository('MinecraftSessao'))->load($critS);
            $sessao  = $sessoes[0] ?? null;

            // último backup que não falhou (pendente ou sucesso). Inclui de propósito
            // os excluídos (soft delete): o job "lembra" que houve backup mesmo após
            // o arquivo ser removido do S3, evitando refazer logo em seguida.
            $critB = new TCriteria();
            $critB->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
            $critB->add(new TFilter('status', '!=', 'erro'));
            $critB->setProperty('order', 'iniciado_em');
            $critB->setProperty('direction', 'desc');
            $backups = (new TRepository('MinecraftBackup'))->load($critB);
            $ultimo  = $backups[0] ?? null;

            TTransaction::close();

            if (!$sessao)
            {
                $log('Sem sessão aberta para medir o tempo online.');
                return;
            }

            // 2. online há tempo suficiente?
            $uptime = time() - strtotime($sessao->hora_inicio);
            if ($uptime < self::BACKUP_MIN_UPTIME)
            {
                $log('Online há ' . floor($uptime / 60) . ' min; aguardando ' . (self::BACKUP_MIN_UPTIME / 3600) . 'h.');
                return;
            }

            // 3. respeita o intervalo mínimo desde o último backup
            if ($ultimo)
            {
                $desde = time() - strtotime($ultimo->iniciado_em);
                if ($desde < self::BACKUP_MIN_UPTIME)
                {
                    $log('Último backup há ' . floor($desde / 60) . ' min; ainda dentro do intervalo.');
                    return;
                }
            }

            // 4. condições satisfeitas: dispara o backup (reaproveita onBackup)
            $log('Disparando backup automático (online há ' . floor($uptime / 3600) . 'h).');
            self::onBackup(['auto' => '1']);
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            $log('Erro: ' . $e->getMessage());
        }
    }

    /**
     * Limpeza de retenção: exclui (soft delete + remoção do S3) todos os backups
     * mais antigos que BACKUP_RETENTION_DAYS, preservando sempre o mais recente
     * (para nunca ficar sem nenhum backup).
     *
     * Uso por cron:
     *   php cmd.php "class=MinecraftServer&method=onCleanupBackups"
     */
    public static function onCleanupBackups($param = null)
    {
        $isCli = (php_sapi_name() === 'cli');
        $log   = function($m) use ($isCli) { if ($isCli) { echo $m . "\n"; } };

        try
        {
            // carrega os backups ativos (não excluídos), do mais novo para o mais antigo
            TTransaction::open(self::DATABASE);

            $criteria = new TCriteria();
            $criteria->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
            $criteria->add(new TFilter('excluido_em', 'IS', NULL));
            $criteria->setProperty('order', 'iniciado_em');
            $criteria->setProperty('direction', 'desc');

            $backups = (new TRepository('MinecraftBackup'))->load($criteria);

            TTransaction::close();

            if (count($backups) <= 1)
            {
                $log('Nada a limpar (há no máximo 1 backup).');
                return;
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
                        $log('Falha ao remover ' . $b->s3_key . ': ' . $erro);
                        continue;
                    }
                }

                TTransaction::open(self::DATABASE);
                $b->excluido_em = date('Y-m-d H:i:s');
                $b->store();
                TTransaction::close();

                $removidos++;
            }

            $log("Limpeza concluída: {$removidos} backup(s) antigo(s) removido(s).");
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            $log('Erro: ' . $e->getMessage());
        }
    }

    /**
     * Resolve a página a recarregar após o backup (whitelist p/ evitar injeção).
     */
    private static function resolveOrigin($param)
    {
        $permitidas = ['MinecraftServer', 'MinecraftBackupList'];
        $origin     = is_array($param) && !empty($param['origin']) ? $param['origin'] : __CLASS__;

        return in_array($origin, $permitidas, true) ? $origin : __CLASS__;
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
            escapeshellarg(self::INSTANCE_ID),
            escapeshellarg('AWS-RunShellScript'),
            escapeshellarg('Backup do mundo Minecraft'),
            escapeshellarg('file://' . $tmp),
            escapeshellarg(self::AWS_PROFILE)
        );

        $output = shell_exec($command);
        @unlink($tmp);

        return trim((string) $output);
    }

    /**
     * Atualiza o status dos backups pendentes consultando o SSM
     * (get-command-invocation). Ao concluir com sucesso, busca o tamanho do
     * arquivo no S3. Chamado no carregamento das páginas de Minecraft.
     */
    public static function reconcileBackups()
    {
        try
        {
            TTransaction::open(self::DATABASE);

            $criteria = new TCriteria();
            $criteria->add(new TFilter('instance_id', '=', self::INSTANCE_ID));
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
                    escapeshellarg(self::INSTANCE_ID),
                    escapeshellarg(self::AWS_PROFILE)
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
            escapeshellarg(self::AWS_PROFILE)
        );

        $out = trim((string) shell_exec($command));

        return ctype_digit($out) ? (int) $out : null;
    }

    /**
     * Gera uma URL pré-assinada (temporária) para baixar um objeto do S3.
     * Requer que o profile tenha s3:GetObject no bucket. Retorna null em caso de erro.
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
            escapeshellarg(self::AWS_PROFILE)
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
            escapeshellarg(self::AWS_PROFILE)
        );

        $out = trim((string) shell_exec($command));

        // "delete: s3://..." em caso de sucesso; vazio se o objeto já não existia
        if ($out === '' || stripos($out, 'delete:') === 0)
        {
            return null;
        }

        return $out;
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
?>
