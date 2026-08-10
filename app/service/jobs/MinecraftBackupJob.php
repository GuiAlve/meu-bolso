<?php
/**
 * MinecraftBackupJob
 *
 * Job agendável (Administração → Agendamentos) do backup automático do mundo
 * Minecraft. Idealmente configurado como "A cada 5 minutos": a decisão de fazer
 * ou não o backup é interna — só dispara com a instância online há >= 2h e
 * respeitando o intervalo mínimo entre backups (ver MinecraftServer::onAutoBackup).
 */
class MinecraftBackupJob implements AdiantiJob
{
    public static function run()
    {
        MinecraftServer::onAutoBackup();
    }
}
