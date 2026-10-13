<?php
declare(strict_types=1);

/**
 * Admin-only image proxy for the jar backup/export page.
 *
 * The browser cannot draw a cross-origin ImageKit image onto a canvas
 * (canvas security would "taint" it and refuse the export), so the
 * backup page loads images through this same-origin endpoint instead.
 *
 * Only OUR ImageKit endpoint and YouTube thumbnails are allowed — see
 * backup_proxy_url_allowed(). Admin session required.
 */

require __DIR__ . '/../../src/bootstrap.php';

require_admin();

$url = trim((string)($_GET['url'] ?? ''));
if ($url === '' || !backup_proxy_url_allowed($url)) {
    abort(403, 'URL not allowed.');
}

$bytes = backup_fetch_url($url, 30);
if ($bytes === null) {
    // 404 from ImageKit (image deleted?), network hiccup, etc.
    abort(502, 'Could not fetch the image.');
}

$mime = backup_sniff_image_mime($bytes);
if ($mime === null) {
    abort(502, 'Upstream did not return an image.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($bytes));
// The same image is re-requested on repeat exports in this session;
// let the browser cache it instead of re-fetching through PHP.
header('Cache-Control: private, max-age=86400');
echo $bytes;