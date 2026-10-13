<?php
declare(strict_types=1);

/**
 * Migrate existing ImageKit images to the new per-jar organisation.
 *
 * Usage:
 *   php scripts/migrate-imagekit-images.php           # dry-run (default)
 *   php scripts/migrate-imagekit-images.php --apply   # actually migrate
 *
 * For every message with an image_url on our ImageKit endpoint:
 *   1. Compute the correct folder/filename from its jar + position
 *   2. If the current URL already matches the expected pattern → skip
 *   3. Otherwise: download the image, upload to the new path,
 *      update the message's image_url in the DB.
 *
 * Uses the server-side ImageKit upload (private key) so it works
 * without a browser. Best-effort — logs failures but continues.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Suppress session-related warnings from bootstrap.php
ob_start();

$apply = in_array('--apply', $argv, true) || in_array('-a', $argv, true);
$dryRun = !$apply;

require __DIR__ . '/../config/config.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/bootstrap.php'; // loads imagekit helpers

// Now safe to output
echo ($dryRun ? "\n=== DRY RUN (use --apply to execute) ===\n" : "\n=== APPLYING MIGRATION ===\n") . "\n";
ob_end_clean();

$pdo = db();

// All messages with an image on our ImageKit endpoint
$stmt = $pdo->prepare(
    'SELECT m.id, m.jar_id, m.image_url, j.name AS jar_name
     FROM messages m
     JOIN jars j ON j.id = m.jar_id
     WHERE m.image_url IS NOT NULL AND m.image_url != ""
     ORDER BY m.jar_id, m.created_at, m.id'
);
$stmt->execute();
$messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$messages) {
    echo "No messages with images found.\n";
    exit(0);
}

$total = count($messages);
$migrated = 0;
$skipped = 0;
$failed = 0;

foreach ($messages as $msg) {
    $msgId = (int)$msg['id'];
    $jarId = (int)$msg['jar_id'];
    $imageUrl = (string)$msg['image_url'];
    $jarName = (string)$msg['jar_name'];

    // Only process our own ImageKit URLs
    if (!imagekit_url_ok($imageUrl)) {
        echo "  [{$msgId}] SKIP — not our ImageKit endpoint: {$imageUrl}\n";
        $skipped++;
        continue;
    }

    // Get this message's 1-based position in the jar (creation order)
    $msgsInJar = messages_for_jar($jarId);
    $position = 0;
    foreach ($msgsInJar as $i => $m) {
        if ((int)$m['id'] === $msgId) {
            $position = $i + 1;
            break;
        }
    }
    if ($position === 0) {
        echo "  [{$msgId}] SKIP — message not found in its jar's list\n";
        $skipped++;
        continue;
    }

    // Expected folder + file-name base
    $jarRow = ['name' => $jarName, 'id' => $jarId];
    $expectedFolder = imagekit_upload_folder($jarRow);
    $expectedBase   = imagekit_upload_name_base($jarRow, $position);

    // Current URL's folder + filename (without extension)
    $endpoint = rtrim((string)(config()['imagekit']['url_endpoint'] ?? ''), '/');
    // Strip query string first (e.g. "?updatedAt=12345")
    $urlNoQuery = strtok($imageUrl, '?');
    $path = '';
    if (str_starts_with($urlNoQuery, $endpoint . '/')) {
        $path = substr($urlNoQuery, strlen($endpoint));
    }
    $path = ltrim($path, '/');

    $expectedPath = ltrim($expectedFolder, '/') . '/' . $expectedBase;

    // Extract extension from current URL (path now has no query string)
    $ext = '';
    if (preg_match('/\.([a-z0-9]+)$/i', $path, $m)) {
        $ext = '.' . strtolower($m[1]);
    }

    $currentPath = $path;
    $expectedFullPath = $expectedPath . $ext;

    if ($currentPath === $expectedFullPath) {
        echo "  [{$msgId}] OK — already at {$expectedFullPath}\n";
        $skipped++;
        continue;
    }

    echo "  [{$msgId}] {$currentPath} → {$expectedFullPath}";
    if ($dryRun) {
        echo "  (dry-run)\n";
        $migrated++; // count as would-migrate
        continue;
    }

    // --- APPLY: download → upload → update DB ---
    try {
        // Download the image (use our proxy logic for consistency)
        $bytes = backup_fetch_url($imageUrl, 30);
        if ($bytes === null) {
            throw new RuntimeException('Failed to download image');
        }

        // Save to temp file (CURLFile requires a file path, not bytes)
        $tmpFile = tempnam(sys_get_temp_dir(), 'ik_migrate_');
        if ($tmpFile === false || !file_put_contents($tmpFile, $bytes)) {
            throw new RuntimeException('Failed to create temp file');
        }

        // Server-side upload to ImageKit with the new path
        $privateKey = (string)(config()['imagekit']['private_key'] ?? '');
        $publicKey  = (string)(config()['imagekit']['public_key'] ?? '');
        if ($privateKey === '' || $publicKey === '') {
            @unlink($tmpFile);
            throw new RuntimeException('ImageKit keys not configured');
        }

        $uploadUrl = 'https://upload.imagekit.io/api/v1/files/upload';
        $ch = curl_init($uploadUrl);
        $cFile = new CURLFile($tmpFile, 'application/octet-stream', $expectedBase . $ext);
        $post = [
            'file'            => $cFile,
            'fileName'        => $expectedBase . $ext,
            'folder'          => $expectedFolder,
            'useUniqueFileName' => 'false', // we want the exact name
            'publicKey'       => $publicKey,
        ];
        // Generate auth params for server-side upload
        $token  = bin2hex(random_bytes(16));
        $expire = time() + 1800;
        $signature = hash_hmac('sha1', $token . $expire, $privateKey);
        $post['token'] = $token;
        $post['expire'] = (string)$expire;
        $post['signature'] = $signature;

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $upResp = curl_exec($ch);
        $upCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($upResp === false || $upCode !== 200) {
            throw new RuntimeException('Upload failed: HTTP ' . $upCode . ' — ' . ($upResp ?: 'curl error'));
        }

        $upData = json_decode($upResp, true);
        if (!is_array($upData) || empty($upData['url'])) {
            throw new RuntimeException('Upload succeeded but no URL returned: ' . $upResp);
        }

        $newUrl = (string)$upData['url'];

        // Update the message
        $upd = $pdo->prepare('UPDATE messages SET image_url = ? WHERE id = ?');
        $upd->execute([$newUrl, $msgId]);

        echo "  ✓ → {$newUrl}\n";
        $migrated++;
    } catch (Throwable $e) {
        echo "  ✗ FAILED: " . $e->getMessage() . "\n";
        $failed++;
    } finally {
        // Clean up temp file
        if (isset($tmpFile) && is_file($tmpFile)) {
            @unlink($tmpFile);
        }
    }
}

echo "\n=== SUMMARY ===\n";
echo "Total messages with images: {$total}\n";
if ($dryRun) {
    echo "Would migrate: {$migrated}\n";
    echo "Already correct / skipped: {$skipped}\n";
    echo "\nRun with --apply to execute.\n";
} else {
    echo "Migrated: {$migrated}\n";
    echo "Skipped (already OK / not our endpoint): {$skipped}\n";
    echo "Failed: {$failed}\n";
}

exit($failed > 0 ? 1 : 0);