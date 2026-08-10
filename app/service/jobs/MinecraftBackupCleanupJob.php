<?php
/**
 * MinecraftBackupCleanupJob
 *
 * Job agendável (Administração → Agendamentos) da limpeza de retenção dos
 * backups do mundo Minecraft. Idealmente configurado como "Uma vez por dia":
 * exclui os backups mais antigos que MinecraftServer::BACKUP_RETENTION_DAYS,
 * preservando sempre o mais recente (ver MinecraftServer::onCleanupBackups).
 */
class MinecraftBackupCleanupJob implements AdiantiJob
{
    public static function run()
    {
        MinecraftServer::onCleanupBackups();
    }
}
