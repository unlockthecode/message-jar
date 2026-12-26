<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

$user   = require_admin();
$jars   = jars_all_with_counts();
$flash  = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Group jars by category, preserving the saved display order
// (drag-and-drop writes display_order 1..N top to bottom, so first
// appearance = category position). Uncategorized jars are pinned last.
$ordered = [];
$uncat   = [];
foreach ($jars as $jar) {
    $cat = trim((string)($jar['category'] ?? ''));
    if ($cat === '') {
        $uncat[] = $jar;
    } else {
        $ordered[$cat][] = $jar;
    }
}

$groupKeys = array_keys($ordered);
if ($uncat) {
    $groupKeys[] = '__uncategorized__';
    $ordered['__uncategorized__'] = $uncat;
}

$title  = 'Jars';
$active = 'jars';
require __DIR__ . '/../../templates/header.php';
require __DIR__ . '/../../templates/admin_header.php';
?>
<main class="admin" id="jars-admin" data-csrf="<?= e(csrf_token()) ?>">

    <div class="page-title-row">
        <h1>Jars</h1>
        <div>
            <span class="save-status" id="save-status" hidden>Saving…</span>
            <a href="/admin/jar-edit.php" class="btn">+ New jar</a>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert success"><?= e($flash) ?></div>
    <?php endif; ?>

    <p class="muted small">Drag the ⠿ handles to reorder jars within a category, or a category header to reorder whole categories. Changes save automatically.</p>

    <?php if (empty($jars)): ?>
        <p class="muted">No jars yet. Create the first one.</p>
    <?php else: ?>
        <?php foreach ($groupKeys as $key): ?>
            <?php
            $isUncat = $key === '__uncategorized__';
            $label   = $isUncat ? 'Uncategorized' : $key;
            // Storage key for localStorage — sanitize by hashing.
            $storeKey = 'jarGroup:' . substr(md5($label), 0, 12);
            ?>
            <section class="jar-group<?= $isUncat ? ' jar-group-pinned' : '' ?>"
                     data-category="<?= $isUncat ? '__uncategorized__' : e($key) ?>"
                     data-store-key="<?= e($storeKey) ?>">
                <header class="jar-group-header">
                    <span class="group-drag-handle drag-handle" title="<?= $isUncat ? 'Uncategorized stays last' : 'Drag to reorder categories' ?>">&#x2630;</span>
                    <button type="button" class="jar-group-toggle"
                            aria-expanded="true">
                        <span class="jar-group-arrow">▾</span>
                        <span class="jar-group-name"><?= e($label) ?></span>
                        <span class="jar-group-count"><?= count($ordered[$key]) ?></span>
                    </button>
                </header>

                <div class="jar-group-body">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th class="drag-col"><span class="sr-only">Reorder</span></th>
                                <th>Jar</th>
                                <th>Messages</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($ordered[$key] as $jar): ?>
                            <tr data-jar-id="<?= (int)$jar['id'] ?>">
                                <td class="drag-cell">
                                    <span class="row-drag-handle drag-handle" title="Drag to reorder">&#x2630;</span>
                                </td>
                                <td>
                                    <span class="emoji"><?= e($jar['emoji'] ?: '💌') ?></span>
                                    <strong><?= e($jar['name']) ?></strong>
                                    <?php if (!empty($jar['description'])): ?>
                                        <div class="muted small"><?= e($jar['description']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= (int)$jar['message_count'] ?></td>
                                <td>
                                    <?php if ($jar['is_active']): ?>
                                        <span class="badge ok">Active</span>
                                    <?php else: ?>
                                        <span class="badge off">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td class="actions">
                                    <a href="/admin/messages.php?jar_id=<?= (int)$jar['id'] ?>">Messages</a>
                                    <a href="/admin/backup-export.php?scope=jar&amp;jar_id=<?= (int)$jar['id'] ?>" class="link" title="Download this jar's messages (with dates, attachments and view history) as a restorable .json backup">Backup</a>
                                    <?php if ((int)$jar['message_count'] > 0): ?>
                                        <a href="/admin/jar-photos.php?jar_id=<?= (int)$jar['id'] ?>" class="link" title="A zip with one PNG screenshot of every message, exactly as it appears on the site">Photos</a>
                                    <?php endif; ?>
                                    <a href="/admin/jar-edit.php?id=<?= (int)$jar['id'] ?>">Edit</a>
                                    <form method="post" action="/admin/jar-toggle.php" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$jar['id'] ?>">
                                        <button type="submit" class="link">
                                            <?= $jar['is_active'] ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                    <form method="post" action="/admin/jar-delete.php" class="inline"
                                          data-confirm="Delete &quot;<?= e($jar['name']) ?>&quot;? This cannot be undone.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$jar['id'] ?>">
                                        <button type="submit" class="link danger">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../templates/footer.php'; ?>
