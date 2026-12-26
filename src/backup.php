<?php
declare(strict_types=1);

/**
 * Backup & restore — JSON snapshots of the site's data.
 *
 * Format (version 2): one UTF-8 JSON file.
 *   meta  — what it is, when it was made, how many rows, integrity checksum
 *   data  — the actual rows: users, jars, messages, message_views
 *
 * Export is three indexed-free full-table reads and one json_encode, streamed
 * straight to the browser: a whole-site snapshot costs the server milliseconds,
 * not minutes. (The previous design screenshotted every message card in the
 * admin's browser with html2canvas and proxied every attached image — slow,
 * and it produced pictures no one could restore from.)
 *
 * Restore validates the file first (shape, version, checksum, every row's
 * types/lengths/references), then imports inside a single transaction:
 *   replace — wipes the tables and re-inserts with the original ids, so links,
 *             unlock dates and the "she has already seen this one" history all
 *             come back exactly as they were
 *   merge   — appends everything as brand-new rows (nothing existing is touched)
 * Either way it is all-or-nothing: any failure rolls the whole import back.
 *
 * Attachments (ImageKit images, YouTube videos, links) are stored in the
 * database as URLs/ids, and those URLs are the data — a backup carries them
 * verbatim. Nothing needs re-uploading; the media itself lives on ImageKit.
 */

const BACKUP_FORMAT  = 'messagejar-backup';
const BACKUP_VERSION = 2;

/** Chunk size for multi-row INSERT batches during a restore. */
const BACKUP_INSERT_CHUNK = 200;

/** Columns copied out of each table, in order. */
const BACKUP_TABLES = [
    'users'         => ['id', 'username', 'password_hash', 'role', 'created_at', 'last_login_at'],
    'jars'          => ['id', 'name', 'category', 'description', 'emoji', 'theme_color',
                        'is_active', 'display_order', 'created_at', 'updated_at'],
    'messages'      => ['id', 'jar_id', 'body', 'image_url', 'youtube_id', 'external_url',
                        'unlock_at', 'expires_at', 'is_active', 'created_at', 'updated_at'],
    'message_views' => ['id', 'user_id', 'message_id', 'viewed_at'],
];

/**
 * Slugify a name for use in a download filename.
 * "Feelings & More!" → "feelings-more"
 */
function backup_slug(string $name): string
{
    $slug = strtolower($name);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? $slug : 'jar';
}

/** Filename for a snapshot, e.g. message-jar-full-2026-12-26-0415.json */
function backup_filename(string $scope, ?string $jarName = null): string
{
    $who  = $scope === 'jar' ? backup_slug((string)$jarName) : 'full';
    $date = date('Y-m-d-Hi');
    return "message-jar-{$who}-{$date}.json";
}

/**
 * Read a whole table (or the rows belonging to one jar) as plain arrays.
 * One query per table — that is the entire export cost.
 */
function backup_fetch_rows(string $table, ?int $jarId = null): array
{
    $cols = BACKUP_TABLES[$table];

    if ($jarId === null) {
        $sql = 'SELECT ' . implode(', ', $cols) . " FROM {$table} ORDER BY id";
        return db()->query($sql)->fetchAll();
    }

    if ($table === 'users') {
        // View history is only meaningful for the users behind it, and a jar
        // snapshot has no user rows: views ride along with their messages.
        return [];
    }

    if ($table === 'jars') {
        $stmt = db()->prepare(
            'SELECT ' . implode(', ', $cols) . ' FROM jars WHERE id = ? ORDER BY id'
        );
        $stmt->execute([$jarId]);
        return $stmt->fetchAll();
    }

    if ($table === 'messages') {
        $stmt = db()->prepare(
            'SELECT ' . implode(', ', $cols) . ' FROM messages WHERE jar_id = ? ORDER BY id'
        );
        $stmt->execute([$jarId]);
        return $stmt->fetchAll();
    }

    // message_views for this jar's messages.
    $stmt = db()->prepare(
        'SELECT v.id, v.user_id, v.message_id, v.viewed_at
         FROM message_views v
         JOIN messages m ON m.id = v.message_id
         WHERE m.jar_id = ?
         ORDER BY v.id'
    );
    $stmt->execute([$jarId]);
    return $stmt->fetchAll();
}

/**
 * Build a complete snapshot (scope 'full') or a single-jar snapshot.
 */
function backup_build(string $scope, ?int $jarId = null): array
{
    $data = [];
    foreach (array_keys(BACKUP_TABLES) as $table) {
        $data[$table] = backup_fetch_rows($table, $scope === 'jar' ? $jarId : null);
    }

    $images = $youtube = $links = 0;
    foreach ($data['messages'] as $m) {
        if (($m['image_url']    ?? '') !== '') { $images++;  }
        if (($m['youtube_id']   ?? '') !== '') { $youtube++; }
        if (($m['external_url'] ?? '') !== '') { $links++;   }
    }

    return [
        'meta' => [
            'format'      => BACKUP_FORMAT,
            'version'     => BACKUP_VERSION,
            'scope'       => $scope,
            'jar_id'      => $scope === 'jar' ? $jarId : null,
            'jar_name'    => $scope === 'jar'
                ? (string)($data['jars'][0]['name'] ?? '')
                : null,
            'exported_at' => gmdate('c'),
            'counts'      => [
                'users'         => count($data['users']),
                'jars'          => count($data['jars']),
                'messages'      => count($data['messages']),
                'message_views' => count($data['message_views']),
            ],
            'attachments' => ['images' => $images, 'youtube' => $youtube, 'links' => $links],
            'checksum'    => 'sha256:' . backup_checksum($data),
        ],
        'data' => $data,
    ];
}

