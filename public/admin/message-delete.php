<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

require_admin();
if (!is_post()) abort(405);
csrf_verify();

$id    = (int)($_POST['id'] ?? 0);
$jarId = (int)($_POST['jar_id'] ?? 0);

if ($id > 0) {
    $msg = message_find($id);
    if ($msg) {
        // Best-effort: delete the associated ImageKit file (if any)
        $imageUrl = $msg['image_url'] ?? null;
        if ($imageUrl && imagekit_url_ok((string)$imageUrl)) {
            imagekit_delete_file((string)$imageUrl);
        }
        message_delete($id);
        $_SESSION['flash'] = 'Message deleted.';
    }
}

redirect('/admin/messages.php?jar_id=' . $jarId);