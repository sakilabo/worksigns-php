<?php

declare(strict_types=1);

// GET /activity?{uuid}. The public page.
$uuid = strtolower(explode('&', $_SERVER['QUERY_STRING'] ?? '')[0]);
$user = is_uuid($uuid) ? find_user($uuid) : null;
if ($user === null || (int)$user['activity_public'] !== 1) {
    http_response_code(404);
    print_error('ページが見つかりません。');
    return;
}
$hours = filter_input(INPUT_GET, 'h', FILTER_VALIDATE_INT, ['options' => ['default' => 72, 'min_range' => 1]]);
$blocksPerHour = blocks_per_hour(filter_input(INPUT_GET, 'b', FILTER_VALIDATE_INT, ['options' => ['default' => 4, 'min_range' => 1]]));
?>
<h1>Work Signs</h1>
<?php print_activity_graph($uuid, $hours, $blocksPerHour) ?>
<?php print_activity_week($uuid) ?>