/**
 * Canonical JSON of the data section — the same bytes every time, so a
 * mismatch proves the file was edited, corrupted or cut off mid-download.
 */
function backup_checksum(array $data): string
{
    return hash('sha256', json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?: '');
}

/** Serialize a snapshot for download. */
function backup_encode(array $snapshot): string
{
    return json_encode(
        $snapshot,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?: '';
}

/** Send a snapshot as a file download. Called from the download endpoint. */
function backup_send(array $snapshot): never
{
    $json = backup_encode($snapshot);
    $name = backup_filename(
        (string)$snapshot['meta']['scope'],
        $snapshot['meta']['jar_name'] ?? null
    );

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($json));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $json;
    exit;
}

/**
 * Row counts currently in the database, for the backup page.
 * Four COUNT queries — cheap, and they make the page honest about size.
 */
function backup_live_counts(): array
{
    $row = db()->query(
        'SELECT (SELECT COUNT(*) FROM users)         AS users,
                (SELECT COUNT(*) FROM jars)          AS jars,
                (SELECT COUNT(*) FROM messages)      AS messages,
                (SELECT COUNT(*) FROM message_views) AS views,
                (SELECT COUNT(*) FROM messages WHERE image_url IS NOT NULL AND image_url <> \'\')  AS images,
                (SELECT COUNT(*) FROM messages WHERE youtube_id IS NOT NULL AND youtube_id <> \'\') AS youtube,
                (SELECT COUNT(*) FROM messages WHERE external_url IS NOT NULL AND external_url <> \'\') AS links'
    )->fetch();

    return [
        'users'   => (int)($row['users']   ?? 0),
        'jars'    => (int)($row['jars']    ?? 0),
        'messages'=> (int)($row['messages']?? 0),
        'views'   => (int)($row['views']   ?? 0),
        'images'  => (int)($row['images']  ?? 0),
        'youtube' => (int)($row['youtube'] ?? 0),
        'links'   => (int)($row['links']   ?? 0),
    ];
}

/* ============================================================
 * Validation
 * ============================================================ */

/**
 * Validate a decoded snapshot.
 *
 * Returns:
 *   ok       bool   — can this be restored?
 *   errors   string[] — hard blockers (nothing will be imported)
 *   warnings string[] — odd but restorable
 *   report   {...}  — what the file contains, for the preview UI
 */
function backup_validate(array $snapshot): array
{
    $errors   = [];
    $warnings = [];

    $meta = $snapshot['meta'] ?? null;
    $data = $snapshot['data'] ?? null;

    if (!is_array($meta) || ($meta['format'] ?? null) !== BACKUP_FORMAT) {
        return [
            'ok' => false,
            'errors' => ['This file is not a Message Jar backup.'],
            'warnings' => [],
            'report' => [],
        ];
    }

    $version = (int)($meta['version'] ?? 0);
    if ($version > BACKUP_VERSION) {
        return [
            'ok' => false,
            'errors' => ["This backup was made by a newer version of the site (format v{$version}). Update the site first."],
            'warnings' => [],
            'report' => [],
        ];
    }
    if ($version < BACKUP_VERSION) {
        $warnings[] = "Backup format v{$version} (this site writes v" . BACKUP_VERSION . ').';
    }

    if (!is_array($data)) {
        return [
            'ok' => false,
            'errors' => ['The backup has no data section.'],
            'warnings' => $warnings,
            'report' => [],
        ];
    }

    $scope = (string)($meta['scope'] ?? 'full');
    if (!in_array($scope, ['full', 'jar'], true)) {
        $errors[] = 'Unknown backup scope.';
    }

    // Normalise each table to a list of arrays; drop unknown keys loudly.
    $tables = [];
    foreach (array_keys(BACKUP_TABLES) as $table) {
        $rows = $data[$table] ?? [];
        if (!is_array($rows)) {
            $errors[] = "Table '{$table}' is not a list.";
            $rows = [];
        }
        $tables[$table] = array_values(array_filter($rows, 'is_array'));
    }

    // ---- Integrity: checksum and counts -------------------------------
    $declaredChecksum = (string)($meta['checksum'] ?? '');
    if ($declaredChecksum !== '') {
        $actual = 'sha256:' . backup_checksum([
            'users' => $tables['users'], 'jars' => $tables['jars'],
            'messages' => $tables['messages'], 'message_views' => $tables['message_views'],
        ]);
        if (!hash_equals($declaredChecksum, $actual)) {
            $errors[] = 'Integrity check failed — the file was edited, corrupted, or downloaded incompletely. Restore refused.';
        }
    } else {
        $warnings[] = 'No checksum in the file (hand-edited or older export); contents could not be verified.';
    }

    $declaredCounts = is_array($meta['counts'] ?? null) ? $meta['counts'] : [];
    foreach (array_keys($tables) as $table) {
        if (isset($declaredCounts[$table]) && (int)$declaredCounts[$table] !== count($tables[$table])) {
            $errors[] = "Row count mismatch in {$table}: header says {$declaredCounts[$table]}, file has " . count($tables[$table]) . '.';
        }
    }

    // ---- Row-level checks --------------------------------------------
    $jarIds = [];
    foreach ($tables['jars'] as $i => $row) {
        $where = 'jar #' . ($i + 1);
        $id = (int)($row['id'] ?? 0);
        if ($id < 1) {
            $errors[] = "{$where}: missing id.";
            continue;
        }
        if (isset($jarIds[$id])) {
            $errors[] = "Duplicate jar id {$id} in the backup.";
            continue;
        }
        $jarIds[$id] = true;

        $name = (string)($row['name'] ?? '');
        if (trim($name) === '') {
            $errors[] = "Jar {$id}: name is empty.";
        } elseif (mb_strlen($name) > 100) {
            $errors[] = "Jar {$id}: name is longer than 100 characters.";
        }
        if (isset($row['category']) && $row['category'] !== null && mb_strlen((string)$row['category']) > 50) {
            $errors[] = "Jar {$id}: category longer than 50 characters.";
        }
        if (isset($row['description']) && $row['description'] !== null && mb_strlen((string)$row['description']) > 255) {
            $errors[] = "Jar {$id}: description longer than 255 characters.";
        }
        if (isset($row['emoji']) && $row['emoji'] !== null && mb_strlen((string)$row['emoji']) > 16) {
            $errors[] = "Jar {$id}: emoji longer than 16 characters.";
        }
        $color = $row['theme_color'] ?? null;
        if ($color !== null && $color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', (string)$color)) {
            $warnings[] = "Jar {$id}: theme color '{$color}' is not a #rrggbb hex.";
        }
        backup_check_dates($row, "Jar {$id}", $errors);
    }

    $msgIds = [];
    $orphanViews = 0;
    foreach ($tables['messages'] as $m) {
        $id = (int)($m['id'] ?? 0);
        if ($id < 1) {
            $errors[] = 'Message with no id.';
            continue;
        }
        if (isset($msgIds[$id])) {
            $errors[] = "Duplicate message id {$id} in the backup.";
            continue;
        }
        $msgIds[$id] = true;

        $jarId = (int)($m['jar_id'] ?? 0);
        if (!isset($jarIds[$jarId])) {
            $errors[] = "Message {$id} belongs to jar {$jarId}, which is not in this backup.";
        }
        if (!isset($m['body']) || !is_string($m['body'])) {
            $errors[] = "Message {$id}: body is missing.";
        } elseif (strlen($m['body']) > 65535) {
            $errors[] = "Message {$id}: body is longer than the database column can hold.";
        }

        foreach (['image_url', 'external_url'] as $col) {
            $v = $m[$col] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (strlen((string)$v) > 500) {
                $errors[] = "Message {$id}: {$col} longer than 500 characters.";
            } elseif (!preg_match('#^https?://#i', (string)$v)) {
                $warnings[] = "Message {$id}: {$col} does not look like a web address.";
            }
        }
        $yt = $m['youtube_id'] ?? null;
        if ($yt !== null && $yt !== '' && !preg_match('/^[A-Za-z0-9_-]{11}$/', (string)$yt)) {
            $warnings[] = "Message {$id}: youtube id '{$yt}' is not 11 characters.";
        }
        backup_check_dates($m, "Message {$id}", $errors);
    }

    foreach ($tables['message_views'] as $v) {
        if (!isset($msgIds[(int)($v['message_id'] ?? 0)])) {
            $orphanViews++;
        }
        backup_check_dates($v, 'View row', $errors);
    }
    if ($orphanViews > 0) {
        $warnings[] = "{$orphanViews} view record(s) point at messages that are not in this backup; they will be skipped.";
    }

    foreach ($tables['users'] as $u) {
        if ((int)($u['id'] ?? 0) < 1) {
            $errors[] = 'User with no id.';
            continue;
        }
        if (trim((string)($u['username'] ?? '')) === '') {
            $errors[] = 'User #' . (int)$u['id'] . ': username is empty.';
        }
        if (mb_strlen((string)($u['username'] ?? '')) > 50) {
            $errors[] = 'User #' . (int)$u['id'] . ': username longer than 50 characters.';
        }
        if (!in_array((string)($u['role'] ?? ''), ['admin', 'user'], true)) {
            $errors[] = 'User #' . (int)$u['id'] . ": role '" . (string)($u['role'] ?? '') . "' is not admin or user.";
        }
        if (strlen((string)($u['password_hash'] ?? '')) > 255) {
            $errors[] = 'User #' . (int)$u['id'] . ': password hash too long.';
        }
    }

    if ($scope === 'jar' && count($tables['jars']) !== 1) {
        $errors[] = 'A single-jar backup must contain exactly one jar.';
    }
    if ($scope === 'jar') {
        $jarId = (int)($tables['jars'][0]['id'] ?? 0);
        foreach ($tables['messages'] as $m) {
            if ((int)($m['jar_id'] ?? 0) !== $jarId) {
                $errors[] = "Message " . (int)$m['id'] . " is not part of jar {$jarId}.";
            }
        }
    }

    $report = [
        'scope'        => $scope,
        'jar_name'     => $meta['jar_name'] ?? null,
        'exported_at'  => $meta['exported_at'] ?? null,
        'version'      => $version,
        'counts'       => [
            'users'         => count($tables['users']),
            'jars'          => count($tables['jars']),
            'messages'      => count($tables['messages']),
            'message_views' => count($tables['message_views']),
        ],
        'attachments'  => $meta['attachments'] ?? backup_count_attachments($tables['messages']),
        'checksum_ok'  => $declaredChecksum !== ''
            && hash_equals($declaredChecksum, 'sha256:' . backup_checksum($tables)),
    ];

    return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $warnings, 'report' => $report];
}

/** @param string[] $errors */
function backup_check_dates(array $row, string $where, array &$errors): void
{
    foreach (['created_at', 'updated_at', 'unlock_at', 'expires_at', 'last_login_at', 'viewed_at'] as $col) {
        $v = $row[$col] ?? null;
        if ($v === null || $v === '') {
            continue;
        }
        if (!backup_parse_datetime((string)$v)) {
            $errors[] = "{$where}: {$col} '{$v}' is not a valid date-time.";
        }
    }
}

/** Parse the date-times this app writes (and tolerate ISO-8601 exports). */
function backup_parse_datetime(string $value): ?string
{
    $value = trim($value);
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
    if ($dt === false) {
        $dt = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);
    }
    if ($dt === false) {
        try {
            $dt = new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }
    return $dt->format('Y-m-d H:i:s');
}

/** @return array{images:int,youtube:int,links:int} */
function backup_count_attachments(array $messages): array
{
    $out = ['images' => 0, 'youtube' => 0, 'links' => 0];
    foreach ($messages as $m) {
        if (($m['image_url']    ?? '') !== '') { $out['images']++;  }
        if (($m['youtube_id']   ?? '') !== '') { $out['youtube']++; }
        if (($m['external_url'] ?? '') !== '') { $out['links']++;   }
    }
    return $out;
}

/**
 * Read an uploaded backup file and validate it.
 * Returns the backup_validate() shape, or an error-shaped array.
 */
function backup_read_upload(array $file): array
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $why = match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server accepts for an upload.',
            UPLOAD_ERR_PARTIAL   => 'The upload was interrupted — try again.',
            UPLOAD_ERR_NO_FILE   => 'No file was chosen.',
            default              => 'The upload failed (code ' . $err . ').',
        };
        return ['ok' => false, 'errors' => [$why], 'warnings' => [], 'report' => []];
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'errors' => ['The uploaded file could not be read.'], 'warnings' => [], 'report' => []];
    }

    $raw = file_get_contents($tmp);
    if (!is_string($raw) || $raw === '') {
        return ['ok' => false, 'errors' => ['The file is empty.'], 'warnings' => [], 'report' => []];
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        return ['ok' => false, 'errors' => ['The file is not valid UTF-8 text.'], 'warnings' => [], 'report' => []];
    }

    $snapshot = json_decode($raw, true);
    if (!is_array($snapshot)) {
        return [
            'ok' => false,
            'errors' => ['This is not readable JSON. Old PNG/ZIP exports cannot be restored — only .json backups.'],
            'warnings' => [],
            'report' => [],
        ];
    }

    $result = backup_validate($snapshot);
    $result['snapshot'] = $snapshot;
    return $result;
}

