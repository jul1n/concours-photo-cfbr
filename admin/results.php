<?php
// admin_results.php
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/db.php';

// --- Security Logic ---
// Le hash du mot de passe admin provient de core/config.php (hors dépôt).
$passwordHash = app_config()['admin_password_hash'] ?? '';
$isUnlocked = is_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unlock_password'])) {
    csrf_check();
    require_once __DIR__ . '/../core/ratelimit.php';
    if (rate_limit_exceeded($pdo, [['admin_pw', client_ip(), 5, 900]])) {
        $error = "Trop de tentatives. Merci de réessayer dans 15 minutes.";
    } elseif ($passwordHash !== '' && password_verify($_POST['unlock_password'], $passwordHash)) {
        session_regenerate_id(true); // anti fixation de session
        $_SESSION['admin_unlocked'] = true;
        $isUnlocked = true;
    } else {
        $error = "Mot de passe incorrect.";
    }
}

// --- Fetch Results ---
try {
    $sql = "
        SELECT p.*, SUM(v.points) as total_points, pa.name as author_name, pa.firstname, pa.lastname, pa.email as author_email, pa.company
        FROM photos p
        JOIN votes_tour2 v ON p.id = v.photo_id
        JOIN participants pa ON p.participant_id = pa.id
        GROUP BY p.id
        ORDER BY total_points DESC
    ";
    $stmt = $pdo->query($sql);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    die("Erreur DB");
}
?>
<!DOCTYPE html>
<html lang="fr">

<head>
    <meta charset="UTF-8">
    <title>Résultats Officiels</title>
    <?php include __DIR__ . '/../includes/pwa_loader.php'; ?>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@700&family=Open+Sans:wght@400;600&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
</head>

