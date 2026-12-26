<?php
declare(strict_types=1);

/**
 * ImageKit client-side upload authentication.
 *
 * ImageKit's client-side upload flow requires the browser to send
 * three values alongside the file: token, expire, and signature.
 * The signature is an HMAC-SHA1 of "token + expire" using your
 * ImageKit PRIVATE key as the secret.
 *
 * Docs: https://imagekit.io/docs/api-reference/upload-file/upload-file
 */

/**
 * Generate the auth parameters for a client-side upload.
 *
 * Returns ['token' => '...', 'expire' => 1234567890, 'signature' => '...'].
 */
function imagekit_auth_params(): array
{
    $privateKey = (string)(config()['imagekit']['private_key'] ?? '');
    if ($privateKey === '') {
        throw new RuntimeException('IMAGEKIT_PRIVATE_KEY is not configured.');
    }

    // Random one-time token. ImageKit rejects reuse, so we don't
    // cache or persist these.
    $token  = bin2hex(random_bytes(16));

    // Expiry 30 minutes from now. Must be less than 1 hour into the future.
    $expire = time() + 1800;

    // HMAC-SHA1 signature, lowercase hex.
    $signature = hash_hmac('sha1', $token . $expire, $privateKey);

    return [
        'token'     => $token,
        'expire'    => $expire,
        'signature' => $signature,
    ];
}

/**
 * ImageKit folder for uploads belonging to a jar: a folder named
 * after the jar itself, sanitised to what the API accepts.
 *   "October 2026"  → "/October-2026"
 *   "Summer / Fall" → "/Summer-Fall"
 *
 * ImageKit folder names may only contain letters, digits, "-", "_"
 * and "/" — every other character (spaces included) is replaced
 * server-side — and "/" nests folders, which a jar name must never
 * do. So every run of whitespace, slashes or backslashes collapses to
 * exactly one dash here, and the real name survives untouched
 * otherwise. Falls back to the legacy "/messages" folder when the jar
 * name has nothing usable in it.
 */
function imagekit_upload_folder(array $jar): string
{
    $name = preg_replace('/[\/\\\\\s]+/', '-', (string)$jar['name']) ?? '';
    $name = trim($name, '-');
    return $name !== '' ? '/' . $name : '/messages';
}

/**
 * File-name base (WITHOUT extension) for an upload that belongs to
 * message number $number in that jar:
 *   "October 2026" + #16 → "october_2026_message_16"
 *
 * The browser appends the real extension of the picked file
 * (.png, .jpg, …), since only it knows the file's MIME type.
 */
function imagekit_upload_name_base(array $jar, int $number): string
{
    $slug = strtolower((string)$jar['name']);
    $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? '';
    $slug = trim($slug, '_');
    return ($slug !== '' ? $slug : 'jar') . '_message_' . max(1, $number);
}

/**
 * Full destination for an upload the admin is about to make for a
 * given jar/card, with all the validation in one place:
 *
 *   - Unknown or missing jar → legacy behavior: "/messages" folder
 *     and a null name (the browser then keeps the file's own name).
 *     Keeps an older cached page working after a deploy.
 *   - A message id that isn't a card of THIS jar → numbered as the
 *     next NEW message instead.
 *
 * Returns ['folder' => string, 'name' => ?string] where 'name' has
 * no extension — the browser appends the real one (.png/.jpg/…).
 */
function imagekit_upload_dest(int $jarId, int $messageId): array
{
    $jar = $jarId > 0 ? jar_find($jarId) : null;
    if (!$jar) {
        return ['folder' => '/messages', 'name' => null];
    }

    if ($messageId > 0) {
        $msg = message_find($messageId);
        if (!$msg || (int)$msg['jar_id'] !== (int)$jar['id']) {
            $messageId = 0;
        }
    }

    return [
        'folder' => imagekit_upload_folder($jar),
        'name'   => imagekit_upload_name_base(
            $jar,
            message_number_for_upload((int)$jar['id'], $messageId)
        ),
    ];
}

/**
 * Delete a file from ImageKit by its public URL.
 *
 * Since ImageKit's delete API requires a fileId (not the URL), we:
 * 1. Extract the folder path + filename from the URL (after our endpoint)
 * 2. Use the "list files" API with the FOLDER path to find the fileId
 * 3. Call the delete API with the fileId
 *
 * Best-effort — logs errors but doesn't throw, so message deletion
 * still succeeds even if the ImageKit cleanup fails.
 */
