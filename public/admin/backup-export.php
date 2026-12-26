<?php
declare(strict_types=1);

/**
 * Download a backup as JSON. GET is fine here: it is a read-only export and
 * require_admin() already gates it (a CSRF token would just make the download
 * links awkward to share with the account that is already signed in).
 */

// The output of this script IS the backup file. A stray deprecation notice
// printed before the JSON would corrupt it (and break the restore), so never
// let PHP echo errors here — they still go to the log.
ini_set('display_errors', '0');

require __DIR__ . '/../../src/bootstrap.php';

// bootstrap may have re-enabled error display in dev — this response is a
// data file, so from here on nothing but the JSON may be emitted.
ini_set('display_errors', '0');

require_admin();

$scope = ($_GET['scope'] ?? 'full') === 'jar' ? 'jar' : 'full';
$jarId = null;

if ($scope === 'jar') {
    $jarId = (int)($_GET['jar_id'] ?? 0);
    if (!jar_find($jarId)) {
        abort(404);
    }
}

// Shared hosting kills long requests; a snapshot needs seconds, not minutes,
// but give it room anyway — biggest realistic jar export is tiny.
@set_time_limit(120);

backup_send(backup_build($scope, $jarId));
