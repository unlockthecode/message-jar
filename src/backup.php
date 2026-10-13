<?php
declare(strict_types=1);

/**
 * Jar backup: PNG screenshot export.
 *
 * The heavy lifting happens in the ADMIN'S BROWSER:
 *   - public/admin/jar-backup.php renders every message with the
 *     same card markup/CSS the site uses,
 *   - html2canvas screenshots each card,
 *   - JSZip bundles the PNGs (plus messages.json) into one ZIP.
 *
 * That keeps this file — and the InfinityFree server — free of any
 * special PHP extensions (no ZipArchive, no GD). The only server-side
 * work is fetching images through an admin-only proxy
 * (public/admin/image-proxy.php), because browser canvas security
 * ("tainting") forbids drawing cross-origin ImageKit images onto a
 * canvas directly.
 */

/**
 * Slugify a jar name for use in a download filename.
 * "Feelings & More!" → "feelings-more"
 */
function backup_slug(string $name): string
{
    $slug = strtolower($name);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? $slug : 'jar';
}

/**
 * ImageKit display URL for backups.
 *
 * The originals can be multi-megabyte photos; pulling every one
 * through the proxy (and through InfinityFree's bandwidth) would be
 * wasteful. When the stored URL has no query string, ask ImageKit for
 * a ~1600px derivative instead — comfortably sharper than the card is
 * wide, even captured at 2x. URLs that already carry a transformation
 * are trusted as-is.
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
 * Fetch a URL over HTTPS and return the body, or null on failure.
 *
 * Prefers cURL — shared hosts (InfinityFree included) usually disable
 * allow_url_fopen but enable cURL. Falls back to the stream wrapper
 * for dev boxes where the reverse is true.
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

/**
 * Sniff the image type from magic bytes so the proxy can send a
 * correct Content-Type even when the upstream server is vague.
 * Returns null if the bytes don't look like an image at all.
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
 * Build the manifest embedded on the export page and dropped into the
 * ZIP as messages.json. The JS side fills in `png` / `png_captured`
 * as it captures, so the manifest in the ZIP reflects reality.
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