/* ============================================================
 * Restore
 * ============================================================ */

/**
 * Thrown when a restore refuses to run or fails partway (and rolled back).
 */
class BackupRestoreError extends RuntimeException {}

/**
 * Multi-row INSERT in chunks — one statement per 200 rows keeps a big
 * restore to a handful of round-trips instead of thousands.
 *
 * @param string[] $cols
 * @param array[]  $rows  each row keyed by the same cols
 */
function backup_batch_insert(PDO $pdo, string $table, array $cols, array $rows): int
{
    if ($rows === []) {
        return 0;
    }

    $inserted = 0;
    foreach (array_chunk($rows, BACKUP_INSERT_CHUNK) as $chunk) {
        $placeholders = [];
        $params       = [];
        foreach ($chunk as $row) {
            $rowPlaceholders = [];
            foreach ($cols as $col) {
                $key = "{$col}_{$inserted}";
                $rowPlaceholders[] = ':' . $key;
                $params[$key]      = $row[$col];
            }
            $placeholders[] = '(' . implode(', ', $rowPlaceholders) . ')';
            $inserted++;
        }

        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES '
             . implode(', ', $placeholders);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }

    return $inserted;
}

/**
 * Same as backup_batch_insert, for tables where the caller must know the
 * new ids (merge mode: view history has to be re-attached to its message).
 *
 * InnoDB hands out contiguous ids inside one multi-row INSERT, so a chunk
 * starting at lastInsertId() covers firstId .. firstId + chunkSize - 1.
 *
 * @param string[] $cols
 * @param array[]  $rows        each row keyed by the same cols (no id column)
 * @param int[]    $sourceIds   snapshot id of the row at the same index
 * @return array{0:int,1:array<int,int>}  inserted count + snapshotId => newId map
 */
