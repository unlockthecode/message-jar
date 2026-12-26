<?php
declare(strict_types=1);

/**
 * Automatic cache-busting for static assets.
 *
 * Returns a version string derived from the asset's modification time
 * (e.g. "1766457600"), so every deploy that touches a file instantly
 * produces a new URL and browsers fetch the fresh copy — no manual
 * "?v=6" bumps needed.
 *
 * Usage: <link rel="stylesheet" href="/assets/css/style.css?v=<?= asset_v('/assets/css/style.css') ?>">
 *
 * $path is web-root-relative (starts with "/"). Falls back to "1" if
 * the file can't be stat'd, so a missing file never fatals a page.
 */
function asset_v(string $path): string
{
    static $cache = [];

    if (isset($cache[$path])) {
        return $cache[$path];
    }

    $full = dirname(__DIR__) . $path; // project root (htdocs/) + web path
    $v = '1';

    $mtime = @filemtime($full);
    if ($mtime !== false && $mtime > 0) {
        $v = (string) $mtime;
    }

    return $cache[$path] = $v;
}