<body class="bg-gray-100 font-sans pb-20">

    <!-- Standard Admin/Jury Header -->
    <?php
    $pathPrefix = '../jury/';
    $activeTab = 'results';
    include __DIR__ . '/../jury/header.php';
    ?>

    <main class="container mx-auto p-4 max-w-6xl">

        <!-- Locked State -->
        <?php if (!$isUnlocked): ?>
            <div class="max-w-md mx-auto bg-white p-8 rounded shadow-lg text-center mt-10">
                <div class="mb-4 text-[#0A2240] text-5xl"><i class="fas fa-lock"></i></div>
                <h2 class="text-2xl font-bold mb-2">Accès Sécurisé</h2>
                <p class="text-gray-500 mb-6">Veuillez entrer le mot de passe pour voir les noms des candidats et accéder
                    aux exports.</p>

                <?php if (isset($error)): ?>
                    <div class="bg-red-100 text-red-700 p-2 rounded mb-4 text-sm"><?= $error ?></div>
                <?php endif; ?>

                <form method="POST" class="space-y-4">
                    <?php csrf_field(); ?>
                    <input type="password" name="unlock_password" placeholder="Mot de passe..."
                        class="w-full border border-gray-300 rounded p-3 text-center text-lg focus:ring-2 focus:ring-[#0A2240] outline-none">
                    <button type="submit"
                        class="w-full bg-[#FF9900] text-[#0A2240] font-bold py-3 rounded hover:bg-[#e68a00] transition">
                        Déverrouiller
                    </button>
                </form>
            </div>

            <!-- Public/Locked Table (Anonymous) -->
            <div class="mt-12 bg-white p-8 rounded shadow opacity-50 pointer-events-none filter blur-[2px] select-none">
                <h3 class="text-xl font-bold mb-4">Aperçu (Verrouillé)</h3>
                <table class="w-full text-left">
                    <thead>
                        <tr class="bg-gray-50">
                            <th>Rang</th>
                            <th>Points</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($results, 0, 5) as $i => $r): ?>
                            <tr>
                                <td class="p-2">#<?= $i + 1 ?></td>
                                <td class="p-2"><?= $r['total_points'] ?> pts</td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>

            <!-- Unlocked Content -->

            <!-- Export Toolbar -->
            <div class="mb-8 flex flex-wrap gap-4 items-center justify-between bg-white p-4 rounded shadow">
                <div class="flex items-center gap-4 flex-wrap">
                    <div class="flex items-center gap-2">
                        <i class="fas fa-file-archive text-[#0A2240] text-xl"></i>
                        <span class="font-bold text-[#0A2240]">Exports ZIP :</span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <?php foreach ([3, 10, 25, 50, 100] as $lim): ?>
                            <a href="export_zip.php?limit=<?= $lim ?>" target="_blank"
                                class="bg-blue-50 text-blue-800 border border-blue-200 px-3 py-1 rounded text-sm font-bold hover:bg-blue-100 transition">
                                Top <?= $lim ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <div class="w-px h-8 bg-gray-300 mx-2 hidden lg:block"></div>
                </div>

                <div class="flex items-center gap-3 flex-wrap">
                    <a href="export_pdf.php" target="_blank"
                        class="bg-red-600 text-white px-3 py-1.5 rounded font-bold hover:bg-red-700 shadow flex items-center text-sm">
                        <i class="fas fa-file-pdf mr-1.5"></i> Rapport PDF
                    </a>
                    <a href="backup_all.php" target="_blank"
                        class="bg-emerald-600 text-white px-3 py-1.5 rounded font-bold hover:bg-emerald-700 shadow flex items-center text-sm">
                        <i class="fas fa-download mr-1.5"></i> Sauvegarde (ZIP)
                    </a>
                    <a href="pdfs.php"
                        class="bg-slate-600 text-white px-3 py-1.5 rounded font-bold hover:bg-slate-700 shadow flex items-center text-sm">
                        <i class="fas fa-file-signature mr-1.5"></i> PDF participants
                    </a>
                    <a href="merge.php"
                        class="bg-[#0A2240] text-white px-3 py-1.5 rounded font-bold hover:bg-[#1E3A5F] shadow flex items-center text-sm">
                        <i class="fas fa-object-group mr-1.5"></i> Fusionner les doublons
                    </a>
                    <a href="rejected.php"
                        class="bg-[#8E1B3E] text-white px-3 py-1.5 rounded font-bold hover:bg-rose-900 shadow flex items-center text-sm">
                        <i class="fas fa-trash-alt mr-1.5"></i> Exclus
                    </a>
                </div>
            </div>

            <h2 class="text-2xl font-bold text-[#0A2240] text-center mb-6"><i class="fas fa-trophy mr-2 text-amber-500"></i>Résultats du classement (Classement Final)</h2>

            <!-- Podium -->
            <?php if (count($results) > 0): ?>
                <div class="flex flex-col md:flex-row justify-center items-end gap-6 mb-12">
                    <!-- 2eme -->
                    <?php if (isset($results[1])): ?>
                        <div class="text-center order-2 md:order-1">
                            <div class="relative inline-block">
                                <img src="../photos/thumbs/<?= $results[1]['filename_thumb'] ?>"
                                    class="h-32 w-auto rounded border-4 border-gray-300 shadow-md">
                                <div
                                    class="absolute -top-3 -right-3 bg-gray-300 text-white w-8 h-8 rounded-full flex items-center justify-center font-bold shadow">
                                    2</div>
                            </div>
                            <div class="mt-2 font-bold">
                                <?= htmlspecialchars($results[1]['firstname'] . ' ' . $results[1]['lastname']) ?>
                            </div>
                            <div class="text-sm text-gray-500"><?= $results[1]['total_points'] ?> pts</div>
                        </div>
                    <?php endif; ?>

                    <!-- 1er -->
                    <div class="text-center order-1 md:order-2 pb-4">
                        <div class="relative inline-block">
                            <img src="../photos/thumbs/<?= $results[0]['filename_thumb'] ?>"
                                class="h-48 w-auto rounded border-4 border-[#FF9900] shadow-xl">
                            <div
                                class="absolute -top-4 -right-4 bg-[#FF9900] text-white w-10 h-10 rounded-full flex items-center justify-center font-bold text-xl shadow">
                                1</div>
                        </div>
                        <div class="mt-2 text-xl font-bold text-[#0A2240]">
                            <?= htmlspecialchars($results[0]['firstname'] . ' ' . $results[0]['lastname']) ?>
                        </div>
                        <div class="text-[#FF9900] font-bold"><?= $results[0]['total_points'] ?> pts</div>
                    </div>

                    <!-- 3eme -->
                    <?php if (isset($results[2])): ?>
                        <div class="text-center order-3 md:order-3">
                            <div class="relative inline-block">
                                <img src="../photos/thumbs/<?= $results[2]['filename_thumb'] ?>"
                                    class="h-32 w-auto rounded border-4 border-yellow-700 shadow-md">
                                <div
                                    class="absolute -top-3 -right-3 bg-yellow-700 text-white w-8 h-8 rounded-full flex items-center justify-center font-bold shadow">
                                    3</div>
                            </div>
                            <div class="mt-2 font-bold">
                                <?= htmlspecialchars($results[2]['firstname'] . ' ' . $results[2]['lastname']) ?>
                            </div>
                            <div class="text-sm text-gray-500"><?= $results[2]['total_points'] ?> pts</div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Full List -->
                <div class="bg-white rounded shadow overflow-hidden">
                    <table class="w-full text-left">
                        <thead class="bg-gray-50 border-b">
                            <tr>
                                <th class="p-4">Rang</th>
                                <th class="p-4">Photo</th>
                                <th class="p-4">Candidat</th>
                                <th class="p-4">Entreprise</th>
                                <th class="p-4">Points</th>
                                <th class="p-4">Télécharger</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <?php foreach ($results as $i => $row): ?>
                                <tr class="hover:bg-gray-50">
                                    <td class="p-4 font-bold text-gray-500">#<?= $i + 1 ?></td>
                                    <td class="p-4">
                                        <a href="../photos/display_4k/<?= $row['filename_4k'] ?: $row['filename_original'] ?>"
                                            target="_blank">
                                            <img src="../photos/thumbs/<?= $row['filename_thumb'] ?>" loading="lazy"
                                                class="w-16 h-16 object-cover rounded border">
                                        </a>
                                    </td>
                                    <td class="p-4">
                                        <div class="font-bold"><?= htmlspecialchars($row['firstname'] . ' ' . $row['lastname']) ?>
                                        </div>
                                        <div class="text-xs text-gray-500"><?= htmlspecialchars($row['author_email']) ?></div>
                                    </td>
                                    <td class="p-4 text-sm"><?= htmlspecialchars($row['company']) ?></td>
                                    <td class="p-4 font-bold text-[#0A2240]"><?= $row['total_points'] ?></td>
                                    <td class="p-4">
                                        <div class="flex flex-col gap-1.5 max-w-[120px]">
                                            <?php
                                            // Construct nominative filename
                                            $rank = str_pad($i + 1, 3, '0', STR_PAD_LEFT);
                                            $firstnameClean = preg_replace('/[^a-zA-Z0-9]/', '', $row['firstname']);
                                            $lastnameClean = preg_replace('/[^a-zA-Z0-9]/', '', strtoupper($row['lastname']));
                                            $titleClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', $row['title'] ?: 'SansTitre');
                                            $ext = pathinfo($row['filename_original'], PATHINFO_EXTENSION);
                                            $nominativeName = "{$rank}_{$firstnameClean}_{$lastnameClean}_{$titleClean}.{$ext}";
                                            ?>
                                            <a href="../photos/originals/<?= $row['filename_original'] ?>" download="<?= $row['filename_original'] ?>"
                                               class="inline-flex items-center gap-1 bg-gray-100 hover:bg-gray-200 text-gray-700 text-[11px] px-2.5 py-1.5 rounded font-semibold transition justify-center">
                                                <i class="fas fa-user-secret text-gray-500"></i> Anonyme
                                            </a>
                                            <a href="../photos/originals/<?= $row['filename_original'] ?>" download="<?= $nominativeName ?>"
                                               class="inline-flex items-center gap-1 bg-blue-50 hover:bg-blue-100 text-blue-800 text-[11px] px-2.5 py-1.5 rounded font-semibold transition justify-center">
                                                <i class="fas fa-user text-blue-600"></i> Nom Prénom
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php endif; ?> <!-- End If Locked -->

        <?php endif; ?>

    </main>
</body>

</html>