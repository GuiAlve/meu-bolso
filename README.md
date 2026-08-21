# Meu Bolso - Sistema de Controle de Finanças Pessoais

Um sistema de **controle de finanças pessoais** desenvolvido em [Adianti Framework](https://www.adianti.com.br/framework) com backend em **PHP** e banco de dados **MySQL**, hospedado na **Oracle Cloud**.  
Permite o gerenciamento de receitas, despesas e relatórios financeiros de forma simples e intuitiva.

Surgiu para substituir a minha planilha de gastos, que não podia ser acessada tão facilmente quanto um sistema web.

---

## 🚀 Funcionalidades

- Cadastro de receitas e despesas
- Classificação por categorias
- Relatórios de saldo consolidado
- Filtros por período
- Painel com gráficos
- Multiusuário (login e permissões)
  
---

## 🛠️ Tecnologias utilizadas

- **PHP 8.1** + [Adianti Framework](https://www.adianti.com.br/framework)
- **MySQL** como banco de dados
- **Bootstrap** (interface padrão do Adianti)
- **Oracle Cloud** para hospedagem

<img width="1591" height="720" alt="1" src="https://github.com/user-attachments/assets/e0ec118c-b964-4554-8f99-ffe9a6388ca6" />
<img width="1565" height="698" alt="2" src="https://github.com/user-attachments/assets/3423e319-ac53-4e0f-a1b3-83901eb1bd61" />
<img width="1583" height="730" alt="3" src="https://github.com/user-attachments/assets/e0549dc8-b6a9-44c8-9dd6-305b5b63c955" />

---

## 🎮 Módulo Minecraft Server

Além das finanças, o sistema conta com um **painel de administração de um servidor de Minecraft *on-demand*** hospedado numa instância **EC2 da AWS**. A ideia é manter o servidor barato: a máquina só fica ligada quando alguém vai jogar, e todo o uso é medido, backupeado e transformado em custo.

### Funcionalidades

- **Liga / desliga / reinicia** a instância EC2 direto pela interface web
- **Histórico de sessões** com duração e **custo estimado (US$)** por sessão, com totalizadores por período
- **Backup do mundo** para o **S3** — manual e **automático** (disparado por tempo de uptime, não por horário fixo)
- **Retenção automática** de backups (remove os antigos, preserva sempre o mais recente) com *soft delete*
- **Download** de backup via URL pré-assinada (presign) do S3
- **Dashboard de estatísticas** vitalícias dos jogadores (blocos minerados, distância, mortes, etc.), com **ranking e pódio**

### Arquitetura

O app PHP roda na **Oracle Cloud**, *fora* da AWS. Toda a comunicação com a AWS é feita via **AWS CLI**, e os backups rodam **dentro** da própria EC2 via **SSM Run Command** (o app nunca toca o disco do servidor de jogo):

```
App PHP (Oracle Cloud)  ⇄  AWS CLI  ⇄  EC2 / S3 / SSM
```

Alguns pontos de destaque:

- **Reconciliação de estado**: as sessões são derivadas do estado real da EC2 (`describe-instances`), não apenas dos cliques — abre/fecha sessões mesmo quando a instância é ligada/desligada pelo console da AWS.
- **Backup consistente**: o script remoto para o serviço `systemd` durante o `tar` e usa `trap ... EXIT` para garantir que o servidor volte a subir mesmo se o backup falhar.
- **Limite do SSM**: a coleta de estatísticas é comprimida (gzip + base64) dentro da EC2 para caber no limite de saída do SSM e descomprimida no PHP.

### Setup

1. Configurar `INSTANCE_ID` e `AWS_PROFILE` em `app/control/Minecraft Server/MinecraftServer.php`
2. Rodar as migrações de banco em `app/database/minecraft_*.sql`
3. Configurar as permissões IAM (usuário do sistema para EC2/S3/SSM + role da instância para o S3)
4. Agendar os jobs `MinecraftBackupJob` (backup automático) e `MinecraftBackupCleanupJob` (limpeza de retenção) via cron
5. Detalhes completos em [`docs/backup-minecraft.md`](docs/backup-minecraft.md)