function backup_batch_insert_mapped(PDO $pdo, string $table, array $cols, array $rows, array $sourceIds): array
{
    if ($rows === []) {
        return [0, []];
    }
    if (count($rows) !== count($sourceIds)) {
        throw new BackupRestoreError('Internal error: row/id mismatch while importing.');
    }

    $inserted = 0;
    $map      = [];
    foreach (array_chunk($rows, BACKUP_INSERT_CHUNK) as $offset => $chunk) {
        $placeholders = [];
        $params       = [];
        foreach ($chunk as $row) {
            $rowPlaceholders = [];
            foreach ($cols as $col) {
                $key = "{$col}_{$inserted}";
                $rowPlaceholders[] = ':' . $key;
                $params[$key]      = $row[$col];
            }
            $placeholders[] = '(' . implode(', ', $rowPlaceholders) . ')';
            $inserted++;
        }

        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES '
             . implode(', ', $placeholders);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $firstId = (int)$pdo->lastInsertId();
        if ($firstId <= 0) {
            throw new BackupRestoreError('Could not track the ids created by the import.');
        }
        foreach ($chunk as $k => $_) {
            $map[$sourceIds[$offset * BACKUP_INSERT_CHUNK + $k]] = $firstId + $k;
        }
    }

    return [$inserted, $map];
}

