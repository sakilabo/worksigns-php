<?php

declare(strict_types=1);

// GET /v1/activity?{uuid}. The activity of a user who made it public, as JSON.
// h is the number of hours and b the number of blocks per hour.
// The answer holds the start time, the hours, the minutes of a block and one number per block:
// the number of minutes with activity, 15 at most in a block of 15 minutes.
// With detail it holds the values of every block instead of the numbers.
$uuid = strtolower(explode('&', $_SERVER['QUERY_STRING'] ?? '')[0]);
$user = is_uuid($uuid) ? find_user($uuid) : null;
if ($user === null || (int)$user['activity_public'] !== 1) {
    http_response_code(404);
    return;
}
$hours = filter_input(INPUT_GET, 'h', FILTER_VALIDATE_INT, ['options' => ['default' => 72, 'min_range' => 1]]);
$blocksPerHour = blocks_per_hour(filter_input(INPUT_GET, 'b', FILTER_VALIDATE_INT, ['options' => ['default' => 4, 'min_range' => 1]]));
try {
    $summary = activity_summary($uuid, $hours, $blocksPerHour);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $error->getMessage();
    return;
}
if (!filter_has_var(INPUT_GET, 'detail')) {
    $summary = [
        'startAt' => $summary['startAt'],
        'hours' => $summary['hours'],
        'bucketMinutes' => $summary['bucketMinutes'],
        'activity' => array_column($summary['buckets'], 'activeCount'),
    ];
}
header('Content-Type: application/json; charset=UTF-8');
echo json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
