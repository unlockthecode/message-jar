<?php
declare(strict_types=1);

/**
 * CLI test for the ImageKit upload naming / organisation.
 *
 * Usage:
 *   php scripts/test-imagekit-naming.php
 *
 * Uploads are organised per jar and per card:
 *   jar "October 2026", card #16 →
 *     folder  /October-2026
 *     file    october_2026_message_16.png (extension from the browser)
 *
 * Covers:
 *   1. A full POST to public/admin/imagekit-auth.php (faked admin
 *      session + CSRF, real jar/card from the DB) — asserts the
 *      returned uploadFolder / uploadName.
 *   2. Unit tests for the naming helpers in src/imagekit.php.
 *   3. message_number_for_upload() / imagekit_upload_dest()
 *      against a real jar.
 *
 * Never prints message content — only jar ids/counts.
 * Not reachable from the browser.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Keep "headers unsent" so session_start() and header() stay silent.
ob_start();

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$warn = 0;

function ok(bool $cond, string $label, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  \033[32m✓\033[0m {$label}\n";
    } else {
        $fail++;
        echo "  \033[31m✗\033[0m {$label}";
        if ($detail !== '') echo "  ({$detail})";
        echo "\n";
    }
}

function warn(string $label): void
{
    global $warn;
    $warn++;
    echo "  \033[33m!\033[0m {$label}\n";
}

/* ════════════════════════════════════════════════════════════════
 * Section A — POST to the real auth endpoint (before bootstrap is
 * loaded, so the endpoint's own require runs exactly once).
 * ════════════════════════════════════════════════════════════════ */

echo "\n── Upload-auth endpoint (POST) ────────────────────\n";

$dbUp = true;
$jarRows = [];

try {
    // Standalone DB access (no bootstrap yet, so no constants get
    // defined before the endpoint's own include).
    require $root . '/config/config.php';
    require $root . '/src/db.php';

    // Two jars with the most messages: the first for the main
    // assertions, the second for the cross-jar case below.
    $jarRows = db()->query(
        'SELECT j.id, j.name, COUNT(m.id) AS n
         FROM jars j JOIN messages m ON m.jar_id = j.id
         GROUP BY j.id, j.name
         ORDER BY n DESC, j.id ASC
         LIMIT 2'
    )->fetchAll();
} catch (Throwable $e) {
    $dbUp = false;
    warn('Local DB unreachable — endpoint + DB sections skipped.');
}