/** Normalise a snapshot's rows into insert-ready rows for a table. */
function backup_prep_rows(string $table, array $rows, array $idMap = []): array
{
    $out = [];
    foreach ($rows as $r) {
        switch ($table) {
            case 'users':
                $out[] = [
                    'id'            => (int)$r['id'],
                    'username'      => (string)$r['username'],
                    'password_hash' => (string)($r['password_hash'] ?? ''),
                    'role'          => (string)$r['role'] === 'admin' ? 'admin' : 'user',
                    'created_at'    => backup_parse_datetime((string)($r['created_at'] ?? ''))
                                        ?? date('Y-m-d H:i:s'),
                    'last_login_at' => $r['last_login_at'] ?? null
                        ? backup_parse_datetime((string)$r['last_login_at']) : null,
                ];
                break;

            case 'jars':
                $out[] = [
                    'id'            => (int)$r['id'],
                    'name'          => (string)$r['name'],
                    'category'      => ($r['category']      ?? null) !== null && $r['category']      !== '' ? (string)$r['category']      : null,
                    'description'   => ($r['description']   ?? null) !== null && $r['description']   !== '' ? (string)$r['description']   : null,
                    'emoji'         => ($r['emoji']         ?? null) !== null && $r['emoji']         !== '' ? (string)$r['emoji']         : null,
                    'theme_color'   => ($r['theme_color']   ?? null) !== null && $r['theme_color']   !== '' ? (string)$r['theme_color']   : null,
                    'is_active'     => (int)!!(int)($r['is_active'] ?? 1),
                    'display_order' => (int)($r['display_order'] ?? 0),
                    'created_at'    => backup_parse_datetime((string)($r['created_at'] ?? '')) ?? date('Y-m-d H:i:s'),
                    'updated_at'    => backup_parse_datetime((string)($r['updated_at'] ?? '')) ?? date('Y-m-d H:i:s'),
                ];
                break;

            case 'messages':
                $newJar = $idMap['jars'][(int)$r['jar_id']] ?? null;
                $out[] = [
                    'id'           => (int)$r['id'],
                    'jar_id'       => (int)($newJar ?? $r['jar_id']),
                    'body'         => (string)($r['body'] ?? ''),
                    'image_url'    => ($r['image_url']    ?? null) !== null && $r['image_url']    !== '' ? (string)$r['image_url']    : null,
                    'youtube_id'   => ($r['youtube_id']   ?? null) !== null && $r['youtube_id']   !== '' ? (string)$r['youtube_id']   : null,
                    'external_url' => ($r['external_url'] ?? null) !== null && $r['external_url'] !== '' ? (string)$r['external_url'] : null,
                    'unlock_at'    => ($r['unlock_at']    ?? null) !== null && $r['unlock_at']    !== '' ? backup_parse_datetime((string)$r['unlock_at'])    : null,
                    'expires_at'   => ($r['expires_at']   ?? null) !== null && $r['expires_at']   !== '' ? backup_parse_datetime((string)$r['expires_at'])   : null,
                    'is_active'    => (int)!!(int)($r['is_active'] ?? 1),
                    'created_at'   => backup_parse_datetime((string)($r['created_at'] ?? '')) ?? date('Y-m-d H:i:s'),
                    'updated_at'   => backup_parse_datetime((string)($r['updated_at'] ?? '')) ?? date('Y-m-d H:i:s'),
                ];
                break;

            case 'message_views':
                $out[] = [
                    'id'         => (int)($r['id'] ?? 0),
                    'user_id'    => (int)($idMap['users'][(int)$r['user_id']] ?? $r['user_id']),
                    'message_id' => (int)($idMap['messages'][(int)$r['message_id']] ?? $r['message_id']),
                    'viewed_at'  => backup_parse_datetime((string)($r['viewed_at'] ?? '')) ?? date('Y-m-d H:i:s'),
                ];
                break;
        }
    }
    return $out;
}

/**
 * Import a validated snapshot.
 *
 * @param string $mode  'replace' | 'merge'
 * @param bool   $includeUsers  replace mode only: also restore logins
 * @return array report of what landed, for the UI
 * @throws BackupRestoreError  nothing is left half-imported
 */
