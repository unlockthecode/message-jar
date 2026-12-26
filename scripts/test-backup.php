<?php
declare(strict_types=1);

/**
 * Backup & restore test battery (local development only).
 *
 *   php scripts/test-backup.php
 *
 * Refuses to run unless APP_ENV=local. It snapshots the real local database,
 * performs destructive restore experiments, and restores the snapshot at the
 * end — every path ends with the database back at its starting state.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/bootstrap.php';

// bootstrap.php has already loaded the config; APP_IS_PROD is its normalised flag.
if (APP_IS_PROD) {
    fwrite(STDERR, "Refusing to run: this battery destroys and restores data, APP_ENV must be 'local'.\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function ok(bool $cond, string $what): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok  $what\n";
    } else {
        $fail++;
        echo "FAIL  $what\n";
    }
}

function section(string $title): void
{
    echo "\n== $title ==\n";
}

$pdo = db();

/* ── Helpers ─────────────────────────────────────────────── */

function table_counts(PDO $pdo): array
{
    $row = $pdo->query(
        'SELECT (SELECT COUNT(*) FROM users) AS u,
                (SELECT COUNT(*) FROM jars) AS j,
                (SELECT COUNT(*) FROM messages) AS m,
                (SELECT COUNT(*) FROM message_views) AS v'
    )->fetch();
    return ['users' => (int)$row['u'], 'jars' => (int)$row['j'], 'messages' => (int)$row['m'], 'views' => (int)$row['v']];
}

function counts_match(array $a, array $b, string $what): void
{
    global $pass, $fail;
    if ($a === $b) {
        $pass++;
        echo "  ok  $what\n";
    } else {
        $fail++;
        echo 'FAIL  ' . $what . ' — expected ' . json_encode($b) . ', got ' . json_encode($a) . "\n";
    }
}

/* ── 1. Pure helpers ─────────────────────────────────────── */

section('helpers');
ok(backup_slug('Feelings & More!') === 'feelings-more', 'slug: "Feelings & More!"');
ok(backup_slug('') === 'jar', 'slug: empty falls back to "jar"');
ok(backup_slug('---') === 'jar', 'slug: dashes-only falls back to "jar"');
ok(backup_filename('full') === 'message-jar-full-' . date('Y-m-d-Hi') . '.json', 'filename: full');
ok(str_starts_with(backup_filename('jar', 'Our ❤ Jar'), 'message-jar-our-'), 'filename: slugified jar name');

ok(backup_parse_datetime('2026-12-25 14:03:00') === '2026-12-25 14:03:00', 'datetime: canonical form passes through');
ok(backup_parse_datetime('2026-12-25T14:03:00+00:00') === '2026-12-25 14:03:00', 'datetime: ISO-8601 normalised');
ok(backup_parse_datetime('not a date') === null, 'datetime: garbage rejected');

/* ── 2. Build + validate the real database ───────────────── */

section('export: build + validate');
$before = table_counts($pdo);
echo '  db before: ' . json_encode($before) . "\n";

$full = backup_build('full');
ok($full['meta']['format'] === BACKUP_FORMAT, 'meta: format marker');
ok($full['meta']['version'] === BACKUP_VERSION, 'meta: version');
ok($full['meta']['counts']['jars'] === $before['jars'], 'counts: jars match db');
ok($full['meta']['counts']['messages'] === $before['messages'], 'counts: messages match db');
ok($full['meta']['counts']['message_views'] === $before['views'], 'counts: views match db');

$json = backup_encode($full);
ok(mb_check_encoding($json, 'UTF-8'), 'encode: valid UTF-8');
$roundtrip = json_decode($json, true);
ok(is_array($roundtrip), 'encode: parses back');

$v = backup_validate($full);
ok($v['ok'], 'validate: real snapshot passes');
ok($v['report']['checksum_ok'] === true, 'validate: checksum verified');
counts_match($v['report']['counts'], [
    'users' => $before['users'], 'jars' => $before['jars'],
    'messages' => $before['messages'], 'message_views' => $before['views'],
], 'validate: report counts');

$tampered = $full;
$tampered['data']['messages'][0]['body'] .= ' tampered';
$vt = backup_validate($tampered);
ok(!$vt['ok'], 'validate: tampered data refused');
ok((bool)array_filter($vt['errors'], fn ($e) => str_contains($e, 'Integrity check failed')), 'validate: integrity error message');

