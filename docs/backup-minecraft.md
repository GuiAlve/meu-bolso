# Backup do mundo Minecraft (SSM → S3)

Documentação do sistema de backup do mundo do servidor Minecraft hospedado em uma
instância EC2, integrado ao *meu-bolso*.

## Visão geral

O sistema roda em uma VM (a "VM do sistema", que executa o PHP) **diferente** da
EC2 que hospeda o servidor Minecraft. Por isso o backup **não** copia arquivos
localmente: ele usa o **AWS Systems Manager (SSM) Run Command** para executar um
script *dentro* da EC2 do Minecraft, que empacota o mundo (`tar`) e o envia para
um bucket **S3**.

```
VM do sistema (PHP)                 EC2 do Minecraft                 S3
------------------                  -----------------                --------
aws ssm send-command  ───────────▶  tar -czf world.tar.gz
                                     aws s3 cp world.tar.gz  ──────▶  s3://bucket/
aws ssm get-command-invocation ◀──  (status do comando)
aws s3api head-object ◀───────────────────────────────────────────  (tamanho)
```

Toda a comunicação com a AWS é feita via **AWS CLI** (`shell_exec`), usando o
profile configurado em `MinecraftServer::AWS_PROFILE`.

## Componentes

| Arquivo | Papel |
|---|---|
| `app/service/minecraft/MinecraftBackupService.php` | **Serviço de backup**: toda a lógica de backup/SSM/S3 — empacotamento remoto, envio SSM, reconciliação de status pendente, presign/remoção no S3, política de backup automático (por uptime) e de retenção. |
| `app/control/Minecraft Server/MinecraftServer.php` | Controle da instância EC2 (ligar/desligar), sessões e custo, e **orquestração** das ações de backup (delega ao serviço). |
| `app/control/Minecraft Server/MinecraftBackupList.php` | Tela (ActiveRecord + datagrid) que lista os backups, com ações de **baixar** e **excluir** e botão **Fazer backup**. |
| `app/control/Minecraft Server/MinecraftInstanciaForm.php` | Cadastro da instância: caminho do mundo, bucket S3 e serviço systemd. |
| `app/model/Financas/MinecraftInstancia.php` | Model da configuração da instância. |
| `app/model/Financas/MinecraftBackup.php` | Model do histórico de backups. |
| `app/service/jobs/MinecraftBackupJob.php` | Job agendável (Adianti → Agendamentos) que chama o backup automático. |
| `app/service/jobs/MinecraftBackupCleanupJob.php` | Job agendável da limpeza de retenção (remove backups antigos). |

### Constantes relevantes

| Constante | Onde | Descrição |
|---|---|---|
| `INSTANCE_ID` | `MinecraftServer` | ID da instância EC2 do Minecraft. |
| `AWS_PROFILE` | `MinecraftServer` | Profile do AWS CLI usado pela VM do sistema. |
| `BACKUP_MIN_UPTIME` | `MinecraftBackupService` | Tempo mínimo (segundos) de instância online para o backup automático e intervalo mínimo entre backups. Padrão `7200` (2h). |
| `BACKUP_RETENTION_DAYS` | `MinecraftBackupService` | Prazo de retenção (dias). A limpeza remove backups mais antigos que isso, preservando o mais recente. Padrão `7`. |

## Banco de dados

Rodar na base `bolso`.

### `minecraft_instancia` (colunas de backup)

| Coluna | Descrição |
|---|---|
| `mundo_path` | Caminho absoluto do mundo na EC2, ex: `/opt/minecraft/world`. |
| `s3_bucket` | Destino no S3, ex: `meu-bucket/minecraft` (com ou sem `s3://`). |
| `servico_systemd` | (Opcional) serviço systemd parado durante o `tar` para backup consistente. |

Migração: `app/database/minecraft_instancia_alter_backup.sql`.

### `minecraft_backup` (histórico)

| Coluna | Descrição |
|---|---|
| `instance_id` | Instância de origem. |
| `command_id` | CommandId do SSM. |
| `nome` | Nome do arquivo, ex: `mc-world-20260810-1325.tar.gz`. |
| `s3_key` | Caminho completo no S3 (`s3://bucket/prefixo/arquivo`). |
| `tamanho_bytes` | Tamanho do arquivo no S3, em bytes. |
| `status` | `pendente` \| `sucesso` \| `erro`. |
| `automatico` | `0` = manual, `1` = disparado pelo job automático. |
| `mensagem` | Saída/erro do comando. |
| `iniciado_em` / `concluido_em` | Datas. |
| `excluido_em` | Soft delete: data em que o backup foi excluído (nulo = ativo). |
| `usuario_id` | Usuário que disparou (nulo quando automático). |