function backup_restore(array $snapshot, string $mode, bool $includeUsers, int $currentUserId): array
{
    $validation = backup_validate($snapshot);
    if (!$validation['ok']) {
        throw new BackupRestoreError(implode(' ', $validation['errors']));
    }

    $data  = $snapshot['data'];
    $scope = (string)$snapshot['meta']['scope'];
    $pdo   = db();
    $t0    = microtime(true);

    $jars          = backup_prep_rows('jars',    is_array($data['jars'] ?? [])    ? $data['jars']    : []);
    $messages      = backup_prep_rows('messages',is_array($data['messages'] ?? []) ? $data['messages']: []);
    $views         = backup_prep_rows('message_views', is_array($data['message_views'] ?? []) ? $data['message_views'] : []);
    $users         = backup_prep_rows('users',   is_array($data['users'] ?? [])    ? $data['users']   : []);

    $report = [
        'mode' => $mode, 'scope' => $scope,
        'jars' => 0, 'messages' => 0, 'views' => 0, 'views_skipped' => 0,
        'users' => 0, 'users_skipped' => 0,
    ];

    // What the tables hold right now — the merge-mode verification target
    // is "before + imported", replace-mode is just "imported".
    $pre = $pdo->query(
        'SELECT (SELECT COUNT(*) FROM jars) AS jars,
                (SELECT COUNT(*) FROM messages) AS messages'
    )->fetch();
    $pre = ['jars' => (int)$pre['jars'], 'messages' => (int)$pre['messages']];

    $pdo->beginTransaction();
    try {
        $idMap = ['users' => [], 'jars' => [], 'messages' => []];

        if ($mode === 'merge') {
            // ---- Append everything as new rows; existing data untouched.
            $usernameMap = [];
            foreach ($pdo->query('SELECT id, username FROM users')->fetchAll() as $u) {
                $usernameMap[mb_strtolower((string)$u['username'])] = (int)$u['id'];
            }
            foreach ($users as $u) {
                $existing = $usernameMap[mb_strtolower($u['username'])] ?? null;
                if ($existing !== null) {
                    $idMap['users'][(int)$u['id']] = $existing;   // same person, keep their id
                    $report['users_skipped']++;
                    continue;
                }
                $params = $u;
                unset($params['id']);
                $pdo->prepare(
                    'INSERT INTO users (username, password_hash, role, created_at, last_login_at)
                     VALUES (:username, :password_hash, :role, :created_at, :last_login_at)'
                )->execute($params);
                $idMap['users'][(int)$u['id']] = (int)$pdo->lastInsertId();
                $report['users']++;
            }

            foreach ($jars as $j) {
                $params = $j;
                unset($params['id']);
                $pdo->prepare(
                    'INSERT INTO jars (name, category, description, emoji, theme_color,
                                       is_active, display_order, created_at, updated_at)
                     VALUES (:name, :category, :description, :emoji, :theme_color,
                             :is_active, :display_order, :created_at, :updated_at)'
                )->execute($params);
                $idMap['jars'][(int)$j['id']] = (int)$pdo->lastInsertId();
                $report['jars']++;
            }

            $msgCols = ['jar_id', 'body', 'image_url', 'youtube_id', 'external_url',
                        'unlock_at', 'expires_at', 'is_active', 'created_at', 'updated_at'];
            $msgRows = [];
            $msgSourceIds = [];
            foreach ($messages as $m) {
                $jarId = $idMap['jars'][(int)$m['jar_id']] ?? null;
                if ($jarId === null) {
                    throw new BackupRestoreError('A message in the backup has no jar to attach to.');
                }
                $row = $m;
                unset($row['id']);
                $row['jar_id'] = $jarId;
                $msgRows[]      = $row;
                $msgSourceIds[] = (int)$m['id'];
            }
            [$inserted, $map] = backup_batch_insert_mapped($pdo, 'messages', $msgCols, $msgRows, $msgSourceIds);
            $idMap['messages'] = $map;
            $report['messages'] = $inserted;
        } else {
            // ---- Replace: wipe, then re-insert with the original ids.
            if ($scope === 'jar') {
                $jarId = (int)$jars[0]['id'];
                $pdo->prepare('DELETE FROM jars WHERE id = ?')->execute([$jarId]);
                // Users are untouched in a jar restore: map every existing
                // account id to itself so its view history still imports.
                foreach ($pdo->query('SELECT id FROM users')->fetchAll() as $u) {
                    $idMap['users'][(int)$u['id']] = (int)$u['id'];
                }
                $report['users_skipped'] = count($users);
            } else {
                $pdo->exec('DELETE FROM message_views');
                $pdo->exec('DELETE FROM messages');
                $pdo->exec('DELETE FROM jars');

                if ($includeUsers) {
                    // Never delete the account that is logged in right now:
                    // a restore must not be able to lock its own admin out.
                    $pdo->prepare('DELETE FROM users WHERE id <> ?')->execute([$currentUserId]);
                    $keepIds = [];
                    foreach ($pdo->query('SELECT id, username FROM users')->fetchAll() as $u) {
                        $keepIds[mb_strtolower((string)$u['username'])] = (int)$u['id'];
                    }
                    foreach ($users as $u) {
                        $oldId = (int)$u['id'];
                        $keep  = $keepIds[mb_strtolower($u['username'])] ?? null;
                        if ($keep !== null) {
                            $idMap['users'][$oldId] = $keep;
                            $report['users_skipped']++;
                            continue;
                        }
                        if ($oldId === $currentUserId) {
                            // Same id but a different account: give it a fresh
                            // id rather than impersonating the logged-in admin.
                            $params = $u;
                            unset($params['id']);
                            $pdo->prepare(
                                'INSERT INTO users (username, password_hash, role, created_at, last_login_at)
                                 VALUES (:username, :password_hash, :role, :created_at, :last_login_at)'
                            )->execute($params);
                            $idMap['users'][$oldId] = (int)$pdo->lastInsertId();
                            $report['users']++;
                            continue;
                        }
                        $pdo->prepare(
                            'INSERT INTO users (id, username, password_hash, role, created_at, last_login_at)
                             VALUES (:id, :username, :password_hash, :role, :created_at, :last_login_at)'
                        )->execute($u);
                        $idMap['users'][$oldId] = $oldId;
                        $report['users']++;
                    }
                } else {
                    // Users stay as they are; views only import for ids that exist.
                    foreach ($pdo->query('SELECT id FROM users')->fetchAll() as $u) {
                        $idMap['users'][(int)$u['id']] = (int)$u['id'];
                    }
                    $report['users_skipped'] = count($users);
                }
            }

            backup_batch_insert($pdo, 'jars', ['id', 'name', 'category', 'description', 'emoji',
                'theme_color', 'is_active', 'display_order', 'created_at', 'updated_at'], $jars);
            foreach ($jars as $j) {
                $idMap['jars'][(int)$j['id']] = (int)$j['id'];
            }
            $report['jars'] = count($jars);

            backup_batch_insert($pdo, 'messages', ['id', 'jar_id', 'body', 'image_url', 'youtube_id',
                'external_url', 'unlock_at', 'expires_at', 'is_active', 'created_at', 'updated_at'], $messages);
            foreach ($messages as $m) {
                $idMap['messages'][(int)$m['id']] = (int)$m['id'];
            }
            $report['messages'] = count($messages);
        }

        // ---- View history last: it leans on both users and messages.
        if ($views !== []) {
            $importViews = [];
            $skipped = 0;
            foreach ($views as $v) {
                $userId    = (int)$v['user_id'];
                $messageId = (int)$v['message_id'];
                if (!isset($idMap['messages'][$messageId])) {
                    $skipped++;
                    continue;
                }
                if (!isset($idMap['users'][$userId])) {
                    // That account does not exist after this restore.
                    $skipped++;
                    continue;
                }
                $row = ['user_id' => $idMap['users'][$userId], 'message_id' => $messageId, 'viewed_at' => $v['viewed_at']];
                if ($mode === 'replace') {
                    $row['id'] = (int)$v['id'];
                }
                $importViews[] = $row;
            }
            $report['views_skipped'] = $skipped;

            if ($importViews !== []) {
                $cols = $mode === 'replace'
                    ? ['id', 'user_id', 'message_id', 'viewed_at']
                    : ['user_id', 'message_id', 'viewed_at'];
                $report['views'] = backup_batch_insert($pdo, 'message_views', $cols, $importViews);
            }
        }

        // ---- Prove the import before committing.
        backup_assert_counts($pdo, $scope, $report, $mode, $pre);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable) {
                // The connection itself died — nothing left to roll back.
            }
        }
        if ($e instanceof BackupRestoreError) {
            throw $e;
        }
        throw new BackupRestoreError('Restore failed and was rolled back: ' . $e->getMessage());
    }

    // AUTO_INCREMENT is not transactional; nudge it past the ids we just set
    // so the next jar/message can't collide with a restored row.
    if ($mode === 'replace') {
        backup_reset_auto_increment('jars');
        backup_reset_auto_increment('messages');
    }

    $report['elapsed_ms'] = (int)round((microtime(true) - $t0) * 1000);
    return $report;
}

