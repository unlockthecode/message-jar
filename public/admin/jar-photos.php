<?php
declare(strict_types=1);

/**
 * Photo pack: renders every message in a jar exactly as it appears on
 * the site, then the admin's browser screenshots each card into a PNG
 * and bundles them into a ZIP (see assets/js/backup-photos.js).
 *
 * Why client-side? Pixel-perfect fidelity (same HTML/CSS/fonts the
 * site uses — emoji included) and zero special PHP extensions — no
 * ZipArchive, no GD, which matters on shared hosting. The restorable
 * backup remains the .json export; this zip is the keepsake.
 */

require __DIR__ . '/../../src/bootstrap.php';

$user = require_admin();

$jarId = isset($_GET['jar_id']) ? (int)$_GET['jar_id'] : 0;
$jar   = $jarId ? jar_find($jarId) : null;
if (!$jar) {
    abort(404, 'Jar not found.');
}

$messages = messages_for_jar($jarId); // ALL messages, active or not
$manifest = backup_manifest($jar, $messages);
$jarColor = css_hex_color($jar['theme_color'] ?? null);
$zipName  = 'jar-' . backup_slug((string)$jar['name']) . '-' . date('Y-m-d') . '.zip';

$title  = 'Photo pack: ' . $jar['name'];
$active = 'backup';
require __DIR__ . '/../../templates/header.php';
require __DIR__ . '/../../templates/admin_header.php';
?>
<main class="admin">

    <div class="page-title-row">
        <h1>
            <span class="emoji"><?= e($jar['emoji'] ?: '💌') ?></span>
            <?= e($jar['name']) ?>
        </h1>
        <div>
            <a href="/admin/backup.php" class="link">Back to backup</a>
        </div>
    </div>

    <?php if (empty($messages)): ?>

        <p class="muted">This jar has no messages to photograph yet.</p>

    <?php else: ?>

        <p class="muted">
            Every message below is rendered exactly as it appears on the site.
            Click the button and your browser will screenshot each card into a
            PNG (message text, attached image, and all) and download them
            together in one ZIP — <code>messages.json</code> and the restorable
            <code>backup.json</code> ride along so nothing is lost. Keep this
            tab open until it finishes.
        </p>

        <div class="export-controls">
            <button type="button" id="capture-btn" class="btn"
                    data-zip-name="<?= e($zipName) ?>"
                    data-json-url="/admin/backup-export.php?scope=jar&amp;jar_id=<?= (int)$jar['id'] ?>">
                📷 Capture &amp; Download <?= count($messages) ?> PNG<?= count($messages) === 1 ? '' : 's' ?>
            </button>
            <div class="export-progress" id="export-progress" hidden>
                <div class="export-progress-track">
                    <div class="export-progress-fill" id="export-progress-fill"></div>
                </div>
            </div>
        </div>
        <p class="export-status" id="export-status" aria-live="polite"></p>

        <div class="export-cards" data-jar-color="<?= $jarColor ?>">
            <?php foreach ($messages as $m): ?>
                <?php
                  $now = time();
                  $unlockTs  = $m['unlock_at']  ? strtotime((string)$m['unlock_at'])  : null;
                  $expiresTs = $m['expires_at'] ? strtotime((string)$m['expires_at']) : null;
                  $locked    = $unlockTs !== null && $unlockTs > $now;
                  $expired   = $expiresTs !== null && $expiresTs <= $now;
                ?>
                <div class="export-item">
                    <div class="export-item-meta">
                        <span class="badge">#<?= (int)$m['id'] ?></span>
                        <?php if ($m['is_active']): ?>
                            <span class="badge ok">Active</span>
                        <?php else: ?>
                            <span class="badge off">Inactive</span>
                        <?php endif; ?>
                        <?php if ($locked): ?>
                            <span class="badge">Unlocks <?= e(format_display_time($m['unlock_at'])) ?></span>
                        <?php endif; ?>
                        <?php if ($expired): ?><span class="badge off">Expired</span><?php endif; ?>
                        <span class="muted small"><?= e(format_display_time($m['created_at'], 'M j, Y')) ?></span>
                    </div>
                    <!-- Only the .export-card-wrap (this id) is captured, so the
                         status badges above stay out of the PNG on purpose. -->
                    <div class="export-card-wrap" id="card-<?= (int)$m['id'] ?>">
                        <?= backup_card_html($m) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <script type="application/json" id="export-data"><?php
            echo json_encode(
                $manifest,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        ?></script>

    <?php endif; ?>

</main>

<script src="/assets/js/vendor/html2canvas.min.js?v=<?= asset_v('/assets/js/vendor/html2canvas.min.js') ?>" defer></script>
<script src="/assets/js/vendor/jszip.min.js?v=<?= asset_v('/assets/js/vendor/jszip.min.js') ?>" defer></script>
<script src="/assets/js/backup-photos.js?v=<?= asset_v('/assets/js/backup-photos.js') ?>" defer></script>
<?php require __DIR__ . '/../../templates/footer.php'; ?>
