<?php
declare(strict_types=1);

/**
 * CLI test for the jar backup / PNG export feature.
 *
 * Usage:
 *   php scripts/test-backup-export.php
 *
 * Covers:
 *   1. A full render of public/admin/jar-backup.php (faked admin
 *      session, real jar from the DB) with marker assertions.
 *   2. Unit tests for the helpers in src/backup.php.
 *   3. A live fetch through the same code path the image proxy uses
 *      (skipped with a warning if the network is unavailable).
 *
 * Never prints message content — only markers and counts.
 * Not reachable from the browser.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Keep "headers unsent" for the whole script so session_start() and
// the page's header() calls stay silent in CLI.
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
 * Phase A — render the export page itself (before this process has
 * loaded bootstrap, so the page's own require runs exactly once).
 * ════════════════════════════════════════════════════════════════ */

echo "\n── Export page render ────────────────────────────\n";

$pageHtml = null;
$pageJson = null;

// Standalone DB access (no bootstrap yet, so no constants get defined).
require $root . '/config/config.php';
require $root . '/src/db.php';

// NOTE: include() runs in this scope, and the page defines its own
// $jar/$messages/etc — so everything we still need afterwards is
// captured BEFORE the include, under names the page won't touch.
$jarRow = db()->query(
    'SELECT j.id, j.name, COUNT(m.id) AS n
     FROM jars j JOIN messages m ON m.jar_id = j.id
     GROUP BY j.id, j.name
     ORDER BY n DESC, j.id ASC
     LIMIT 1'
)->fetch();

if (!$jarRow) {
    warn('No jar with messages in the local DB — skipping the page render test.');
} else {
    $expectedCards = (int)$jarRow['n'];
    $expectedJarId = (int)$jarRow['id'];

    // Fake an admin session BEFORE the page runs (CLI session).
    session_start();
    $_SESSION['user_id']      = 1;
    $_SESSION['username']     = 'test-admin';
    $_SESSION['role']         = 'admin';
    $_SESSION['logged_in_at'] = time();
    $_SESSION['last_seen_at'] = time();
    $_GET['jar_id']           = $expectedJarId;

    ob_start();
    include $root . '/public/admin/jar-backup.php';
    $pageHtml = (string)ob_get_clean();

    ok(is_string($pageHtml) && $pageHtml !== '', 'page produced output');
    ok(str_contains($pageHtml, 'id="capture-btn"'), 'capture button present');
    ok(str_contains($pageHtml, 'data-zip-name="jar-'), 'download filename set on button');
    ok(str_contains($pageHtml, 'id="export-data"'), 'manifest JSON block present');
    ok(str_contains($pageHtml, '/assets/js/vendor/html2canvas.min.js'), 'html2canvas loaded');
    ok(str_contains($pageHtml, '/assets/js/vendor/jszip.min.js'), 'JSZip loaded');
    ok(str_contains($pageHtml, '/assets/js/jar-export.js'), 'export script loaded');
    ok(str_contains($pageHtml, 'data-jar-color='), 'jar color carried for theming');
    ok(
        substr_count($pageHtml, 'class="export-card-wrap"') === $expectedCards,
        "one capture wrapper per message ({$expectedCards})"
    );

    // Any image-bearing jar message must load its image via the proxy.
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS n FROM messages WHERE jar_id = ? AND image_url IS NOT NULL'
    );
    $stmt->execute([$expectedJarId]);
    $imgCount = (int)$stmt->fetch()['n'];
    if ($imgCount > 0) {
        ok(
            str_contains($pageHtml, '/admin/image-proxy.php?url='),
            "image messages proxied ({$imgCount} with images)"
        );
    }

    if (preg_match('%<script type="application/json" id="export-data">(.*?)</script>%s', $pageHtml, $m)) {
        $pageJson = json_decode(trim($m[1]), true);
        ok(is_array($pageJson), 'embedded manifest is valid JSON');
        if (is_array($pageJson)) {
            ok(
                (int)($pageJson['message_count'] ?? -1) === $expectedCards,
                "manifest message_count matches DB ({$expectedCards})"
            );
            ok(isset($pageJson['exported_at']), 'manifest has exported_at');
            $ids = array_column($pageJson['messages'] ?? [], 'id');
            $allCardsPresent = true;
            foreach ($ids as $id) {
                if (!str_contains($pageHtml, 'id="card-' . (int)$id . '"')) {
                    $allCardsPresent = false;
                    break;
                }
            }
            ok($allCardsPresent, 'every manifest id has a card element');
        }
    } else {
        ok(false, 'embedded manifest JSON block found');
    }

    ok(
        !preg_match('/^(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error): .* in .* on line \d+$/m', $pageHtml),
        'page rendered with no PHP diagnostics'
    );
}

/* ════════════════════════════════════════════════════════════════
 * Phase B — unit tests (bootstrap is loaded by now, via the page).
 * ════════════════════════════════════════════════════════════════ */

echo "\n── Helpers in src/backup.php ─────────────────────\n";