$vWrong = backup_validate(['meta' => ['format' => 'other-app'], 'data' => []]);
ok(!$vWrong['ok'] && $vWrong['errors'][0] === 'This file is not a Message Jar backup.', 'validate: foreign file refused');

$vFuture = backup_validate(['meta' => ['format' => BACKUP_FORMAT, 'version' => 99], 'data' => []]);
ok(!$vFuture['ok'], 'validate: newer format refused');

// Orphan message: references a jar that is not in the file.
$vOrphan = $full;
$vOrphan['meta']['checksum'] = 'sha256:' . backup_checksum($vOrphan['data']);
$vOrphan['data']['messages'][] = array_merge($vOrphan['data']['messages'][0] ?? [], ['id' => 999999, 'jar_id' => 424242, 'body' => 'x']);
$vOrphan['meta']['counts']['messages'] = count($vOrphan['data']['messages']);
$vo = backup_validate($vOrphan);
ok(!$vo['ok'] && (bool)array_filter($vo['errors'], fn ($e) => str_contains($e, 'jar 424242')), 'validate: orphan message refused');

/* ── 3. Jar scope ────────────────────────────────────────── */

section('export: single jar');
$firstJar = $pdo->query('SELECT id FROM jars ORDER BY id LIMIT 1')->fetch();
$jarId    = (int)$firstJar['id'];

$jarBackup = backup_build('jar', $jarId);
$jarMsgIds = array_map(fn ($m) => (int)$m['id'], $jarBackup['data']['messages']);
$stmt = $pdo->prepare('SELECT id FROM messages WHERE jar_id = ? ORDER BY id');
$stmt->execute([$jarId]);
$dbMsgIds = array_map(fn ($r) => (int)$r['id'], $stmt->fetchAll());
ok(count($jarBackup['data']['jars']) === 1, 'jar scope: exactly one jar');
ok($jarMsgIds === $dbMsgIds, 'jar scope: message ids match db');
$vj = backup_validate($jarBackup);
ok($vj['ok'], 'jar scope: snapshot validates');

/* ── 4. Restore: replace (full) ──────────────────────────── */

section('restore: replace full snapshot');

// Delete a jar (cascade removes its messages + their views), then restore.
$victim = (int)$pdo->query('SELECT jar_id FROM messages ORDER BY id LIMIT 1')->fetch()['jar_id'];
$pdo->prepare('DELETE FROM jars WHERE id = ?')->execute([$victim]);
$afterDelete = table_counts($pdo);
echo "  deleted jar $victim: " . json_encode($afterDelete) . "\n";
ok($afterDelete['jars'] === $before['jars'] - 1, 'setup: jar deleted');

$report = backup_restore($full, 'replace', false, 1);
counts_match(table_counts($pdo), $before, 'replace: table counts back to baseline');
ok($report['jars'] === $before['jars'] && $report['messages'] === $before['messages'], 'replace: report counts');

// Ids survived.
$idsMatch = true;
foreach ($full['data']['jars'] as $j) {
    $stmt = $pdo->prepare('SELECT id FROM jars WHERE id = ?');
    $stmt->execute([(int)$j['id']]);
    $idsMatch = $idsMatch && (bool)$stmt->fetch();
}
ok($idsMatch, 'replace: original jar ids preserved');

// Field fidelity: every column of every row round-trips byte-for-byte.
$fidelity = true;
foreach (['jars' => 'jar', 'messages' => 'msg'] as $table => $label) {
    $cols = BACKUP_TABLES[$table];
    foreach ($full['data'][$table] as $orig) {
        $ph = implode(', ', $cols);
        $stmt = $pdo->prepare("SELECT $ph FROM $table WHERE id = :__id");
        $stmt->execute(['__id' => $orig['id']]);
        $row = $stmt->fetch();
        if (!$row) {
            $fidelity = false;
            echo "FAIL  missing $label row {$orig['id']}\n";
            break;
        }
        foreach ($cols as $c) {
            $dbv = $row[$c];
            $bkv = $orig[$c];
            if ($dbv === null && $bkv === null) {
                continue;
            }
            if ((string)$dbv !== (string)$bkv) {
                $fidelity = false;
                echo "FAIL  $label {$orig['id']} .$c: db='" . var_export($dbv, true) . "' backup='" . var_export($bkv, true) . "'\n";
            }
        }
    }
}
ok($fidelity, 'replace: every jar + message field byte-identical');

