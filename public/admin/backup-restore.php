<?php
declare(strict_types=1);

/**
 * Validate or apply an uploaded backup file. POST + CSRF, JSON everywhere.
 *
 * action=validate — parse and check the file, change nothing in the database.
 * action=restore  — validate first, then import inside one transaction.
 *
 * The browser uploads the file twice (once per step) rather than the server
 * keeping a temp copy around: backups are small and there is nothing to
 * clean up or leak.
 */

// Notices printed before ob_start() below would corrupt the JSON response.
ini_set('display_errors', '0');

require __DIR__ . '/../../src/bootstrap.php';

// A stray warning must not corrupt the JSON response.
ob_start();

require_admin();
if (!is_post()) {
    abort(405);
}
csrf_verify();

/** Emit JSON, discarding anything PHP buffered before it. */
function backup_json(int $status, array $body): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$action = (string)($_POST['action'] ?? '');
if (!in_array($action, ['validate', 'restore'], true)) {
    backup_json(422, ['ok' => false, 'errors' => ['Unknown action.'], 'warnings' => [], 'report' => []]);
}

if (!isset($_FILES['backup']) || !is_array($_FILES['backup'])) {
    backup_json(422, ['ok' => false, 'errors' => ['No backup file was uploaded.'], 'warnings' => [], 'report' => []]);
}

@set_time_limit(300);

$result = backup_read_upload($_FILES['backup']);

if ($action === 'validate') {
    backup_json($result['ok'] ? 200 : 422, $result);
}

// ---- Restore -------------------------------------------------------------
$mode = ($_POST['mode'] ?? '') === 'merge' ? 'merge' : 'replace';
if (!$result['ok']) {
    backup_json(422, $result);
}

$user  = current_user();
$meId  = (int)($user['id'] ?? 0);
$includeUsers = ($mode === 'replace') && (($_POST['users'] ?? '') === '1');

try {
    $report = backup_restore($result['snapshot'], $mode, $includeUsers, $meId);
    backup_json(200, [
        'ok'       => true,
        'report'   => $report,
        'warnings' => $result['warnings'],
        'message'  => backup_restore_message($report),
    ]);
} catch (BackupRestoreError $e) {
    backup_json(422, [
        'ok'       => false,
        'errors'   => [$e->getMessage()],
        'warnings' => $result['warnings'],
        'report'   => [],
    ]);
}

/** Human summary of a successful restore. */
function backup_restore_message(array $r): string
{
    $parts = [];
    if ($r['jars'] > 0)     { $parts[] = $r['jars'] . ' jar' . ($r['jars'] === 1 ? '' : 's'); }
    if ($r['messages'] > 0) { $parts[] = $r['messages'] . ' message' . ($r['messages'] === 1 ? '' : 's'); }
    if ($r['views'] > 0)    { $parts[] = $r['views'] . ' view record' . ($r['views'] === 1 ? '' : 's'); }
    if ($r['users'] > 0)    { $parts[] = $r['users'] . ' account' . ($r['users'] === 1 ? '' : 's'); }

    $verb = $r['mode'] === 'replace' ? 'Restored' : 'Imported';
    $text = $verb . ' ' . ($parts === [] ? 'nothing (the backup was empty)' : implode(', ', $parts)) . '.';

    if ($r['views_skipped'] > 0) {
        $text .= ' ' . $r['views_skipped'] . ' view record(s) skipped (their account or message is not present).';
    }
    if ($r['users_skipped'] > 0) {
        $text .= ' ' . $r['users_skipped'] . ' account(s) skipped (already here).';
    }
    $text .= ' Took ' . number_format($r['elapsed_ms'] / 1000, 1) . ' s.';

    return $text;
}
