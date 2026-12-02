<?php
/**
 * backup.php — Instantanés de la base SQLite conservés sur le serveur.
 *
 * Les copies sont écrites dans data/backups/ (dossier interdit au web par
 * data/.htaccess). Utilisé avant toute opération qui modifie des dossiers
 * de candidature (fusion, etc.) et depuis la page de sauvegarde admin.
 */

const BACKUP_DIR = __DIR__ . '/../data/backups/';

/**
 * Crée une copie cohérente de data/concours.db et retourne son chemin,
 * ou null en cas d'échec. $label sert à nommer le fichier.
 */
function db_snapshot(PDO $pdo, string $label = 'manuel'): ?string
{
    if (!is_dir(BACKUP_DIR) && !@mkdir(BACKUP_DIR, 0755, true)) {
        error_log('[backup] impossible de créer ' . BACKUP_DIR);
        return null;
    }
    $ht = BACKUP_DIR . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n");
    }

    $label = preg_replace('/[^a-z0-9_-]+/i', '_', $label) ?: 'manuel';
    $dest = BACKUP_DIR . 'concours_' . date('Y-m-d_His') . '_' . $label . '.db';

    // 1. VACUUM INTO : copie transactionnelle et compacte (SQLite >= 3.27)
    try {
        $pdo->exec('VACUUM INTO ' . $pdo->quote($dest));
        if (is_file($dest) && filesize($dest) > 0) {
            return $dest;
        }
    } catch (Exception $e) {
        error_log('[backup] VACUUM INTO: ' . $e->getMessage());
    }

    // 2. Repli : rapatrier le WAL puis copier le fichier
    try {
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    } catch (Exception $e) {
        error_log('[backup] checkpoint: ' . $e->getMessage());
    }
    $src = __DIR__ . '/../data/concours.db';
    if (is_file($src) && @copy($src, $dest)) {
        return $dest;
    }
    return null;
}

/** Liste des instantanés serveur, du plus récent au plus ancien. */
function db_snapshots(): array
{
    $files = glob(BACKUP_DIR . 'concours_*.db') ?: [];
    usort($files, function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });
    return $files;
}
