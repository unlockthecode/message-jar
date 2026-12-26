<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

// Any stray PHP output (a warning, a deprecation notice) would corrupt
// the JSON the browser tries to parse. Buffer everything and send only
// JSON.
ob_start();

require_admin();
if (!is_post()) {
    abort(405);
}
csrf_verify();

/** Emit JSON, discarding anything PHP buffered before it. */
function reorder_response(int $status, array $body): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body);
    exit;
}

// Payload: {"groups": [{"category": "Feelings", "ids": [3, 1, 7]}, ...]}
// — the admin page's layout top to bottom. Sent as JSON by the
// drag-and-drop script (CSRF token rides in the X-CSRF-Token header).
$raw = file_get_contents('php://input');
$payload = json_decode((string)$raw, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$groups = $payload['groups'] ?? null;
if (!is_array($groups)) {
    reorder_response(422, ['ok' => false, 'error' => 'Missing order payload.']);
}

$count = jar_reorder($groups);

if ($count === 0) {
    reorder_response(422, ['ok' => false, 'error' => 'Order not saved.']);
}

reorder_response(200, ['ok' => true, 'count' => $count]);