/**
 * Fail loudly if the tables do not hold what the restore claims they do.
 * Runs inside the transaction, so a mismatch rolls the import back.
 */
function backup_assert_counts(PDO $pdo, string $scope, array $report, string $mode, array $pre = []): void
{
    if ($scope === 'jar') {
        return; // counts here are relative to a pre-existing, partly-filled DB
    }
    $row = $pdo->query(
        'SELECT (SELECT COUNT(*) FROM jars) AS jars,
                (SELECT COUNT(*) FROM messages) AS messages'
    )->fetch();
    $expJars     = $mode === 'merge' ? $pre['jars'] + $report['jars']     : $report['jars'];
    $expMessages = $mode === 'merge' ? $pre['messages'] + $report['messages'] : $report['messages'];
    if ((int)$row['jars'] !== $expJars || (int)$row['messages'] !== $expMessages) {
        throw new BackupRestoreError(sprintf(
            'Import verification failed: expected %d jars / %d messages, found %d / %d.',
            $expJars, $expMessages, (int)$row['jars'], (int)$row['messages']
        ));
    }
}

/** Push AUTO_INCREMENT above the highest restored id. */
function backup_reset_auto_increment(string $table): void
{
    $row = db()->query("SELECT COALESCE(MAX(id), 0) + 1 AS n FROM {$table}")->fetch();
    db()->exec("ALTER TABLE {$table} AUTO_INCREMENT = " . (int)($row['n'] ?? 1));
}

/* ============================================================
 * Shared helper
 * ============================================================ */

/**
 * HTTPS-only HTTP GET used by the ImageKit migration script
 * (scripts/migrate-imagekit-images.php). cURL first — allow_url_fopen is
 * usually disabled on shared hosting — stream wrapper as fallback.
 */
function backup_fetch_url(string $url, int $timeout = 30): ?string
{
    // HTTPS only, enforced by the callers' validation; still double-check
    // here so this helper is never the thing that lets http:// through.
    if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') {
        return null;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 4,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => 'MessageJar-Backup/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            // Refuse file://, ftp://, etc. at the transport level too.
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // No curl_close(): deprecated no-op since PHP 8.0; the handle
        // frees itself when it goes out of scope below.
        return ($body !== false && $code === 200) ? (string)$body : null;
    }

    if ((bool)ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'user_agent' => 'MessageJar-Backup/1.0',
                'follow_location' => 1,
                'max_redirects' => 4,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        return $body === false ? null : (string)$body;
    }

    return null;
}

/* ============================================================
 * Upload limit, for the UI
 * ============================================================ */

/** Largest backup file this server will accept, in bytes. */
function backup_upload_limit_bytes(): int
{
    $parse = static function (string $value): int {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $unit = strtoupper(substr($value, -1));
        $num  = (int)$value;
        return match ($unit) {
            'G' => $num * 1024 ** 3,
            'M' => $num * 1024 ** 2,
            'K' => $num * 1024,
            default => $num,
        };
    };

    $upload = $parse((string)ini_get('upload_max_filesize'));
    $post   = $parse((string)ini_get('post_max_size'));
    $limit  = min(array_filter([$upload, $post]));

    return $limit > 0 ? $limit : 2 * 1024 * 1024;
}


/* ============================================================
 * Photo pack (single PDF) — client-side capture support
 *
 * The JSON backup above is the restore artifact. The photo pack is
 * the keepsake: the admin's browser screenshots every message card
 * exactly as the site renders it (see public/admin/jar-photos.php +
 * assets/js/backup-pdf.js) and assembles the screenshots into one
 * PDF named after the jar. These helpers give that page same-origin
 * images, a manifest, and capture-ready card markup. No PHP image
 * extensions are involved.
 * ============================================================ */

/**
 * ImageKit URL tuned for capture: request a wider rendition so the
 * 2x screenshot stays sharp, but leave URLs that already carry
 * transformations (someone's ?tr=...) untouched.
 */
function backup_imagekit_display_url(string $url): string
{
    if (str_contains($url, '?')) {
        return $url;
    }
    return $url . '?tr=w-1600';
}

/**
 * YouTube thumbnail URLs for an 11-char video ID, or null if the ID
 * looks wrong.
 *
 * Returns [primary, fallback]: maxresdefault (1280px, 16:9) first,
 * falling back to mqdefault (320px, 16:9). Both are 16:9, which
 * matters because html2canvas does not implement object-fit — a 4:3
 * thumbnail (hqdefault) would visibly stretch inside the card's 16:9
 * video box. maxresdefault does not exist for every video, so the JS
 * side swaps to the fallback on load error.
 */
