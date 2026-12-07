<?php

declare(strict_types=1);

// GET /export. Downloads all the activity of the login as JSON Lines, compressed with gzip for a client that accepts it.
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
// The session is not used during the long output, other requests of the login do not wait for it.
session_write_close();
if ($uuid === null) {
    header('Location: /', true, 303);
    exit;
}
// The buffer of the page in index.php is left out, the records go to the client while they are read.
while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/jsonl; charset=utf-8');
header('Content-Disposition: attachment; filename="worksigns-activity-' . date('Ymd-His') . '.jsonl"');
// zlib compresses the output with gzip when the client accepts it, in blocks of 64 KiB.
ini_set('zlib.output_compression', '65536');
print_activity_jsonl($uuid);
exit;
