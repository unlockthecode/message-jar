<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

$user   = require_admin();
$counts = backup_live_counts();
$jars   = jars_all_with_counts();
$flash  = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// What the browser will refuse to upload past, so a too-big restore fails
// with an explanation instead of a hung progress bar.
$uploadLimit = backup_upload_limit_bytes();

$title  = 'Backup & restore';
$active = 'backup';
require __DIR__ . '/../../templates/header.php';
require __DIR__ . '/../../templates/admin_header.php';
?>
<main class="admin backup" id="backup-admin" data-csrf="<?= e(csrf_token()) ?>" data-upload-limit="<?= (int)$uploadLimit ?>">

    <div class="page-title-row">
        <h1>Backup &amp; restore</h1>
        <div>
            <a href="/admin/" class="link">Dashboard</a>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert success"><?= e($flash) ?></div>
    <?php endif; ?>

    <?php if ($counts['jars'] === 0): ?>
        <div class="alert">There is nothing to back up yet — create a jar first.</div>
    <?php endif; ?>

    <!-- ── Export ─────────────────────────────────────────────────── -->
    <section class="card backup-card">
        <h2>Download a backup</h2>
        <p class="muted">
            A backup is a single <code>.json</code> file with every jar, category,
            message, attachment link, and view history ("she already saw this one")
            plus the accounts. Downloading takes seconds — the server just reads the
            database and streams the file.
        </p>

        <div class="backup-actions">
            <button type="button" class="btn" id="export-full"
                    data-url="/admin/backup-export.php?scope=full">
                ⬇ Download full backup
            </button>
            <span class="muted small" id="export-full-hint">
                <?= (int)$counts['jars'] ?> jars, <?= (int)$counts['messages'] ?> messages,
                <?= (int)$counts['views'] ?> view record<?= (int)$counts['views'] === 1 ? '' : 's' ?>
            </span>
        </div>

        <div class="progress" id="export-progress" hidden
             role="progressbar" aria-label="Download progress" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-fill" id="export-progress-fill"></div>
        </div>
        <p class="backup-status" id="export-status" aria-live="polite"></p>

        <?php if ($jars !== []): ?>
            <table class="backup-table">
                <thead>
                    <tr>
                        <th>Jar</th>
                        <th>Messages</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($jars as $jar): ?>
                        <tr>
                            <td>
                                <span class="emoji"><?= e($jar['emoji'] ?: '💌') ?></span>
                                <?= e($jar['name']) ?>
                            </td>
                            <td><?= (int)($jar['message_count'] ?? 0) ?></td>
                            <td class="actions">
                                <a href="/admin/backup-export.php?scope=jar&amp;jar_id=<?= (int)$jar['id'] ?>"
                                   class="link">Download .json</a>
                                <?php if ((int)($jar['message_count'] ?? 0) > 0): ?>
                                    <a href="/admin/jar-photos.php?jar_id=<?= (int)$jar['id'] ?>"
                                       class="link" title="One PDF with every message, screenshotted as it appears on the site">Photos (PDF)</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <!-- ── Restore ────────────────────────────────────────────────── -->
    <section class="card backup-card" id="restore">
        <h2>Restore from a backup</h2>
        <p class="muted">
            Pick a <code>.json</code> backup file. It is checked first — nothing is
            written until you choose a mode and confirm. Restores are all-or-nothing:
            if anything fails, the database is left exactly as it was.
        </p>

        <div class="backup-actions">
            <input type="file" id="restore-file" accept=".json,application/json">
            <button type="button" class="btn" id="restore-check" disabled>Check file</button>
        </div>

        <div class="progress" id="upload-progress" hidden
             role="progressbar" aria-label="Upload progress" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-fill" id="upload-progress-fill"></div>
        </div>
        <p class="backup-status" id="upload-status" aria-live="polite"></p>

        <div id="restore-report" hidden></div>

        <form id="restore-form" hidden>
            <fieldset class="restore-modes">
                <legend>How should this backup be applied?</legend>
                <label class="radio-row">
                    <input type="radio" name="restore-mode" value="replace" checked>
                    <span>
                        <strong>Replace</strong> — wipe and restore exactly what is in the
                        file, with the original message ids, dates and view history.
                        <span class="muted">This deletes jars and messages that are not in the backup.</span>
                    </span>
                </label>
                <label class="radio-row">
                    <input type="radio" name="restore-mode" value="merge">
                    <span>
                        <strong>Add to existing</strong> — import everything as new jars
                        and messages. Nothing already here is changed or deleted.
                    </span>
                </label>
            </fieldset>

            <label class="radio-row restore-users" id="restore-users-row">
                <input type="checkbox" id="restore-users" value="1" checked>
                <span>
                    Also restore the <strong>accounts</strong> (logins) from the backup.
                    <span class="muted">Your own login is always kept. Leave unticked to keep current accounts as they are.</span>
                </span>
            </label>

            <div class="backup-actions">
                <button type="button" class="btn danger" id="restore-apply" disabled>
                    Restore this backup
                </button>
                <span class="muted small" id="restore-note"></span>
            </div>

            <div class="progress" id="restore-progress" hidden
                 role="progressbar" aria-label="Restore progress" aria-valuemin="0" aria-valuemax="100">
                <div class="progress-fill indeterminate" id="restore-progress-fill"></div>
            </div>
            <p class="backup-status" id="restore-status" aria-live="polite"></p>
        </form>

        <p class="muted small">
            This server accepts uploads up to <?= e(number_format($uploadLimit / 1024 / 1024, 1)) ?> MB —
            comfortably more than this site will ever need, but worth knowing before
            trying to restore a very large backup on a phone.
        </p>
    </section>

    <!-- ── What's inside ──────────────────────────────────────────── -->
    <section class="card backup-card">
        <h2>What a backup contains</h2>
        <ul class="backup-includes">
            <li>Every jar — name, category, description, emoji, colour, order, active flag.</li>
            <li>Every message — text, exact created/updated dates, unlock and expiry windows, active flag.</li>
            <li>Attachment links: ImageKit images and YouTube videos by id (the media itself lives on ImageKit/YouTube — a backup of the links restores them fully).</li>
            <li>View history, so already-seen messages stay seen after a restore.</li>
            <li>Accounts (optional at restore time; your own login is never replaced).</li>
        </ul>
        <p class="muted small">
            Login attempt logs are not included — they are security noise, not memories.
            Photo packs (one PDF per jar, every message screenshotted) are for keeps, not
            restore — only <code>.json</code> backups can be brought back in.
        </p>
    </section>
</main>

<script src="/assets/js/backup.js?v=<?= asset_v('/assets/js/backup.js') ?>" defer></script>
<?php require __DIR__ . '/../../templates/footer.php'; ?>