// The page include above loads bootstrap; if the page render was
// skipped (empty DB), load it here so the helpers exist.
if ($pageHtml === null) {
    require $root . '/src/bootstrap.php';
}

// backup_slug
ok(backup_slug('Feelings & More!') === 'feelings-more', 'slug: "Feelings & More!"');
ok(backup_slug('Émojis ✨ Love') === 'mojis-love', 'slug: non-ASCII collapses');
ok(backup_slug('') === 'jar', 'slug: empty falls back to "jar"');
ok(backup_slug('---') === 'jar', 'slug: dashes-only falls back');

// backup_imagekit_display_url
$endpoint = (string)(config()['imagekit']['url_endpoint'] ?? '');
if ($endpoint === '') {
    warn('IMAGEKIT_URL_ENDPOINT not set — partial URL tests.');
} else {
    $plain = $endpoint . '/folder/photo.jpg';
    ok(
        backup_imagekit_display_url($plain) === $plain . '?tr=w-1600',
        'display URL: adds w-1600 when no query string'
    );
    $withTr = $plain . '?tr=w-400';
    ok(
        backup_imagekit_display_url($withTr) === $withTr,
        'display URL: existing transformation untouched'
    );
}

// backup_youtube_thumb_urls
$thumbs = backup_youtube_thumb_urls('dQw4w9WgXcQ');
ok(is_array($thumbs) && count($thumbs) === 2, 'yt thumbs: returns pair');
ok(
    is_array($thumbs)
    && str_ends_with($thumbs[0], '/dQw4w9WgXcQ/maxresdefault.jpg')
    && str_ends_with($thumbs[1], '/dQw4w9WgXcQ/mqdefault.jpg'),
    'yt thumbs: maxres + mq (both 16:9)'
);
ok(backup_youtube_thumb_urls('short') === null, 'yt thumbs: rejects short id');
ok(backup_youtube_thumb_urls('dQw4w9WgXcQX') === null, 'yt thumbs: rejects 12-char id');

// backup_proxy_url
$proxy = backup_proxy_url('https://example.com/a.jpg');
ok(
    str_starts_with($proxy, '/admin/image-proxy.php?url='),
    'proxy URL: endpoint prefix'
);
ok(
    str_contains($proxy, rawurlencode('https://example.com/a.jpg')),
    'proxy URL: target is URL-encoded'
);

// backup_proxy_url_allowed
if ($endpoint !== '') {
    ok(backup_proxy_url_allowed($endpoint . '/x.jpg') === true, 'proxy allow: our endpoint');
    ok(backup_proxy_url_allowed('http://' . substr($endpoint, 8) . '/x.jpg') === false, 'proxy allow: http rejected');
}
ok(backup_proxy_url_allowed('https://ik.imagekit.io/someone-else/x.jpg') === false, 'proxy allow: foreign ImageKit account rejected');
ok(backup_proxy_url_allowed('https://i.ytimg.com/vi/dQw4w9WgXcQ/maxresdefault.jpg') === true, 'proxy allow: maxres thumb');
ok(backup_proxy_url_allowed('https://i.ytimg.com/vi/dQw4w9WgXcQ/mqdefault.jpg') === true, 'proxy allow: mq thumb');
ok(backup_proxy_url_allowed('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg') === true, 'proxy allow: hq thumb');
ok(backup_proxy_url_allowed('https://i.ytimg.com/vi/dQw4w9WgXcQ/default.jpg') === false, 'proxy allow: bare default.jpg rejected');
ok(backup_proxy_url_allowed('https://i.ytimg.com/vi/dQw4w9WgXcQX/maxresdefault.jpg') === false, 'proxy allow: 12-char id rejected');
ok(backup_proxy_url_allowed('data:image/png;base64,AAAA') === false, 'proxy allow: data: rejected');
ok(backup_proxy_url_allowed('https://evil.example.com/x.jpg') === false, 'proxy allow: random host rejected');
ok(backup_proxy_url_allowed('') === false, 'proxy allow: empty rejected');

// backup_sniff_image_mime
ok(backup_sniff_image_mime("\x89PNG\r\n\x1a\n0000000") === 'image/png', 'sniff: PNG magic');
ok(backup_sniff_image_mime("\xFF\xD8\xFF\xE0JFIF") === 'image/jpeg', 'sniff: JPEG magic');
ok(backup_sniff_image_mime('GIF89a0') === 'image/gif', 'sniff: GIF magic');
ok(backup_sniff_image_mime('RIFF0000WEBPVP8 ') === 'image/webp', 'sniff: WebP magic');
ok(backup_sniff_image_mime('BM000') === 'image/bmp', 'sniff: BMP magic');
ok(backup_sniff_image_mime("\x00\x00\x00\x00ftypavif") === 'image/avif', 'sniff: AVIF magic');
ok(backup_sniff_image_mime('just some text') === null, 'sniff: text → null');
ok(backup_sniff_image_mime('') === null, 'sniff: empty → null');