if ($dbUp && !$jarRows) {
    warn('No jar with messages in the local DB — endpoint + DB sections skipped.');
} elseif ($dbUp) {
    $jarId = (int)$jarRows[0]['id'];

    // All card ids of that jar, in creation order (the same order
    // messages_for_jar uses) — without loading bootstrap yet.
    $stmt = db()->prepare(
        'SELECT id FROM messages WHERE jar_id = ? ORDER BY created_at ASC, id ASC'
    );
    $stmt->execute([$jarId]);
    $ids    = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $n      = count($ids);
    $lastId = (int)$ids[$n - 1];

    // Fake an admin session + CSRF + POST, exactly like the browser
    // widget: jar_id and card id in a form-encoded body, token in
    // the X-CSRF-Token header.
    session_start();
    $_SESSION['user_id']      = 1;
    $_SESSION['username']     = 'test-admin';
    $_SESSION['role']         = 'admin';
    $_SESSION['logged_in_at'] = time();
    $_SESSION['last_seen_at'] = time();
    $_SESSION['_csrf']        = 'test-csrf-token';

    $_SERVER['REQUEST_METHOD']    = 'POST';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'test-csrf-token';
    $_POST['jar_id'] = (string)$jarId;
    $_POST['id']     = (string)$lastId;

    ob_start();
    include $root . '/public/admin/imagekit-auth.php';
    $raw = (string)ob_get_clean();

    ok(
        preg_match('/^(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error): .* in .* on line \d+$/m', $raw) !== 1,
        'endpoint output has no PHP diagnostics'
    );

    $data = json_decode($raw, true);
    ok(is_array($data), 'endpoint returns JSON');

    if (is_array($data) && ($data['ok'] ?? false) === true) {
        // CLI never sets a default response code, so "nothing was
        // set" (false) counts as the implicit 200.
        $code = http_response_code();
        ok(($code === false ? 200 : $code) === 200, 'endpoint responded 200');
        ok(
            isset($data['token']) && preg_match('/^[a-f0-9]{32}$/', (string)$data['token']) === 1,
            'token is 32 hex chars'
        );
        ok(isset($data['expire']) && (int)$data['expire'] > time(), 'expire is in the future');
        ok(
            isset($data['signature']) && preg_match('/^[a-f0-9]{40}$/', (string)$data['signature']) === 1,
            'signature is HMAC-SHA1 hex'
        );
        ok(isset($data['publicKey']) && is_string($data['publicKey']), 'publicKey present');

        // Wiring: what the endpoint returned must equal what the
        // (independently unit-tested) helper computes for the same
        // jar + card…
        $expected = imagekit_upload_dest($jarId, $lastId);
        ok(($data['uploadFolder'] ?? null) === $expected['folder'], 'endpoint folder matches imagekit_upload_dest()');
        ok(($data['uploadName'] ?? null) === $expected['name'], 'endpoint name matches imagekit_upload_dest()');

        // …plus an invariant computed independently of the helper:
        // the LAST card in creation order is number {n}.
        ok(
            preg_match('/_message_' . $n . '$/', (string)($data['uploadName'] ?? '')) === 1,
            "uploadName numbers the last card as #{$n}"
        );
    } elseif (is_array($data) && ($data['ok'] ?? false) === false) {
        warn('ImageKit private key not configured locally — auth fields skipped.');
    }
}

/* ════════════════════════════════════════════════════════════════
 * Section B — naming helpers (pure, no DB).
 * ════════════════════════════════════════════════════════════════ */

echo "\n── Naming helpers (src/imagekit.php) ─────────────\n";

if (!function_exists('imagekit_upload_folder')) {
    // Section A was skipped entirely, so bootstrap hasn't run yet.
    require $root . '/src/bootstrap.php';
}

// imagekit_upload_folder — the FOLDER keeps the jar's real name,
// sanitised to what the ImageKit API accepts (letters, digits, "-",
// "_", "/"; spaces and other characters are replaced server-side, and
// "/" would nest folders). Every run of whitespace/slashes therefore
// collapses to a single dash.
ok(imagekit_upload_folder(['name' => 'October 2026']) === '/October-2026', 'folder: jar name kept, spaces become dashes (API-legal)');
ok(imagekit_upload_folder(['name' => '  October 2026  ']) === '/October-2026', 'folder: surrounding whitespace trimmed');
ok(imagekit_upload_folder(['name' => 'Summer / Fall']) === '/Summer-Fall', 'folder: slashes become dashes, not nested folders');
ok(imagekit_upload_folder(['name' => "First\tdate"]) === '/First-date', 'folder: tabs/newlines collapse like spaces');
ok(imagekit_upload_folder(['name' => 'a//b  c']) === '/a-b-c', 'folder: separator runs collapse to one dash');
ok(imagekit_upload_folder(['name' => '']) === '/messages', 'folder: empty name falls back to /messages');
ok(imagekit_upload_folder(['name' => '///']) === '/messages', 'folder: slashes-only name falls back to /messages');
ok(imagekit_upload_folder(['name' => "\t\n"]) === '/messages', 'folder: whitespace-only name falls back to /messages');

