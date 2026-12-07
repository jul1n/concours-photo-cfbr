<?php
// admin/merge.php
// Fusion des candidatures envoyées en plusieurs fois par une même personne.
//
// Principes de sécurité des données :
//  - une copie de la base est faite sur le serveur (data/backups/) AVANT chaque fusion ou annulation ;
//  - aucune ligne n'est supprimée : les photos sont rattachées au dossier principal et
//    le dossier secondaire passe au statut 'merged' (il garde sa signature, son PDF, son jeton) ;
//  - chaque fusion est journalisée (table merge_log) et peut être annulée ;
//  - les votes du jury sont liés aux photos, ils sont donc conservés.
require_once __DIR__ . '/../core/auth.php';
if (!is_admin()) {
    header('Location: results.php');
    exit;
}
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/backup.php';
require_once __DIR__ . '/../includes/pdf_tools.php';

$pdo->exec("CREATE TABLE IF NOT EXISTS merge_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target_id INTEGER NOT NULL,
    source_id INTEGER NOT NULL,
    target_prev_status TEXT,
    source_prev_status TEXT,
    photos_json TEXT,
    snapshot_file TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    undone_at DATETIME
)");

$statusLabels = [
    'pending' => ['En qualification', 'bg-amber-100 text-amber-800'],
    'approved' => ['Validé (étape 1)', 'bg-emerald-100 text-emerald-800'],
    'pre_rejected' => ['Pré-rejeté', 'bg-orange-100 text-orange-800'],
    'rejected' => ['Exclu', 'bg-red-100 text-red-800'],
    'merged' => ['Fusionné', 'bg-gray-200 text-gray-700'],
];
$photoStatusLabels = ['pending' => 'à qualifier', 'approved' => 'validée', 'rejected' => 'rejetée'];

$messages = [];

