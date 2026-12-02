<?php
// jury/rotate_helpers.php
// Fonctions partagées par les pages jury pour la rotation des photos.
// Ce fichier ne fait que déclarer des fonctions : il n'affiche rien s'il est appelé directement.

if (!function_exists('jury_photo_url')) {
    /**
     * URL relative (depuis /jury/) d'une image dérivée, avec ?v=filemtime pour
     * contourner le cache du navigateur et du service worker après une rotation.
     * Retourne '' si $mustExist et que le fichier est absent.
     */
    function jury_photo_url(string $dir, ?string $filename, bool $mustExist = true): string
    {
        $filename = basename((string) $filename);
        if ($filename === '') {
            return '';
        }
        $path = __DIR__ . '/../photos/' . $dir . '/' . $filename;
        $url = '../photos/' . $dir . '/' . rawurlencode($filename);
        if (is_file($path)) {
            return $url . '?v=' . filemtime($path);
        }
        return $mustExist ? '' : $url;
    }

    /** Boutons ↺ ↻ pour une photo. Le clic ne déclenche pas l'ouverture du plein écran. */
    function jury_rotate_buttons(int $photoId, string $extraClasses = ''): void
    {
        $btn = 'w-7 h-7 flex items-center justify-center rounded-full bg-white/90 hover:bg-[#FF9900] text-[#0A2240] shadow border border-gray-200 text-xs transition';
        ?>
        <div class="flex gap-1 <?= htmlspecialchars($extraClasses, ENT_QUOTES) ?>" onclick="event.stopPropagation()">
            <button type="button" class="<?= $btn ?>" title="Pivoter de 90° vers la gauche"
                onclick="event.stopPropagation(); rotatePhoto(<?= $photoId ?>, 'ccw', this)">
                <i class="fas fa-undo"></i>
            </button>
            <button type="button" class="<?= $btn ?>" title="Pivoter de 90° vers la droite"
                onclick="event.stopPropagation(); rotatePhoto(<?= $photoId ?>, 'cw', this)">
                <i class="fas fa-redo"></i>
            </button>
        </div>
        <?php
    }

    /** Script client : appelle rotate_photo.php puis rafraîchit les images de la photo. */
    function jury_rotate_script(): void
    {
        ?>
        <script>
            function rotatePhoto(photoId, direction, btn) {
                const group = btn.parentElement;
                const buttons = group.querySelectorAll('button');
                if (group.dataset.busy === '1') return;
                group.dataset.busy = '1';
                buttons.forEach(b => { b.disabled = true; b.classList.add('opacity-50'); });
                const icon = btn.querySelector('i');
                const iconClass = icon.className;
                icon.className = 'fas fa-spinner fa-spin';

                const body = new FormData();
                body.append('photo_id', photoId);
                body.append('direction', direction);
                body.append('csrf_token', window.CSRF_TOKEN);

                fetch('rotate_photo.php', { method: 'POST', body: body })
                    .then(r => r.json())
                    .then(data => {
                        if (data.status !== 'success') {
                            alert(data.message || 'La rotation a échoué.');
                            return;
                        }
                        if (data.thumb) {
                            document.querySelectorAll('[data-photo-thumb="' + photoId + '"]').forEach(img => { img.src = data.thumb; });
                        }
                        const large = data.large || data.thumb;
                        if (large) {
                            document.querySelectorAll('[data-photo-large="' + photoId + '"]').forEach(el => {
                                el.dataset.large = large;
                                if (el.tagName === 'A') el.href = large;
                            });
                        }
                    })
                    .catch(() => alert('La rotation a échoué (erreur réseau ou session expirée).'))
                    .finally(() => {
                        icon.className = iconClass;
                        buttons.forEach(b => { b.disabled = false; b.classList.remove('opacity-50'); });
                        group.dataset.busy = '0';
                    });
            }
        </script>
        <?php
    }
}
