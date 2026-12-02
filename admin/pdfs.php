<?php
// admin/pdfs.php — Régénération des PDF de participation (accord & cessions).
// Chaque ancien PDF est archivé dans uploads/pdfs/archives/ avant d'être remplacé.
// La date et l'IP de signature viennent de la base : elles ne changent pas.
require_once __DIR__ . '/../core/auth.php';
if (!is_admin()) {
    header('Location: results.php');
    exit;
}
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../includes/pdf_tools.php';

// Consultation d'un PDF stocké (le dossier uploads/pdfs/ est interdit en accès direct)
if (isset($_GET['view'])) {
    $st = $pdo->prepare("SELECT * FROM participants WHERE id = ?");
    $st->execute([(int) $_GET['view']]);
    $vp = $st->fetch(PDO::FETCH_ASSOC);
    $vpath = $vp ? get_participant_pdf_path($vp) : '';
    if (!$vp || !is_file($vpath)) {
        http_response_code(404);
        exit('PDF introuvable.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($vpath) . '"');
    header('Content-Length: ' . filesize($vpath));
    readfile($vpath);
    exit;
}

$messages = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    @set_time_limit(0);

    $ids = [];
    if (($_POST['action'] ?? '') === 'one') {
        $ids = [(int) ($_POST['participant_id'] ?? 0)];
    } elseif (($_POST['action'] ?? '') === 'all') {
        $ids = $pdo->query("SELECT id FROM participants WHERE is_verified = 1 AND (validation_status IS NULL OR validation_status != 'merged') ORDER BY id")
            ->fetchAll(PDO::FETCH_COLUMN);
    }
    $ok = 0;
    foreach ($ids as $id) {
        try {
            regenerate_participant_pdf($pdo, (int) $id);
            $ok++;
        } catch (Throwable $e) {
            error_log('[pdfs] ' . $e->getMessage());
            $messages[] = ['err', $e->getMessage()];
        }
    }
    if ($ok) {
        $messages[] = ['ok', "$ok PDF régénéré(s). Les anciennes versions sont archivées dans uploads/pdfs/archives/."];
    }
}

$participants = $pdo->query("SELECT p.*, (SELECT COUNT(*) FROM photos ph WHERE ph.participant_id = p.id) AS nb_photos
                             FROM participants p ORDER BY p.id ASC")->fetchAll(PDO::FETCH_ASSOC);

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="fr">

<head>
    <meta charset="UTF-8">
    <title>Administration - PDF de participation</title>
    <?php include __DIR__ . '/../includes/pwa_loader.php'; ?>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@700&family=Open+Sans:wght@400;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        body { font-family: 'Open Sans', sans-serif; }
        h1, h2, h3 { font-family: 'Montserrat', sans-serif; }
    </style>
</head>

<body class="bg-gray-100 pb-20">
    <header class="bg-[#0A2240] text-white py-5 px-6 shadow-lg sticky top-0 z-50 border-b border-[#1E3A5F]">
        <div class="w-full flex justify-between items-center">
            <h1 class="text-2xl font-bold tracking-tight">PDF de participation</h1>
            <a href="results.php" class="bg-white/10 hover:bg-white/20 border border-white/20 text-white font-semibold rounded-lg px-4 py-2 text-sm flex items-center gap-2 transition">
                <i class="fas fa-arrow-left"></i> Retour aux Résultats
            </a>
        </div>
    </header>

    <main class="container mx-auto p-4 max-w-5xl mt-6 space-y-6">
        <?php foreach ($messages as [$type, $text]): ?>
            <div class="p-3 rounded-lg border text-sm <?= $type === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-red-50 border-red-200 text-red-800' ?>">
                <?= h($text) ?>
            </div>
        <?php endforeach; ?>

        <section class="bg-white p-6 rounded-lg shadow-md">
            <div class="flex flex-wrap justify-between items-start gap-4 mb-4">
                <p class="text-sm text-gray-600 max-w-2xl">
                    Régénère l'accord de participation avec la mise en page corrigée (annexe A pré-remplie, titres complets) et les photos
                    actuelles du dossier, par exemple après une fusion. L'ancien PDF est archivé, la date et l'IP de signature d'origine sont conservées.
                    Les dossiers fusionnés gardent leur PDF d'origine.
                </p>
                <form method="POST" onsubmit="return confirm('Régénérer les PDF de tous les dossiers confirmés ? Les anciennes versions seront archivées.')">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="action" value="all">
                    <button class="bg-[#0A2240] hover:bg-[#FF9900] text-white font-bold px-4 py-2 rounded shadow text-sm"><i class="fas fa-sync mr-1"></i> Tout régénérer</button>
                </form>
            </div>

            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-gray-500 bg-gray-50">
                    <tr><th class="p-2 text-left">Dossier</th><th class="p-2 text-left">Photos</th><th class="p-2 text-left">PDF</th><th class="p-2"></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($participants as $p):
                        $path = get_participant_pdf_path($p);
                        $merged = ($p['validation_status'] ?? '') === 'merged';
                        ?>
                        <tr class="border-t border-gray-100">
                            <td class="p-2">
                                <span class="font-mono text-gray-500">n°<?= (int) $p['id'] ?></span>
                                <?= h(html_entity_decode(trim($p['firstname'] . ' ' . $p['lastname']), ENT_QUOTES, 'UTF-8')) ?>
                                <?php if ($merged): ?><span class="ml-1 text-[11px] bg-gray-200 text-gray-700 px-2 rounded">fusionné</span><?php endif; ?>
                                <?php if (empty($p['is_verified'])): ?><span class="ml-1 text-[11px] bg-amber-100 text-amber-800 px-2 rounded">e-mail non confirmé</span><?php endif; ?>
                            </td>
                            <td class="p-2"><?= (int) $p['nb_photos'] ?></td>
                            <td class="p-2 text-xs text-gray-500">
                                <?= is_file($path) ? 'mis à jour le ' . date('d/m/Y H:i', filemtime($path)) : '<span class="text-gray-400">aucun</span>' ?>
                            </td>
                            <td class="p-2 text-right">
                                <?php if (!$merged && (!empty($p['is_verified']) || is_file($path))): ?>
                                    <form method="POST" class="inline">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="action" value="one">
                                        <input type="hidden" name="participant_id" value="<?= (int) $p['id'] ?>">
                                        <button class="text-xs bg-white border border-gray-300 hover:bg-[#FF9900] hover:text-white text-gray-700 px-3 py-1 rounded"><i class="fas fa-sync mr-1"></i> Régénérer</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (is_file($path)): ?>
                                    <a href="pdfs.php?view=<?= (int) $p['id'] ?>" target="_blank" class="text-xs text-[#0A2240] underline ml-2">Voir</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    </main>
</body>

</html>
