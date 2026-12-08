<?php

declare(strict_types=1);

// POST /token. The token endpoint of OAuth. The authorization code grant with PKCE.
// The client authentication is the one of the client ID metadata document: none or private_key_jwt.
// The access token has no expires_in: it lasts one month from the last use.
require_once ROOT_DIR . '/src/access_tokens.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
$clientId = (string)filter_input(INPUT_POST, 'client_id');
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$assertion = (string)filter_input(INPUT_POST, 'client_assertion');
// The client secrets are not used. With the Authorization header the response is 401 with WWW-Authenticate
// of the scheme of the client (OAuth 2.1 3.2.4). A parameter without a value is omitted (OAuth 2.1 3.2).
if ($authorization !== '') {
    header('WWW-Authenticate: ' . strtok($authorization, ' '));
    [$status, $response] = [401, ['error' => 'invalid_client']];
} elseif ((string)filter_input(INPUT_POST, 'client_secret') !== '') {
    [$status, $response] = [400, ['error' => 'invalid_client']];
} elseif (filter_input(INPUT_POST, 'grant_type') !== 'authorization_code') {
    [$status, $response] = [400, ['error' => 'unsupported_grant_type']];
} elseif (!oauth_resource_valid((string)filter_input(INPUT_POST, 'resource'))) {
    [$status, $response] = [400, ['error' => 'invalid_target']];
} elseif (($client = oauth_client($clientId)) === null) {
    [$status, $response] = [400, ['error' => 'invalid_client']];
} elseif (
    // A client of none cannot be authenticated with an assertion (OAuth 2.1 3.2.2).
    $client['token_endpoint_auth_method'] === 'none'
    ? $assertion !== ''
    : (filter_input(INPUT_POST, 'client_assertion_type') !== 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'
        || !oauth_client_assertion_valid($assertion, $clientId, oauth_client_keys($client)))
) {
    [$status, $response] = [400, ['error' => 'invalid_client']];
} else {
    $grant = exchange_authorization_code(
        (string)filter_input(INPUT_POST, 'code'),
        $clientId,
        (string)filter_input(INPUT_POST, 'redirect_uri'),
        (string)filter_input(INPUT_POST, 'code_verifier')
    );
    [$status, $response] = $grant === null
        ? [400, ['error' => 'invalid_grant']]
        : [200, ['access_token' => $grant['token'], 'token_type' => 'Bearer'] + ($grant['scope'] === '' ? [] : ['scope' => $grant['scope']])];
}
http_response_code($status);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($response);
exit;