// backup_card_html — escaping + structure
$rawBody = '<script>alert(1)</script> & "quotes"';
$card = backup_card_html([
    'id'           => 1,
    'body'         => $rawBody,
    'image_url'    => null,
    'youtube_id'   => null,
    'external_url' => null,
]);
$escaped = htmlspecialchars($rawBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
ok(str_contains($card, 'msg-card'), 'card: root class');
ok(str_contains($card, $escaped), 'card: HTML in body escaped');
ok(!str_contains($card, '<script>alert'), 'card: no raw script injection');

$card = backup_card_html([
    'id'           => 2,
    'body'         => "line one\nline two",
    'image_url'    => $endpoint !== '' ? $endpoint . '/photo.jpg' : null,
    'youtube_id'   => null,
    'external_url' => null,
]);
ok(str_contains($card, 'line one<br'), 'card: newlines become <br> like the site');
if ($endpoint !== '') {
    ok(str_contains($card, 'msg-image'), 'card: image figure rendered');
    ok(
        str_contains($card, '/admin/image-proxy.php?url=' . rawurlencode($endpoint . '/photo.jpg?tr=w-1600')),
        'card: image src is the proxied, display-sized URL'
    );
}

$card = backup_card_html([
    'id'           => 3,
    'body'         => 'watch this',
    'image_url'    => 'https://ik.imagekit.io/someone-else/x.jpg',
    'youtube_id'   => 'dQw4w9WgXcQ',
    'external_url' => 'https://open.spotify.com/track/abc',
]);
ok(!str_contains($card, 'msg-image'), 'card: foreign image URL skipped');
ok(str_contains($card, 'msg-video'), 'card: video figure rendered');
ok(str_contains($card, 'maxresdefault.jpg'), 'card: maxres thumb primary');
ok(str_contains($card, 'data-fallback-src'), 'card: fallback thumb attribute');
ok(str_contains($card, 'mqdefault.jpg'), 'card: mq thumb fallback');
ok(str_contains($card, 'A little video for you ♫'), 'card: video caption kept');
ok(str_contains($card, 'msg-link'), 'card: external link rendered');
ok(str_contains($card, 'rel="noopener noreferrer"'), 'card: link hardening kept');

$card = backup_card_html([
    'id'           => 4,
    'body'         => 'bad link',
    'image_url'    => null,
    'youtube_id'   => null,
    'external_url' => 'http://not-https.example.com/',
]);
ok(!str_contains($card, 'msg-link'), 'card: non-HTTPS link skipped (same rule as the site)');

// backup_manifest
$manifest = backup_manifest(
    ['id' => 7, 'name' => 'Test', 'category' => null, 'description' => null,
     'emoji' => '💌', 'theme_color' => '#ff8fab'],
    [[
        'id'           => 42,
        'jar_id'       => 7,
        'body'         => 'hello',
        'image_url'    => $endpoint . '/a.jpg',
        'youtube_id'   => 'dQw4w9WgXcQ',
        'external_url' => null,
        'unlock_at'    => null,
        'expires_at'   => null,
        'is_active'    => 1,
        'created_at'   => '2026-10-13 00:00:00',
        'updated_at'   => '2026-10-13 00:00:00',
    ]]
);
ok((int)($manifest['jar']['id'] ?? 0) === 7, 'manifest: jar id');
ok(($manifest['message_count'] ?? 0) === 1, 'manifest: message_count');
$m0 = $manifest['messages'][0] ?? [];
ok(($m0['youtube_url'] ?? '') === 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'manifest: youtube_url reconstructed');
ok(($m0['is_active'] ?? null) === true, 'manifest: is_active is a real bool');
ok(array_key_exists('png', $m0) && $m0['png'] === null, 'manifest: png slot starts null');
ok(array_key_exists('png_captured', $m0) && $m0['png_captured'] === false, 'manifest: png_captured starts false');
ok(
    preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', (string)($manifest['exported_at'] ?? '')) === 1,
    'manifest: exported_at is ISO-8601 UTC'
);

/* ════════════════════════════════════════════════════════════════
 * Phase C — live fetch through the proxy code path (optional).
 * ════════════════════════════════════════════════════════════════ */

echo "\n── Live image fetch (proxy path) ──────────────────\n";

$stmt = db()->query(
    "SELECT image_url FROM messages WHERE image_url IS NOT NULL ORDER BY id ASC LIMIT 1"
);
$row = $stmt->fetch();

if (!$row) {
    warn('No image-bearing message in the DB — skipping live fetch.');
} else {
    $url = backup_imagekit_display_url((string)$row['image_url']);
    $bytes = backup_fetch_url($url, 20);
    if ($bytes === null) {
        warn('Live fetch returned null (network offline or image gone) — not failing.');
    } else {
        $mime = backup_sniff_image_mime($bytes);
        ok($mime !== null, "upstream image sniffed as {$mime}");
        ok(strlen($bytes) > 500, 'upstream image has real content (' . strlen($bytes) . ' bytes)');
    }
}

/* ════════════════════════════════════════════════════════════════ */

echo "\n";
echo "Passed: {$pass}\n";
if ($warn > 0) echo "Warned: {$warn}\n";
echo "Failed: {$fail}\n\n";

exit($fail === 0 ? 0 : 1);