<?php
// jury/rotate_photo.php
// Fait pivoter de 90° les versions d'affichage d'une photo (display_4k + vignette).
// L'ORIGINAL (photos/originals/) et la base de données ne sont JAMAIS modifiés :
// seules les copies dérivées sont réécrites, après sauvegarde de leur version
// d'avant la première rotation dans photos/rotation_backup/.
require_once __DIR__ . '/../core/auth.php';
require_jury(true); // 403 JSON si non authentifié
require_once __DIR__ . '/../core/db.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Méthode non autorisée']);
    exit;
}
csrf_check();

$photoId = intval($_POST['photo_id'] ?? 0);
$direction = (string) ($_POST['direction'] ?? '');
// imagerotate() tourne dans le sens anti-horaire pour un angle positif
$angles = ['cw' => 270, 'ccw' => 90];

if ($photoId <= 0 || !isset($angles[$direction])) {
    echo json_encode(['status' => 'error', 'message' => 'Requête invalide']);
    exit;
}

if (!function_exists('imagerotate')) {
    echo json_encode(['status' => 'error', 'message' => 'Extension GD indisponible sur le serveur']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT filename_4k, filename_thumb FROM photos WHERE id = ?");
    $stmt->execute([$photoId]);
    $photo = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log('[rotate_photo] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'Erreur interne']);
    exit;
}

if (!$photo) {
    echo json_encode(['status' => 'error', 'message' => 'Photo introuvable']);
    exit;
}

@ini_set('memory_limit', '256M');
@set_time_limit(60);

/**
 * Pivote un JPEG dérivé : écriture dans un fichier temporaire puis rename()
 * atomique, pour ne jamais laisser une image tronquée en cas d'échec.
 */
function rotate_derived_jpeg(string $path, int $angle, string $backupDir): bool
{
    if (!is_file($path)) {
        return false;
    }
    // Copie de sauvegarde de la version d'avant la PREMIÈRE rotation (jamais écrasée ensuite)
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true)) {
        return false;
    }
    $backup = $backupDir . basename($path);
    if (!is_file($backup) && !@copy($path, $backup)) {
        return false; // pas de rotation sans copie de sauvegarde
    }
    $src = @imagecreatefromstring((string) file_get_contents($path));
    if (!$src) {
        return false;
    }
    $rotated = imagerotate($src, $angle, 0);
    imagedestroy($src);
    if (!$rotated) {
        return false;
    }
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    $ok = imagejpeg($rotated, $tmp, 88);
    imagedestroy($rotated);
    if (!$ok || !@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    clearstatcache(true, $path);
    return true;
}

$angle = $angles[$direction];
$baseDir = __DIR__ . '/../photos/';
$result = ['status' => 'success'];
$v = time();

$file4k = basename((string) $photo['filename_4k']);
$fileThumb = basename((string) $photo['filename_thumb']);

// Copies d'avant rotation : photos/rotation_backup/ (accès web interdit)
$backupRoot = $baseDir . 'rotation_backup/';
if (!is_dir($backupRoot)) {
    @mkdir($backupRoot, 0755, true);
}
if (is_dir($backupRoot) && !is_file($backupRoot . '.htaccess')) {
    @file_put_contents($backupRoot . '.htaccess', "Require all denied\n");
}

$done4k = $file4k !== '' && rotate_derived_jpeg($baseDir . 'display_4k/' . $file4k, $angle, $backupRoot . 'display_4k/');
$doneThumb = $fileThumb !== '' && rotate_derived_jpeg($baseDir . 'thumbs/' . $fileThumb, $angle, $backupRoot . 'thumbs/');

if (!$done4k && !$doneThumb) {
    echo json_encode(['status' => 'error', 'message' => 'Impossible de faire pivoter cette image']);
    exit;
}

if ($doneThumb) {
    $result['thumb'] = '../photos/thumbs/' . rawurlencode($fileThumb) . '?v=' . $v;
}
if ($done4k) {
    $result['large'] = '../photos/display_4k/' . rawurlencode($file4k) . '?v=' . $v;
}

echo json_encode($result);
