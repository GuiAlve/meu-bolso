<?php
/**
 * MinecraftBackupJob
 *
 * Job agendável (Administração → Agendamentos) do backup automático do mundo
 * Minecraft. Idealmente configurado como "A cada 5 minutos": a decisão de fazer
 * ou não o backup é interna — só dispara com a instância online há >= 2h e
 * respeitando o intervalo mínimo entre backups (ver MinecraftServer::onAutoBackup).
 *
 * IMPORTANTE: este job também é o responsável por reconciliar o estado com a AWS
 * (sessões abertas/fechadas e backups pendentes) — as telas não fazem mais isso
 * no carregamento. Por isso ele deve rodar com frequência (a cada poucos minutos).
 */
class MinecraftBackupJob implements AdiantiJob
{
    public static function run()
    {
        MinecraftServer::onAutoBackup();
    }
}