// AUTO_INCREMENT must sit above restored ids.
$nextJar = (int)$pdo->query('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "jars"')->fetch()['AUTO_INCREMENT'];
$maxJar  = (int)$pdo->query('SELECT MAX(id) FROM jars')->fetch()['MAX(id)'];
ok($nextJar > $maxJar, 'replace: AUTO_INCREMENT nudged past restored ids');

/* ── 5. Restore: view history ────────────────────────────── */

section('restore: view history');

$msgId = (int)$pdo->query('SELECT id FROM messages ORDER BY id LIMIT 1')->fetch()['id'];
// Use a user that actually exists here: a previous replace-restore in this
// same run can move the users AUTO_INCREMENT, so id 1 is not guaranteed.
$userId = (int)$pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetch()['id'];
$pdo->prepare('DELETE FROM message_views WHERE message_id = ?')->execute([$msgId]);
$pdo->prepare('INSERT INTO message_views (user_id, message_id, viewed_at) VALUES (?, ?, "2026-12-25 10:00:00")')->execute([$userId, $msgId]);
$viewId = (int)$pdo->lastInsertId();

$withView = backup_build('full');
$pdo->exec('DELETE FROM message_views');
ok(table_counts($pdo)['views'] === 0, 'setup: views wiped');

backup_restore($withView, 'replace', false, 1);
$stmt = $pdo->prepare('SELECT id, user_id, message_id, viewed_at FROM message_views WHERE id = ?');
$stmt->execute([$viewId]);
$view = $stmt->fetch();
ok((bool)$view, 'views: row restored with original id');
ok($view && (int)$view['message_id'] === $msgId && (int)$view['user_id'] === $userId && $view['viewed_at'] === '2026-12-25 10:00:00', 'views: references + timestamp intact');

// Drop the restore's row again to keep the final state clean.
$pdo->prepare('DELETE FROM message_views WHERE id = ?')->execute([$viewId]);
counts_match(table_counts($pdo), $before, 'views: back to baseline');

/* ── 6. Restore: merge ───────────────────────────────────── */

section('restore: merge');
$report = backup_restore($full, 'merge', false, 1);
$mid = table_counts($pdo);
ok($mid['jars'] === $before['jars'] * 2, 'merge: jar count doubled');
ok($mid['messages'] === $before['messages'] * 2, 'merge: message count doubled');
ok($report['jars'] === $before['jars'], 'merge: report counts');

// Merged jars get new ids and none of the old rows changed.
$origName = (string)$full['data']['jars'][0]['name'];
$stmt = $pdo->prepare('SELECT COUNT(*) AS n FROM jars WHERE id = ? AND name = ?');
$stmt->execute([(int)$full['data']['jars'][0]['id'], $origName]);
ok((int)$stmt->fetch()['n'] === 1, 'merge: original rows untouched');

// Merged messages point at merged jars, not the originals.
$dupName = $full['data']['jars'][0]['name'];
$stmt = $pdo->prepare('SELECT COUNT(*) AS n FROM messages m JOIN jars j ON j.id = m.jar_id WHERE j.id <> :old AND j.name = :name');
$stmt->execute(['old' => (int)$full['data']['jars'][0]['id'], 'name' => $dupName]);
ok((int)$stmt->fetch()['n'] === count(array_filter($full['data']['messages'], fn ($m) => (int)$m['jar_id'] === (int)$full['data']['jars'][0]['id'])), 'merge: duplicated messages follow duplicated jars');

// Put the baseline back.
backup_restore($full, 'replace', false, 1);
counts_match(table_counts($pdo), $before, 'merge: baseline restored after experiment');

/* ── 7. Restore: jar scope ───────────────────────────────── */

section('restore: single jar');
$jarSnap = backup_build('jar', $jarId);
$pdo->prepare('DELETE FROM jars WHERE id = ?')->execute([$jarId]);
ok(table_counts($pdo)['jars'] === $before['jars'] - 1, 'setup: jar removed');
backup_restore($jarSnap, 'replace', false, 1);
counts_match(table_counts($pdo), $before, 'jar replace: jar + messages + views back');

// Jar merge: re-import as a NEW jar.
backup_restore($jarSnap, 'merge', false, 1);
$merged = table_counts($pdo);
ok($merged['jars'] === $before['jars'] + 1 && $merged['messages'] === $before['messages'] + count($jarSnap['data']['messages']), 'jar merge: new jar with copied messages');
backup_restore($full, 'replace', false, 1);
counts_match(table_counts($pdo), $before, 'jar merge: baseline restored');

/* ── 8. Failure atomicity ────────────────────────────────── */