function backup_youtube_thumb_urls(string $id): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
        return null;
    }
    return [
        'https://i.ytimg.com/vi/' . $id . '/maxresdefault.jpg',
        'https://i.ytimg.com/vi/' . $id . '/mqdefault.jpg',
    ];
}

/**
 * URL of the admin image proxy for a source URL.
 */
function backup_proxy_url(string $url): string
{
    return '/admin/image-proxy.php?url=' . rawurlencode($url);
}

/**
 * May the proxy fetch this URL? Only images from OUR ImageKit
 * endpoint, plus YouTube thumbnails. Everything else — including
 * other people's ImageKit accounts — is refused.
 */
function backup_proxy_url_allowed(string $url): bool
{
    if (imagekit_url_ok($url)) {
        return true;
    }
    return (bool)preg_match(
        '#^https://(i\.ytimg\.com|img\.youtube\.com)/vi/[A-Za-z0-9_-]{11}/(maxres|mq|hq)default\.jpg$#',
        $url
    );
}

/**
 * Sniff the real image type from the bytes themselves — never trust
 * the upstream Content-Type header (or its absence).
 */
function backup_sniff_image_mime(string $bytes): ?string
{
    if ($bytes === '') {
        return null;
    }
    if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n"))     return 'image/png';
    if (str_starts_with($bytes, "\xFF\xD8\xFF"))          return 'image/jpeg';
    if (str_starts_with($bytes, 'GIF87a')
        || str_starts_with($bytes, 'GIF89a'))             return 'image/gif';
    if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF')
        && substr($bytes, 8, 4) === 'WEBP')                return 'image/webp';
    if (str_starts_with($bytes, 'BM'))                    return 'image/bmp';
    if (strlen($bytes) >= 12 && str_starts_with(substr($bytes, 4, 4), 'ftyp')) {
        return 'image/avif';
    }
    return null;
}

/**
 * Render one message as a capture-ready card.
 *
 * Mirrors render_message_card() class-for-class so the screenshot is
 * pixel-faithful to what she sees, with two deliberate differences:
 *   - image srcs point at the admin proxy (same-origin, so the
 *     canvas is not tainted and can be exported),
 *   - YouTube embeds become their thumbnail + play glyph (html2canvas
 *     cannot capture cross-origin iframes; the manifest keeps the URL).
 *
 * Expects the caller to have loaded the message row (messages_for_jar).
 */
function backup_card_html(array $msg): string
{
    $html = '<article class="msg-card">';

    $html .= '<div class="msg-body">' . nl2br(e((string)$msg['body'])) . '</div>';

    if (!empty($msg['image_url']) && imagekit_url_ok((string)$msg['image_url'])) {
        $src = backup_proxy_url(backup_imagekit_display_url((string)$msg['image_url']));
        $html .= '<figure class="msg-image">'
            . '<img src="' . e($src) . '" alt="">'
            . '</figure>';
    }

    if (!empty($msg['youtube_id'])) {
        $thumbs = backup_youtube_thumb_urls((string)$msg['youtube_id']);
        if ($thumbs !== null) {
            $html .= '<figure class="msg-video">'
                . '<img src="' . e(backup_proxy_url($thumbs[0])) . '"'
                . ' data-fallback-src="' . e(backup_proxy_url($thumbs[1])) . '"'
                . ' alt="">'
                . '<figcaption class="msg-video-caption">A little video for you ♫</figcaption>'
                . '</figure>';
        }
    }

    if (!empty($msg['external_url']) && is_https_url((string)$msg['external_url'])) {
        $label = link_label_for((string)$msg['external_url']);
        $html .= '<p class="msg-link">'
            . '<a href="' . e((string)$msg['external_url']) . '" '
            . 'target="_blank" rel="noopener noreferrer">'
            . e($label)
            . '</a></p>';
    }

    $html .= '</article>';
    return $html;
}

/**
 * Build the manifest embedded on the photo-export page and dropped
 * into the ZIP as messages.json. The JS side fills in `png` /
 * `png_captured` as it captures, so the manifest in the ZIP reflects
 * what actually made it in.
 */
function backup_manifest(array $jar, array $messages): array
{
    $out = [];
    foreach ($messages as $m) {
        $out[] = [
            'id'           => (int)$m['id'],
            'body'         => (string)$m['body'],
            'image_url'    => $m['image_url']    !== null ? (string)$m['image_url']    : null,
            'youtube_id'   => $m['youtube_id']   !== null ? (string)$m['youtube_id']   : null,
            'youtube_url'  => $m['youtube_id']   !== null
                ? 'https://www.youtube.com/watch?v=' . $m['youtube_id']
                : null,
            'external_url' => $m['external_url'] !== null ? (string)$m['external_url'] : null,
            'unlock_at'    => $m['unlock_at']    !== null ? (string)$m['unlock_at']    : null,
            'expires_at'   => $m['expires_at']   !== null ? (string)$m['expires_at']   : null,
            'is_active'    => (bool)$m['is_active'],
            'created_at'   => (string)$m['created_at'],
            'updated_at'   => (string)$m['updated_at'],
            'png'          => null,
            'png_captured' => false,
        ];
    }

    return [
        'jar' => [
            'id'          => (int)$jar['id'],
            'name'        => (string)$jar['name'],
            'category'    => $jar['category']    !== null ? (string)$jar['category']    : null,
            'description' => $jar['description'] !== null ? (string)$jar['description'] : null,
            'emoji'       => $jar['emoji']       !== null ? (string)$jar['emoji']       : null,
            'theme_color' => $jar['theme_color'] !== null ? (string)$jar['theme_color'] : null,
        ],
        'exported_at'   => gmdate('c'),
        'message_count' => count($out),
        'messages'      => $out,
    ];
}
