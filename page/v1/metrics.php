<?php

declare(strict_types=1);

// POST /v1/metrics. The API answers its errors itself: the status, and the message of an invalid request as text.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    return;
}
$contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
$body = file_get_contents('php://input');
try {
    save_activity(Otlp::decode($body === false ? '' : $body, $contentType));
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $error->getMessage();
    return;
} catch (Throwable $error) {
    http_response_code(500);
    return;
}
if (str_starts_with(strtolower($contentType), 'application/json')) {
    header('Content-Type: application/json');
    echo '{}';
} else {
    header('Content-Type: application/x-protobuf');
}