section('failure atomicity');
$bad = $full;
$bad['data']['messages'][0]['jar_id'] = 987654;
$bad['meta']['checksum'] = 'sha256:' . backup_checksum($bad['data']);
$bad['meta']['counts']['messages'] = count($bad['data']['messages']);

$threw = false;
try {
    backup_restore($bad, 'replace', false, 1);
} catch (BackupRestoreError) {
    $threw = true;
}
ok($threw, 'bad snapshot: restore threw');
counts_match(table_counts($pdo), $before, 'bad snapshot: database untouched');

// A message too big for the TEXT column must fail the whole import.
$toobig = $full;
$toobig['data']['messages'][0]['body'] = str_repeat('x', 70000);
$toobig['meta']['checksum'] = 'sha256:' . backup_checksum($toobig['data']);
$vtb = backup_validate($toobig);
ok(!$vtb['ok'], 'oversized body caught at validation');

/* ── 9. Performance: synthetic large dataset ─────────────── */

section('performance: synthetic 5,000 messages');

// Add 50 jars × 100 messages (plus a view each) — seeded with chunked
// multi-row INSERTs so setup itself is fast. Times export + replace.
$stmt = $pdo->prepare('INSERT INTO jars (name, category, description, emoji, theme_color, is_active, display_order, created_at, updated_at)
                       VALUES (:name, :category, NULL, NULL, NULL, 1, 0, NOW(), NOW())');
$synthJarIds = [];
for ($i = 1; $i <= 50; $i++) {
    $stmt->execute(['name' => "Perf jar $i", 'category' => "Perf group"]);
    $synthJarIds[] = (int)$pdo->lastInsertId();
}

$msgCols = ['jar_id', 'body', 'is_active', 'created_at', 'updated_at'];
$viewCols = ['user_id', 'message_id', 'viewed_at'];
$now = date('Y-m-d H:i:s');
foreach ($synthJarIds as $jid) {
    $msgRows = [];
    for ($k = 0; $k < 100; $k++) {
        $msgRows[] = [
            'jar_id' => $jid,
            'body' => "Message $k for jar $jid — " . str_repeat('lorem ipsum dolor ', 20),
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    backup_batch_insert($pdo, 'messages', $msgCols, $msgRows);
}

// One view for every third message of the synthetic jars.
$midStmt = $pdo->prepare('SELECT id FROM messages WHERE jar_id IN (' . implode(',', $synthJarIds) . ') ORDER BY id');
$midStmt->execute();
$viewRows = [];
foreach ($midStmt->fetchAll(PDO::FETCH_COLUMN) as $n => $mid) {
    if ($n % 3 === 0) {
        $viewRows[] = ['user_id' => $userId, 'message_id' => (int)$mid, 'viewed_at' => $now];
    }
}
backup_batch_insert($pdo, 'message_views', $viewCols, $viewRows);
$synthCounts = table_counts($pdo);
echo '  with synthetic data: ' . json_encode($synthCounts) . "\n";

$t0 = microtime(true);
$bigExport = backup_build('full');
$buildMs = (int)round((microtime(true) - $t0) * 1000);

$t0 = microtime(true);
$bigJson = backup_encode($bigExport);
$encodeMs = (int)round((microtime(true) - $t0) * 1000);
echo '  export: ' . number_format(strlen($bigJson) / 1024 / 1024, 2) . " MB, build {$buildMs} ms, encode {$encodeMs} ms\n";

$vb = backup_validate($bigExport);
ok($vb['ok'], 'large snapshot validates');

$t0 = microtime(true);
$report = backup_restore($bigExport, 'replace', false, 1);
$restoreMs = (int)round((microtime(true) - $t0) * 1000);
echo "  restore: {$restoreMs} ms\n";
ok($report['messages'] === $synthCounts['messages'], 'large restore: message count');
ok($report['views'] === $synthCounts['views'], 'large restore: view count');
counts_match(table_counts($pdo), $synthCounts, 'large restore: tables match');

$t0 = microtime(true);
backup_restore($bigExport, 'merge', false, 1);
$mergeMs = (int)round((microtime(true) - $t0) * 1000);
echo "  merge: {$mergeMs} ms\n";
ok(table_counts($pdo)['jars'] === $synthCounts['jars'] * 2, 'large merge: doubled');

/* ── 10. Restore the starting state ─────────────────────── */

section('cleanup');
backup_restore($full, 'replace', false, 1);
counts_match(table_counts($pdo), $before, 'database restored to starting state');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