Criação: `app/database/minecraft_backup.sql`.
Migração (nome/tamanho): `app/database/minecraft_backup_alter_nome_tamanho.sql`.
Migração (origem/soft delete): `app/database/minecraft_backup_alter_soft_delete.sql`.

```bash
mysql bolso < app/database/minecraft_instancia_alter_backup.sql
mysql bolso < app/database/minecraft_backup.sql
mysql bolso < app/database/minecraft_backup_alter_nome_tamanho.sql
mysql bolso < app/database/minecraft_backup_alter_soft_delete.sql
```

## Permissões AWS (IAM)

São **duas identidades distintas** — não confundir:

### 1. Usuário do sistema (IAM *user* do profile `AWS_PROFILE`)

É quem a VM do sistema usa para comandar a EC2 e ler/baixar/excluir no S3.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "ControlarInstanciaEC2",
      "Effect": "Allow",
      "Action": ["ec2:DescribeInstances", "ec2:StartInstances", "ec2:StopInstances"],
      "Resource": "*"
    },
    {
      "Sid": "DispararBackupViaSSM",
      "Effect": "Allow",
      "Action": "ssm:SendCommand",
      "Resource": [
        "arn:aws:ec2:REGIAO:ACCOUNT_ID:instance/INSTANCE_ID",
        "arn:aws:ssm:REGIAO::document/AWS-RunShellScript"
      ]
    },
    {
      "Sid": "LerResultadoDoBackupSSM",
      "Effect": "Allow",
      "Action": "ssm:GetCommandInvocation",
      "Resource": "*"
    },
    {
      "Sid": "BaixarExcluirBackups",
      "Effect": "Allow",
      "Action": ["s3:GetObject", "s3:DeleteObject"],
      "Resource": "arn:aws:s3:::SEU-BUCKET/*"
    }
  ]
}
```

> `ec2:DescribeInstances` e `ssm:GetCommandInvocation` não aceitam restrição por
> recurso (usar `"*"`). O ARN do documento `AWS-RunShellScript` é público (sem
> `ACCOUNT_ID`).

### 2. Role da EC2 do Minecraft (instance profile)

É quem a própria EC2 usa para o agente SSM funcionar e para gravar no S3.

- Policy gerenciada **`AmazonSSMManagedInstanceCore`**.
- Inline com escrita no bucket:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "SubirBackupNoS3",
      "Effect": "Allow",
      "Action": "s3:PutObject",
      "Resource": "arn:aws:s3:::SEU-BUCKET/*"
    }
  ]
}
```

### Pré-requisitos na EC2 do Minecraft

- Agente SSM ativo (verificar `PingStatus: Online`):
  ```bash
  aws ssm describe-instance-information --profile PROFILE \
    --query "InstanceInformationList[?InstanceId=='INSTANCE_ID']"
  ```
- **AWS CLI instalado** dentro da EC2 (o script usa `aws s3 cp` lá dentro). Instale
  o build da arquitetura correta (`uname -m`): `x86_64` ou `aarch64` (ARM/Graviton).
  ```bash
  curl "https://awscli.amazonaws.com/awscli-exe-linux-aarch64.zip" -o /tmp/awscliv2.zip
  unzip -q /tmp/awscliv2.zip -d /tmp && sudo /tmp/aws/install
  ```

## Configuração no sistema

Tela **Minecraft → Server → Configurar instância**:

- **Caminho do mundo na EC2**: ex. `/opt/minecraft/world`.
- **Bucket/prefixo S3**: ex. `meu-bucket/minecraft`.
- **Serviço systemd** (opcional): se informado, é parado durante o `tar` e
  religado por um `trap EXIT` (mesmo em caso de falha), garantindo um backup
  consistente ao custo de uma breve indisponibilidade.

## Uso

### Backup manual

- **Minecraft → Backup** (ou botão no card do **Server**) → **Fazer backup**.
- O botão só funciona com a **instância ligada** (o SSM exige o agente ativo).
- O backup entra como `pendente`; o status/tamanho é atualizado pelo job
  `MinecraftBackupJob` (via `MinecraftServer::reconcile()`, a cada poucos minutos),
  que consulta o SSM e o S3. As telas **não** reconciliam mais no carregamento,
  para não segurar a página em chamadas AWS.