function imagekit_delete_file(string $url): void
{
    $endpoint = rtrim((string)(config()['imagekit']['url_endpoint'] ?? ''), '/');
    error_log('ImageKit delete: START url=' . $url . ' endpoint=' . $endpoint);
    if ($endpoint === '' || !str_starts_with($url, $endpoint . '/')) {
        error_log('ImageKit delete: SKIP - not our endpoint');
        return; // not our endpoint
    }

    $privateKey = (string)(config()['imagekit']['private_key'] ?? '');
    $publicKey  = (string)(config()['imagekit']['public_key'] ?? '');
    if ($privateKey === '' || $publicKey === '') {
        error_log('ImageKit delete: SKIP - keys not configured');
        return;
    }

    // Path after the endpoint, e.g. "/October-2026/october_2026_message_16.png"
    // Strip query string first (e.g. "?updatedAt=12345")
    $urlNoQuery = strtok($url, '?');
    $path = substr($urlNoQuery, strlen($endpoint));
    error_log('ImageKit delete: urlNoQuery=' . $urlNoQuery . ' path=' . $path);

    // Split into folder path and filename
    // The ImageKit list files API requires a FOLDER path, not a file path
    $path = ltrim($path, '/');
    $folderPath = dirname($path);
    if ($folderPath === '.') {
        $folderPath = '';
    }
    $fileName = basename($path);
    error_log('ImageKit delete: folderPath=' . $folderPath . ' fileName=' . $fileName);

    // 1. List files in the folder to get the fileId
    $listUrl = 'https://api.imagekit.io/v1/files';
    if ($folderPath !== '') {
        $listUrl .= '?path=' . rawurlencode('/' . $folderPath);
    }
    error_log('ImageKit delete: listUrl=' . $listUrl);
    $ch = curl_init($listUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $privateKey . ':', // private key as username, empty password
        CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    error_log('ImageKit delete: list response code=' . $code . ' resp=' . ($resp ?: 'false'));

    if ($resp === false || $code !== 200) {
        $logPath = $folderPath !== '' ? '/' . $folderPath : '/';
        error_log('ImageKit list failed for ' . $logPath . ': ' . ($resp ?: 'curl error') . ' (HTTP ' . $code . ')');
        return;
    }

    $data = json_decode($resp, true);
    error_log('ImageKit delete: list data=' . json_encode($data));
    if (!is_array($data) || empty($data)) {
        $logPath = $folderPath !== '' ? '/' . $folderPath : '/';
        error_log('ImageKit list returned no files for ' . $logPath);
        return;
    }

    // The API returns an array of file objects; find the one matching our filename
    // filePath may or may not have a leading slash — match both
    $fileId = null;
    foreach ($data as $file) {
        if (!isset($file['filePath']) || !isset($file['fileId'])) {
            continue;
        }
        $apiPath = $file['filePath'];
        $apiFileName = basename($apiPath);
        if ($apiFileName === $fileName) {
            $fileId = $file['fileId'];
            break;
        }
    }
    if ($fileId === null) {
        $logPath = $folderPath !== '' ? '/' . $folderPath : '/';
        error_log('ImageKit fileId not found for ' . $fileName . ' in ' . $logPath);
        return;
    }

    error_log('ImageKit delete: found fileId=' . $fileId);

    // 2. Delete by fileId
    $delUrl = 'https://api.imagekit.io/v1/files/' . rawurlencode($fileId);
    $ch = curl_init($delUrl);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'DELETE',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $privateKey . ':',
        CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $delResp = curl_exec($ch);
    $delCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    error_log('ImageKit delete: delete response code=' . $delCode . ' resp=' . ($delResp ?: 'false'));

    if ($delResp === false || $delCode < 200 || $delCode >= 300) {
        error_log('ImageKit delete failed for fileId ' . $fileId . ': ' . ($delResp ?: 'curl error') . ' (HTTP ' . $delCode . ')');
    } else {
        error_log('ImageKit delete: SUCCESS fileId=' . $fileId);
    }
}