// imagekit_upload_name_base — the FILE name is slugged + numbered.
ok(imagekit_upload_name_base(['name' => 'October 2026'], 16) === 'october_2026_message_16', 'name: spec example — october_2026_message_16');
ok(imagekit_upload_name_base(['name' => 'OCTOBER 2026'], 16) === 'october_2026_message_16', 'name: lowercased');
ok(imagekit_upload_name_base(['name' => 'October 2026'], 160) === 'october_2026_message_160', 'name: multi-digit numbers');
ok(imagekit_upload_name_base(['name' => 'Feelings & More!'], 3) === 'feelings_more_message_3', 'name: punctuation collapses to one underscore');
ok(imagekit_upload_name_base(['name' => ''], 5) === 'jar_message_5', 'name: empty jar name → jar_message_N');
ok(imagekit_upload_name_base(['name' => '!!!'], 2) === 'jar_message_2', 'name: punctuation-only name → jar_message_N');
ok(imagekit_upload_name_base(['name' => 'X'], 0) === 'x_message_1', 'name: number clamped to at least 1');
ok(
    preg_match('/^[a-z0-9_]+$/', imagekit_upload_name_base(['name' => 'Octobér 2026'], 1)) === 1,
    'name: non-ASCII collapses, result stays [a-z0-9_]'
);

/* ════════════════════════════════════════════════════════════════
 * Section C — numbering + dest against the real DB.
 * ════════════════════════════════════════════════════════════════ */

echo "\n── Message numbering (DB) ─────────────────────────\n";

if (!$dbUp || !$jarRows) {
    warn('skipped — needs a jar with messages.');
} else {
    $jarId = (int)$jarRows[0]['id'];
    $msgs  = messages_for_jar($jarId);
    $n     = count($msgs);
    $first = (int)$msgs[0]['id'];
    $last  = (int)$msgs[$n - 1]['id'];

    ok(message_number_for_upload($jarId, $first) === 1, 'first card in creation order is #1');
    ok(message_number_for_upload($jarId, $last) === $n, "last card in creation order is #{$n}");

    $allMatch = true;
    foreach ($msgs as $i => $m) {
        if (message_number_for_upload($jarId, (int)$m['id']) !== $i + 1) {
            $allMatch = false;
            break;
        }
    }
    ok($allMatch, 'every card numbers by its position in the jar');

    $next = $n + 1;
    ok(message_number_for_upload($jarId, 0) === $n + 1, "a brand-new card would be #{$next}");
    ok(message_number_for_upload($jarId, 999999999) === $n + 1, 'unknown card id numbers as new');

    if (count($jarRows) >= 2) {
        $otherJarId = (int)$jarRows[1]['id'];
        $otherStmt  = db()->prepare(
            'SELECT id FROM messages WHERE jar_id = ? ORDER BY created_at ASC, id ASC LIMIT 1'
        );
        $otherStmt->execute([$otherJarId]);
        $otherId = $otherStmt->fetchColumn();
        ok(
            $otherId !== false && message_number_for_upload($jarId, (int)$otherId) === $n + 1,
            'a card from ANOTHER jar numbers as new here'
        );
    } else {
        warn('Only one jar with messages — cross-jar case untested.');
    }

    // imagekit_upload_dest — unknown jar keeps legacy behavior.
    $fallback = imagekit_upload_dest(999999999, $last);
    ok($fallback === ['folder' => '/messages', 'name' => null], 'dest: unknown jar → legacy /messages + null name');

    $destNew = imagekit_upload_dest($jarId, 0);
    ok(is_string($destNew['folder']) && str_starts_with($destNew['folder'], '/'), 'dest: folder is an absolute path');
    ok(
        preg_match('/_message_' . ($n + 1) . '$/', (string)$destNew['name']) === 1,
        'dest: new upload numbered one past the count'
    );

    $destLast = imagekit_upload_dest($jarId, $last);
    ok($destLast['folder'] === $destNew['folder'], 'dest: same jar → same folder');
    ok(
        preg_match('/_message_' . $n . '$/', (string)$destLast['name']) === 1,
        "dest: existing card numbered by its position (#{$n})"
    );
}

/* ════════════════════════════════════════════════════════════════ */

echo "\n";
echo "Passed: {$pass}\n";
if ($warn > 0) echo "Warned: {$warn}\n";
echo "Failed: {$fail}\n\n";

exit($fail === 0 ? 0 : 1);