### Backup automático (baseado no tempo de sessão)

Como o servidor liga em horários aleatórios, o gatilho é o **tempo online**, não
um horário fixo. O job `MinecraftBackupJob::run()` chama
`MinecraftServer::onAutoBackup()`, que só dispara quando:

1. A instância está **ligada**;
2. Está online há **≥ `BACKUP_MIN_UPTIME`** (2h) — medido pela sessão aberta,
   cujo início é o *LaunchTime* real da instância;
3. O último backup não-falho também é mais antigo que esse intervalo.

Resultado: 1º backup ~2h após ligar e, seguindo online, a cada ~2h.

**Configurar via agendador do Adianti** (recomendado — grava o crontab sozinho):

1. **Administração → Agendamentos** → **Novo**.
2. **Método**: `MinecraftBackupJob::run`.
3. **Tipo**: *A cada 5 minutos*.
4. **Ativo**: Sim → Salvar.

Rodar a cada 5 min só melhora a precisão do marco das 2h; **não** gera backup a
cada 5 min. As mensagens de decisão aparecem em **Logs → Schedules**.

**Alternativa por cron manual** (se não usar o agendador):

```bash
*/30 * * * * cd /caminho/do/meu-bolso && php cmd.php "class=MinecraftServer&method=onAutoBackup" >> /var/log/mc-backup.log 2>&1
```

Também é possível disparar um backup imediato por linha de comando:

```bash
php cmd.php "class=MinecraftServer&method=onBackup"
```

### Origem (manual × automático)

A datagrid mostra a coluna **Origem**: *Automático* (disparado pelo job) ou
*Manual* (botão/CLI), conforme o campo `automatico` do registro.

### Limpeza automática (retenção)

Para não acumular arquivos no S3, o job `MinecraftBackupCleanupJob::run()` chama
`MinecraftServer::onCleanupBackups()`, que exclui (soft delete + remoção do S3)
todos os backups mais antigos que `BACKUP_RETENTION_DAYS` (7 dias), **preservando
sempre o mais recente** — assim nunca se fica sem nenhum backup, mesmo que o único
existente já seja antigo.

**Configurar via agendador do Adianti:**

1. **Administração → Agendamentos** → **Novo**.
2. **Método**: `MinecraftBackupCleanupJob::run`.
3. **Tipo**: *Uma vez por dia* (defina hora/minuto).
4. **Ativo**: Sim → Salvar.

Também disponível por linha de comando:

```bash
php cmd.php "class=MinecraftServer&method=onCleanupBackups"
```

### Baixar e excluir

Na tela **Backup**, cada linha concluída oferece:

- **Baixar**: gera uma URL pré-assinada do S3 (`aws s3 presign`, expira em ~5 min)
  e abre o download. Requer `s3:GetObject` no usuário do sistema.
- **Excluir** (*soft delete*): remove o objeto do S3 (`aws s3 rm`) e **marca** o
  registro como excluído (`excluido_em`), mantendo a linha no banco. A tela e a
  reconciliação ignoram registros excluídos, mas o **backup automático continua
  contando-os** na sua decisão — assim, excluir um backup recente não faz o job
  refazer um imediatamente. Se a remoção no S3 falhar, o registro é preservado
  (evita órfão). Requer `s3:DeleteObject`.

## Solução de problemas

| Sintoma | Causa provável / correção |
|---|---|
| `aws: not found` na saída do SSM | AWS CLI não instalado na EC2, ou fora do PATH do SSM. Instale em `/usr/local/bin`. |
| `Exec format error` ao instalar o CLI | Build de arquitetura errada; use `aarch64` em instâncias ARM/Graviton. |
| Backup fica `pendente` para sempre | Confirme que o job `MinecraftBackupJob` está agendado e rodando (é ele que reconcilia); verifique `ssm:GetCommandInvocation`. |
| "O servidor precisa estar ligado" | O SSM só executa com a instância `running`. |
| Download falha ao gerar link | Falta `s3:GetObject` no usuário do sistema. |
| Excluir falha na parte do S3 | Falta `s3:DeleteObject` no usuário do sistema. |
| Instância não aparece no SSM | Falta a role (`AmazonSSMManagedInstanceCore`) ou reiniciar o agente/instância. |
| Job automático não dispara | Confirme o crontab do Adianti (`crontab -l`) na VM do sistema. |