function participant(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT * FROM participants WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Fusionne $sourceIds dans $targetId. Lève une exception en cas de problème. */
function merge_participants(PDO $pdo, int $targetId, array $sourceIds, string $photoMode): string
{
    $target = participant($pdo, $targetId);
    if (!$target || $target['validation_status'] === 'merged') {
        throw new RuntimeException("Dossier principal n°$targetId introuvable ou déjà fusionné.");
    }
    $sourceIds = array_values(array_unique(array_filter(array_map('intval', $sourceIds), function ($id) use ($targetId) {
        return $id > 0 && $id !== $targetId;
    })));
    if (!$sourceIds) {
        throw new RuntimeException("Aucun dossier à fusionner n'a été sélectionné.");
    }
    foreach ($sourceIds as $sid) {
        $s = participant($pdo, $sid);
        if (!$s || $s['validation_status'] === 'merged') {
            throw new RuntimeException("Dossier n°$sid introuvable ou déjà fusionné.");
        }
    }

    $snapshot = db_snapshot($pdo, 'avant_fusion_' . $targetId);
    if (!$snapshot) {
        throw new RuntimeException("Sauvegarde de la base impossible : fusion annulée par précaution.");
    }

    $pdo->beginTransaction();
    try {
        $targetPrev = $target['validation_status'];
        $moved = 0;
        foreach ($sourceIds as $sid) {
            $s = participant($pdo, $sid);
            $st = $pdo->prepare("SELECT id, status FROM photos WHERE participant_id = ?");
            $st->execute([$sid]);
            $photos = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ph) {
                $photos[(int) $ph['id']] = $ph['status'];
            }
            $pdo->prepare("UPDATE photos SET participant_id = ? WHERE participant_id = ?")->execute([$targetId, $sid]);
            $pdo->prepare("UPDATE participants SET validation_status = 'merged' WHERE id = ?")->execute([$sid]);
            $pdo->prepare("INSERT INTO merge_log (target_id, source_id, target_prev_status, source_prev_status, photos_json, snapshot_file)
                           VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$targetId, $sid, $targetPrev, $s['validation_status'], json_encode($photos), basename($snapshot)]);
            $moved += count($photos);
        }

        $note = '';
        // Dossier principal déjà validé à l'étape 1 : traiter les photos ajoutées non qualifiées
        if ($targetPrev === 'approved') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM photos WHERE participant_id = ? AND (status IS NULL OR status = 'pending')");
            $st->execute([$targetId]);
            $pendingCount = (int) $st->fetchColumn();
            if ($pendingCount > 0) {
                if ($photoMode === 'approve') {
                    $pdo->prepare("UPDATE photos SET status = 'approved' WHERE participant_id = ? AND (status IS NULL OR status = 'pending')")
                        ->execute([$targetId]);
                    $note = " $pendingCount photo(s) ajoutée(s) validée(s) directement : elles sont visibles en Notation.";
                } else {
                    $pdo->prepare("UPDATE participants SET validation_status = 'pending' WHERE id = ?")->execute([$targetId]);
                    $note = " Le dossier repasse en Qualification pour que le jury valide les $pendingCount photo(s) ajoutée(s) (les notes déjà données sont conservées).";
                }
            }
        }

        $pdo->commit();
        return "Fusion effectuée : $moved photo(s) rattachée(s) au dossier n°$targetId." . $note
            . " Sauvegarde préalable : " . basename($snapshot) . '.';
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Annule une fusion journalisée. */
function undo_merge(PDO $pdo, int $logId): string
{
    $st = $pdo->prepare("SELECT * FROM merge_log WHERE id = ? AND undone_at IS NULL");
    $st->execute([$logId]);
    $log = $st->fetch(PDO::FETCH_ASSOC);
    if (!$log) {
        throw new RuntimeException("Fusion introuvable ou déjà annulée.");
    }
    $snapshot = db_snapshot($pdo, 'avant_annulation_' . $logId);
    if (!$snapshot) {
        throw new RuntimeException("Sauvegarde de la base impossible : annulation interrompue par précaution.");
    }

    $pdo->beginTransaction();
    try {
        $photos = json_decode((string) $log['photos_json'], true) ?: [];
        $up = $pdo->prepare("UPDATE photos SET participant_id = ?, status = ? WHERE id = ? AND participant_id = ?");
        foreach ($photos as $photoId => $prevStatus) {
            $up->execute([(int) $log['source_id'], $prevStatus, (int) $photoId, (int) $log['target_id']]);
        }
        $pdo->prepare("UPDATE participants SET validation_status = ? WHERE id = ?")
            ->execute([$log['source_prev_status'] ?: 'pending', (int) $log['source_id']]);

        // Statut du dossier principal : on ne le restaure que s'il n'a plus aucune autre fusion active
        $st = $pdo->prepare("SELECT COUNT(*) FROM merge_log WHERE target_id = ? AND undone_at IS NULL AND id != ?");
        $st->execute([(int) $log['target_id'], $logId]);
        if ((int) $st->fetchColumn() === 0 && $log['target_prev_status']) {
            $pdo->prepare("UPDATE participants SET validation_status = ? WHERE id = ?")
                ->execute([$log['target_prev_status'], (int) $log['target_id']]);
        }

        $pdo->prepare("UPDATE merge_log SET undone_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$logId]);
        $pdo->commit();
        return "Fusion annulée : le dossier n°{$log['source_id']} a retrouvé ses photos et son statut. Sauvegarde préalable : " . basename($snapshot) . '.';
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'snapshot') {
            $file = db_snapshot($pdo, 'manuel');
            $messages[] = $file
                ? ['ok', 'Sauvegarde créée sur le serveur : ' . basename($file)]
                : ['err', 'La sauvegarde a échoué (droits d\'écriture sur data/backups/ ?).'];
        } elseif ($action === 'merge') {
            $targetId = (int) ($_POST['target_id'] ?? 0);
            $sources = $_POST['source_ids'] ?? [];
            if (is_string($sources)) {
                $sources = preg_split('/[^0-9]+/', $sources, -1, PREG_SPLIT_NO_EMPTY);
            }
            $mode = ($_POST['photo_mode'] ?? '') === 'approve' ? 'approve' : 'requalify';
            $messages[] = ['ok', merge_participants($pdo, $targetId, (array) $sources, $mode)];
            // PDF du dossier principal mis à jour avec toutes les photos (les PDF des envois fusionnés restent intacts)
            try {
                regenerate_participant_pdf($pdo, $targetId);
                $messages[] = ['ok', "PDF du dossier n°$targetId régénéré avec toutes ses photos (ancienne version archivée)."];
            } catch (Throwable $e) {
                $messages[] = ['err', 'PDF non régénéré : ' . $e->getMessage()];
            }
        } elseif ($action === 'undo') {
            $logId = (int) ($_POST['log_id'] ?? 0);
            $stLog = $pdo->prepare("SELECT target_id FROM merge_log WHERE id = ?");
            $stLog->execute([$logId]);
            $undoTarget = (int) $stLog->fetchColumn();
            $messages[] = ['ok', undo_merge($pdo, $logId)];
            if ($undoTarget) {
                try {
                    regenerate_participant_pdf($pdo, $undoTarget);
                } catch (Throwable $e) {
                    $messages[] = ['err', 'PDF du dossier principal non régénéré : ' . $e->getMessage()];
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[merge] ' . $e->getMessage());
        $messages[] = ['err', $e->getMessage()];
    }
}

// --- Données d'affichage ---------------------------------------------------
$participants = $pdo->query("SELECT * FROM participants WHERE validation_status IS NULL OR validation_status != 'merged' ORDER BY id ASC")
    ->fetchAll(PDO::FETCH_ASSOC);
$photosBy = [];
foreach ($pdo->query("SELECT id, participant_id, filename_thumb, title, status FROM photos ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $ph) {
    $photosBy[(int) $ph['participant_id']][] = $ph;
}

// Regroupement des doublons : même e-mail, ou même prénom + nom
$groups = [];
$byKey = [];
foreach ($participants as $p) {
    $keys = [];
    $email = strtolower(trim((string) $p['email']));
    if ($email !== '') {
        $keys[] = 'e:' . $email;
    }
    $name = strtolower(trim(($p['firstname'] ?? '') . ' ' . ($p['lastname'] ?? '')));
    if ($name !== '') {
        $keys[] = 'n:' . $name;
    }
    foreach ($keys as $k) {
        $byKey[$k][] = (int) $p['id'];
    }
}
// Union des groupes qui partagent un e-mail ou un nom
$parent = [];
$find = function ($x) use (&$parent, &$find) {
    if (!isset($parent[$x]) || $parent[$x] === $x) {
        return $parent[$x] = $x;
    }
    return $parent[$x] = $find($parent[$x]);
};
foreach ($byKey as $ids) {
    if (count($ids) < 2) {
        continue;
    }
    foreach ($ids as $id) {
        $parent[$id] = $parent[$id] ?? $id;
        $parent[$find($id)] = $find($ids[0]);
    }
}
$pById = [];
foreach ($participants as $p) {
    $pById[(int) $p['id']] = $p;
}
foreach (array_keys($parent) as $id) {
    $groups[$find($id)][] = $id;
}
$groups = array_filter($groups, function ($g) {
    return count($g) > 1;
});

/** Dossier principal suggéré : validé > vérifié par e-mail > le plus ancien. */
function suggested_target(array $ids, array $pById): int
{
    usort($ids, function ($a, $b) use ($pById) {
        $score = function ($p) {
            return (($p['validation_status'] ?? '') === 'approved' ? 100 : 0) + (!empty($p['is_verified']) ? 10 : 0);
        };
        return [$score($pById[$b]), $a] <=> [$score($pById[$a]), $b];
    });
    return $ids[0];
}

$logs = $pdo->query("SELECT * FROM merge_log ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
$snapshots = array_slice(db_snapshots(), 0, 15);

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function pname(array $p): string
{
    return trim(($p['firstname'] ?? '') . ' ' . ($p['lastname'] ?? '')) ?: ($p['name'] ?? 'Inconnu');
}
?>
<!DOCTYPE html>
<html lang="fr">

<head>
    <meta charset="UTF-8">
    <title>Administration - Fusion des candidatures</title>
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
            <h1 class="text-2xl font-bold tracking-tight">Fusion des candidatures</h1>
            <a href="results.php" class="bg-white/10 hover:bg-white/20 border border-white/20 text-white font-semibold rounded-lg px-4 py-2 text-sm flex items-center gap-2 transition">
                <i class="fas fa-arrow-left"></i> Retour aux Résultats
            </a>
        </div>
    </header>

    <main class="container mx-auto p-4 max-w-6xl mt-6 space-y-6">

        <?php foreach ($messages as [$type, $text]): ?>
            <div class="p-4 rounded-lg border <?= $type === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-red-50 border-red-200 text-red-800' ?>">
                <i class="fas <?= $type === 'ok' ? 'fa-check-circle' : 'fa-exclamation-triangle' ?> mr-2"></i><?= h($text) ?>
            </div>
        <?php endforeach; ?>

        <!-- Sauvegardes -->
        <section class="bg-white p-6 rounded-lg shadow-md">
            <div class="flex flex-wrap justify-between items-start gap-4">
                <div>
                    <h2 class="text-lg font-bold text-[#0A2240]"><i class="fas fa-shield-alt mr-2 text-emerald-600"></i>Sauvegardes</h2>
                    <p class="text-sm text-gray-500 mt-1">Une copie de la base est créée automatiquement sur le serveur avant chaque fusion et chaque annulation.
                        Pour une copie complète sur votre ordinateur (base + photos + PDF), utilisez la sauvegarde ZIP.</p>
                </div>
                <div class="flex gap-2">
                    <form method="POST">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="snapshot">
                        <button class="bg-slate-700 hover:bg-slate-800 text-white text-sm font-semibold px-4 py-2 rounded shadow"><i class="fas fa-database mr-1"></i> Copie serveur maintenant</button>
                    </form>
                    <a href="backup_all.php" target="_blank" class="bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold px-4 py-2 rounded shadow"><i class="fas fa-download mr-1"></i> Télécharger le ZIP complet</a>
                </div>
            </div>
            <?php if ($snapshots): ?>
                <details class="mt-3 text-xs text-gray-600">
                    <summary class="cursor-pointer font-semibold">Copies présentes sur le serveur (data/backups/)</summary>
                    <ul class="mt-2 space-y-1 font-mono">
                        <?php foreach ($snapshots as $f): ?>
                            <li><?= h(basename($f)) ?> — <?= round(filesize($f) / 1024) ?> Ko</li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        </section>

        <!-- Doublons détectés -->
        <section class="bg-white p-6 rounded-lg shadow-md">
            <h2 class="text-lg font-bold text-[#0A2240] mb-1"><i class="fas fa-object-group mr-2 text-[#FF9900]"></i>Doublons détectés (<?= count($groups) ?>)</h2>
            <p class="text-sm text-gray-500 mb-4">Dossiers ayant le même e-mail ou les mêmes prénom et nom. Choisissez le dossier principal (●) et cochez ceux dont les photos doivent y être rattachées.</p>

            <?php if (!$groups): ?>
                <p class="text-gray-500 italic">Aucun doublon détecté.</p>
            <?php endif; ?>

            <div class="space-y-6">
                <?php foreach ($groups as $gid => $ids):
                    sort($ids);
                    $suggest = suggested_target($ids, $pById);
                    $total = 0;
                    foreach ($ids as $id) {
                        $total += count($photosBy[$id] ?? []);
                    }
                    ?>
                    <form method="POST" class="border border-gray-200 rounded-lg overflow-hidden"
                        onsubmit="return confirm('Confirmer la fusion ? Une copie de la base sera faite avant, et l\'opération pourra être annulée.')">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="merge">
                        <table class="w-full text-sm">
                            <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="p-2 text-center">Principal</th>
                                    <th class="p-2 text-center">Fusionner</th>
                                    <th class="p-2 text-left">Dossier</th>
                                    <th class="p-2 text-left">Statut</th>
                                    <th class="p-2 text-left">Photos</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ids as $id):
                                    $p = $pById[$id];
                                    [$label, $cls] = $statusLabels[$p['validation_status'] ?? 'pending'] ?? [$p['validation_status'], 'bg-gray-100 text-gray-700'];
                                    ?>
                                    <tr class="border-t border-gray-100 align-top">
                                        <td class="p-2 text-center"><input type="radio" name="target_id" value="<?= $id ?>" <?= $id === $suggest ? 'checked' : '' ?> required></td>
                                        <td class="p-2 text-center"><input type="checkbox" name="source_ids[]" value="<?= $id ?>" <?= $id !== $suggest ? 'checked' : '' ?>></td>
                                        <td class="p-2">
                                            <div class="font-bold text-[#0A2240]">n°<?= $id ?> — <?= h(pname($p)) ?></div>
                                            <div class="text-xs text-gray-500"><?= h($p['email']) ?></div>
                                            <div class="text-[11px] text-gray-400">Déposé le <?= h($p['created_at']) ?> · <?= !empty($p['is_verified']) ? 'e-mail confirmé' : '<span class="text-red-500">e-mail non confirmé</span>' ?></div>
                                        </td>
                                        <td class="p-2"><span class="text-[11px] font-semibold px-2 py-0.5 rounded <?= $cls ?>"><?= h($label) ?></span></td>
                                        <td class="p-2">
                                            <div class="flex flex-wrap gap-1">
                                                <?php foreach ($photosBy[$id] ?? [] as $ph): ?>
                                                    <img src="../photos/thumbs/<?= h(rawurlencode((string) $ph['filename_thumb'])) ?>" title="<?= h(html_entity_decode((string) $ph['title'], ENT_QUOTES, 'UTF-8') . ' — ' . ($photoStatusLabels[$ph['status']] ?? $ph['status'])) ?>"
                                                        class="w-12 h-12 object-cover rounded border <?= $ph['status'] === 'approved' ? 'border-emerald-400' : ($ph['status'] === 'rejected' ? 'border-red-400 opacity-50' : 'border-gray-300') ?>">
                                                <?php endforeach; ?>
                                                <?php if (empty($photosBy[$id])): ?><span class="text-xs text-gray-400 italic">aucune</span><?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div class="bg-gray-50 p-3 border-t border-gray-200 flex flex-wrap items-center justify-between gap-3 text-xs">
                            <div class="space-y-1">
                                <?php if ($total > 5): ?>
                                    <div class="text-red-600 font-bold"><i class="fas fa-exclamation-triangle mr-1"></i><?= $total ?> photos au total (le règlement en autorise 5) : le jury pourra rejeter les photos en trop en Qualification.</div>
                                <?php endif; ?>
                                <div class="text-gray-600 font-semibold">Si le dossier principal est déjà validé (étape 1), les photos ajoutées non qualifiées :</div>
                                <label class="block"><input type="radio" name="photo_mode" value="requalify" checked> renvoient le dossier en Qualification pour validation par le jury (notes déjà données conservées)</label>
                                <label class="block"><input type="radio" name="photo_mode" value="approve"> sont validées directement et passent en Notation</label>
                            </div>
                            <button class="bg-[#0A2240] hover:bg-[#FF9900] text-white font-bold px-4 py-2 rounded shadow"><i class="fas fa-object-group mr-1"></i> Fusionner</button>
                        </div>
                    </form>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Fusion manuelle -->
        <section class="bg-white p-6 rounded-lg shadow-md">
            <h2 class="text-lg font-bold text-[#0A2240] mb-1"><i class="fas fa-hand-pointer mr-2 text-[#FF9900]"></i>Fusion manuelle</h2>
            <p class="text-sm text-gray-500 mb-4">Si les dossiers ne sont pas détectés (adresse e-mail différente, faute de frappe…), indiquez leurs numéros.</p>
            <form method="POST" class="flex flex-wrap items-end gap-3 text-sm"
                onsubmit="return confirm('Confirmer la fusion ? Une copie de la base sera faite avant, et l\'opération pourra être annulée.')">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="merge">
                <label>N° du dossier principal<br><input type="number" name="target_id" min="1" required class="border rounded p-2 w-40"></label>
                <label>N° des dossiers à rattacher (séparés par des virgules)<br><input type="text" name="source_ids" required placeholder="ex : 12, 15" class="border rounded p-2 w-64"></label>
                <label class="text-xs">Si le principal est déjà validé :<br>
                    <select name="photo_mode" class="border rounded p-2">
                        <option value="requalify">renvoyer en Qualification</option>
                        <option value="approve">valider directement les photos ajoutées</option>
                    </select>
                </label>
                <button class="bg-[#0A2240] hover:bg-[#FF9900] text-white font-bold px-4 py-2 rounded shadow">Fusionner</button>
            </form>
            <details class="mt-4 text-xs text-gray-600">
                <summary class="cursor-pointer font-semibold">Liste de tous les dossiers</summary>
                <table class="mt-2 w-full">
                    <?php foreach ($participants as $p): ?>
                        <tr class="border-t border-gray-100">
                            <td class="py-1 pr-2 font-mono">n°<?= (int) $p['id'] ?></td>
                            <td class="py-1 pr-2"><?= h(pname($p)) ?></td>
                            <td class="py-1 pr-2"><?= h($p['email']) ?></td>
                            <td class="py-1 pr-2"><?= h($statusLabels[$p['validation_status'] ?? 'pending'][0] ?? $p['validation_status']) ?></td>
                            <td class="py-1"><?= count($photosBy[(int) $p['id']] ?? []) ?> photo(s)</td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </details>
        </section>

        <!-- Historique -->
        <section class="bg-white p-6 rounded-lg shadow-md">
            <h2 class="text-lg font-bold text-[#0A2240] mb-4"><i class="fas fa-history mr-2 text-gray-500"></i>Historique des fusions</h2>
            <?php if (!$logs): ?>
                <p class="text-gray-500 italic text-sm">Aucune fusion pour le moment.</p>
            <?php else: ?>
                <table class="w-full text-sm">
                    <thead class="text-xs uppercase text-gray-500 bg-gray-50">
                        <tr><th class="p-2 text-left">Date</th><th class="p-2 text-left">Opération</th><th class="p-2 text-left">Sauvegarde préalable</th><th class="p-2"></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log):
                            $n = count(json_decode((string) $log['photos_json'], true) ?: []); ?>
                            <tr class="border-t border-gray-100">
                                <td class="p-2 text-xs text-gray-500"><?= h($log['created_at']) ?></td>
                                <td class="p-2">Dossier n°<?= (int) $log['source_id'] ?> → n°<?= (int) $log['target_id'] ?> (<?= $n ?> photo(s))</td>
                                <td class="p-2 text-xs font-mono text-gray-500"><?= h($log['snapshot_file']) ?></td>
                                <td class="p-2 text-right">
                                    <?php if ($log['undone_at']): ?>
                                        <span class="text-xs text-gray-400">annulée le <?= h($log['undone_at']) ?></span>
                                    <?php else: ?>
                                        <form method="POST" onsubmit="return confirm('Annuler cette fusion ? Les photos retourneront dans le dossier n°<?= (int) $log['source_id'] ?>.')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="action" value="undo">
                                            <input type="hidden" name="log_id" value="<?= (int) $log['id'] ?>">
                                            <button class="text-xs bg-white border border-gray-300 hover:bg-red-50 hover:border-red-300 text-gray-700 px-3 py-1 rounded"><i class="fas fa-undo mr-1"></i> Annuler</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    </main>
</body>

</html>
