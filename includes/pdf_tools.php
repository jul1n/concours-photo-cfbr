<?php
// includes/pdf_tools.php — Régénération des PDF de participation.
// L'ancien PDF n'est jamais écrasé : il est d'abord archivé dans uploads/pdfs/archives/.
require_once __DIR__ . '/../core/auth.php'; // get_participant_pdf_path()
require_once __DIR__ . '/PDFGenerator.php';

/**
 * Régénère le PDF d'un dossier à partir de la base (photos actuelles du dossier).
 * Retourne le chemin du nouveau PDF. Lève une exception en cas d'échec.
 */
function regenerate_participant_pdf(PDO $pdo, int $participantId): string
{
    $st = $pdo->prepare("SELECT * FROM participants WHERE id = ?");
    $st->execute([$participantId]);
    $participant = $st->fetch(PDO::FETCH_ASSOC);
    if (!$participant) {
        throw new RuntimeException("Dossier n°$participantId introuvable.");
    }
    if (($participant['validation_status'] ?? '') === 'merged') {
        throw new RuntimeException("Le dossier n°$participantId a été fusionné : son PDF d'origine est conservé tel quel.");
    }

    $st = $pdo->prepare("SELECT * FROM photos WHERE participant_id = ? ORDER BY id ASC");
    $st->execute([$participantId]);
    $photos = $st->fetchAll(PDO::FETCH_ASSOC);

    $pdfDir = __DIR__ . '/../uploads/pdfs/';
    if (!is_dir($pdfDir) && !@mkdir($pdfDir, 0755, true)) {
        throw new RuntimeException("Impossible de créer le dossier des PDF.");
    }
    $pdfPath = get_participant_pdf_path($participant);
    if (empty($participant['is_verified']) && !is_file($pdfPath)) {
        throw new RuntimeException("Le dossier n°$participantId n'a pas encore confirmé son e-mail : son PDF sera créé à la confirmation.");
    }

    $content = PDFGenerator::generateForParticipant($participant, $photos, 'S');
    if (!is_string($content) || strncmp($content, '%PDF', 4) !== 0) {
        throw new RuntimeException("La génération du PDF n°$participantId a échoué.");
    }

    // Archive de l'ancienne version avant remplacement
    if (is_file($pdfPath)) {
        $archiveDir = $pdfDir . 'archives/';
        if (!is_dir($archiveDir) && !@mkdir($archiveDir, 0755, true)) {
            throw new RuntimeException("Impossible d'archiver l'ancien PDF : régénération annulée.");
        }
        $archive = $archiveDir . pathinfo($pdfPath, PATHINFO_FILENAME) . '_avant_' . date('Y-m-d_His') . '.pdf';
        if (!@copy($pdfPath, $archive)) {
            throw new RuntimeException("Impossible d'archiver l'ancien PDF : régénération annulée.");
        }
    }

    $tmp = $pdfPath . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $pdfPath)) {
        @unlink($tmp);
        throw new RuntimeException("Impossible d'écrire le PDF n°$participantId.");
    }
    return $pdfPath;
}
