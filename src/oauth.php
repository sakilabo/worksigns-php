<?php

declare(strict_types=1);

// The OAuth authorization server of the MCP endpoint. The authorization code grant with PKCE (S256),
// the clients are identified by the client ID metadata documents or registered dynamically.
// The resource owner is the user who logs in on the authorization page. The functions of the access tokens are in src/access_tokens.php.
// Taken from tables-php (src/oauth.php of 12a3426), the functions of the codes are the ones of the access tokens of Work Signs.

// The protected resource, the MCP endpoint. The tokens are issued only for it.
const OAUTH_RESOURCE = BASE_URL . '/mcp';

// An authorization code lasts 10 minutes.
const OAUTH_CODE_SECONDS = 600;

// An authorization request lasts 30 minutes, the user may log in with the mail meanwhile.
const OAUTH_REQUEST_SECONDS = 1800;

// The characters of base64url in the order of ASCII, the text of the values is in the order of the bytes.
const OAUTH_VALUE_CHARACTERS = '-0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz';

// A value of an access token or an authorization code: 32 characters of OAUTH_VALUE_CHARACTERS (192 bits),
// the Unix time in milliseconds in the first 48 bits and 144 random bits, as the layout of a UUID version 7.
function new_oauth_value(?int $milliseconds = null): string
{
    $bytes = substr(pack('J', $milliseconds ?? (int)(microtime(true) * 1000)), 2) . random_bytes(18);
    return strtr(base64_encode($bytes), 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/', OAUTH_VALUE_CHARACTERS);
}

// The protected resource metadata of RFC 9728.
function oauth_resource_metadata(): array
{
    return ['resource' => OAUTH_RESOURCE, 'authorization_servers' => [BASE_URL]];
}

// The authorization server metadata of RFC 8414.
function oauth_server_metadata(): array
{
    return [
        'issuer' => BASE_URL,
        'authorization_endpoint' => BASE_URL . '/authorize',
        'token_endpoint' => BASE_URL . '/token',
        'registration_endpoint' => BASE_URL . '/register',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
        'token_endpoint_auth_signing_alg_values_supported' => ['RS256'],
        'client_id_metadata_document_supported' => true,
        'authorization_response_iss_parameter_supported' => true,
    ];
}

// Registers a client of the client metadata (RFC 7591) and returns the status and the client information response
// or the error response. The registration is stateless (RFC 7591 A.5.2): nothing is stored, the client ID is
// the base64url of the JSON of client_name and redirect_uris. The authentication of the client is always none.
function oauth_register(mixed $metadata): array
{
    if (!is_array($metadata) || array_is_list($metadata)) return [400, ['error' => 'invalid_client_metadata']];
    $redirectUris = $metadata['redirect_uris'] ?? null;
    if (!is_array($redirectUris) || $redirectUris === [] || !array_is_list($redirectUris)) return [400, ['error' => 'invalid_redirect_uri']];
    foreach ($redirectUris as $uri) {
        if (!is_string($uri) || oauth_redirect_uri(['redirect_uris' => [$uri]], $uri) === null) return [400, ['error' => 'invalid_redirect_uri']];
    }
    $registered = ['redirect_uris' => $redirectUris];
    if (isset($metadata['client_name'])) {
        if (!is_string($metadata['client_name'])) return [400, ['error' => 'invalid_client_metadata']];
        $registered = ['client_name' => $metadata['client_name']] + $registered;
    }
    $clientId = rtrim(strtr(base64_encode(json_encode($registered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    return [201, ['client_id' => $clientId] + $registered + [
        'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code'],
        'response_types' => ['code'],
    ]];
}

// The client of a client ID that oauth_register() made, or null when the client ID is not such one.
// A client without client_name has the host of its first redirect URI as the name.
function oauth_registered_client(string $clientId): ?array
{
    if (preg_match('/^[0-9A-Za-z_-]+$/', $clientId) !== 1) return null;
    $registered = json_decode((string)base64url_decode($clientId), true);
    if (!is_array($registered) || (oauth_register($registered)[1]['client_id'] ?? null) !== $clientId) return null;
    $registered['client_name'] ??= (string)parse_url($registered['redirect_uris'][0], PHP_URL_HOST);
    return ['client_id' => $clientId, 'token_endpoint_auth_method' => 'none'] + $registered;
}

// The client of the client ID: the one that oauth_register() made, or the client ID metadata document of the client ID
// (draft-ietf-oauth-client-id-metadata-document-00, the version of the MCP specification). Null when the client ID
// is neither a registered one nor a client identifier URL, the document cannot be read or the document is not valid.
// The authentication of a client is none or private_key_jwt with its keys.
function oauth_client(string $clientId): ?array
{
    $registered = oauth_registered_client($clientId);
    if ($registered !== null) return $registered;
    $url = parse_url($clientId);
    if (($url['scheme'] ?? '') !== 'https' || !isset($url['path']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) return null;
    if (array_intersect(explode('/', $url['path']), ['.', '..']) !== []) return null;
    $client = oauth_fetch_json($clientId);
    if ($client === null || ($client['client_id'] ?? null) !== $clientId || !is_string($client['client_name'] ?? null) || !is_array($client['redirect_uris'] ?? null)) return null;
    if (isset($client['client_secret']) || isset($client['client_secret_expires_at'])) return null;
    $client['token_endpoint_auth_method'] ??= 'none';
    return match ($client['token_endpoint_auth_method']) {
        'none' => $client,
        'private_key_jwt' => isset($client['jwks']) || isset($client['jwks_uri']) ? $client : null,
        default => null,
    };
}

// The JSON object at the https URL, or null. A host with a special-use address of RFC 6890 is not fetched,
// the request connects to the checked address, does not follow a redirect, takes only 200, lasts at most 10 seconds
// and reads at most 100 KB: a larger response stops the request.
function oauth_fetch_json(string $target): ?array
{
    $url = parse_url($target);
    if (($url['scheme'] ?? '') !== 'https' || !isset($url['host'])) return null;
    $host = trim($url['host'], '[]');
    $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
    $addresses = $literal
        ? [$host]
        : array_map(fn(array $record): string => $record['ip'] ?? $record['ipv6'], @dns_get_record($host, DNS_A | DNS_AAAA) ?: []);
    if ($addresses === [] || array_filter($addresses, fn(string $address): bool => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) !== []) return null;
    $body = '';
    $handle = curl_init($target);
    curl_setopt_array($handle, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 102400) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    // A host name is connected to its checked address, the certificate is verified for the host name.
    if (!$literal) {
        $address = str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0];
        curl_setopt($handle, CURLOPT_RESOLVE, [$host . ':' . ($url['port'] ?? 443) . ':' . $address]);
    }
    if (curl_exec($handle) === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) return null;
    $json = json_decode($body, true);
    return is_array($json) ? $json : null;
}

function base64url_decode(string $value): string|false
{
    return base64_decode(strtr($value, '-_', '+/'), true);
}

// The PEM of the RSA public key of the modulus and the exponent (big-endian bytes), a SubjectPublicKeyInfo of RFC 5280.
function rsa_public_key_pem(string $modulus, string $exponent): string
{
    $der = function (int $tag, string $value): string {
        $size = ltrim(pack('N', strlen($value)), "\0");
        return chr($tag) . (strlen($value) < 128 ? chr(strlen($value)) : chr(0x80 | strlen($size)) . $size) . $value;
    };
    $integer = fn(string $value): string => $der(0x02, (ord($value[0]) & 0x80 ? "\0" : '') . $value);
    // The algorithm rsaEncryption (1.2.840.113549.1.1.1) without parameters.
    $algorithm = $der(0x30, $der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . $der(0x05, ''));
    $info = $der(0x30, $algorithm . $der(0x03, "\0" . $der(0x30, $integer($modulus) . $integer($exponent))));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// The RS256 keys of the client by the key ID, from jwks or jwks_uri.
function oauth_client_keys(array $client): array
{
    $jwks = $client['jwks'] ?? (is_string($client['jwks_uri'] ?? null) ? oauth_fetch_json($client['jwks_uri']) : null);
    $keys = [];
    foreach (is_array($jwks['keys'] ?? null) ? $jwks['keys'] : [] as $jwk) {
        if (!is_array($jwk) || ($jwk['kty'] ?? '') !== 'RSA' || ($jwk['alg'] ?? 'RS256') !== 'RS256' || !is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null)) continue;
        $modulus = base64url_decode($jwk['n']);
        $exponent = base64url_decode($jwk['e']);
        if ($modulus === false || $modulus === '' || $exponent === false || $exponent === '') continue;
        $key = openssl_pkey_get_public(rsa_public_key_pem($modulus, $exponent));
        if ($key !== false) $keys[(string)($jwk['kid'] ?? '')] = $key;
    }
    return $keys;
}

// Whether the client assertion of private_key_jwt (RFC 7523) is valid: signed with RS256 by a key of the client,
// iss and sub are the client ID, aud has the token endpoint or the issuer, and exp is not past.
function oauth_client_assertion_valid(string $assertion, string $clientId, array $keys, ?int $now = null): bool
{
    $parts = explode('.', $assertion);
    if (count($parts) !== 3) return false;
    $header = json_decode((string)base64url_decode($parts[0]), true);
    $claims = json_decode((string)base64url_decode($parts[1]), true);
    $signature = base64url_decode($parts[2]);
    if (!is_array($header) || !is_array($claims) || $signature === false || ($header['alg'] ?? '') !== 'RS256') return false;
    $audience = (array)($claims['aud'] ?? []);
    if (($claims['iss'] ?? null) !== $clientId || ($claims['sub'] ?? null) !== $clientId || array_intersect($audience, [BASE_URL . '/token', BASE_URL]) === []) return false;
    if (!is_int($claims['exp'] ?? null) || $claims['exp'] < ($now ?? time())) return false;
    $candidates = isset($header['kid']) ? array_filter([$keys[(string)$header['kid']] ?? null]) : $keys;
    foreach ($candidates as $key) {
        if (openssl_verify($parts[0] . '.' . $parts[1], $signature, $key, OPENSSL_ALGO_SHA256) === 1) return true;
    }
    return false;
}

// Whether the resource parameter is empty or the MCP endpoint. The scheme and the host are compared without the case.
function oauth_resource_valid(string $resource): bool
{
    return $resource === '' || (preg_match('#^(https://[^/]+)(.*)$#i', $resource, $match) === 1 && strtolower($match[1]) . $match[2] === OAUTH_RESOURCE);
}

// The redirect URI of the authorization request, or null. It is the requested one that is one of the registered ones,
// with any port for a loopback one (OAuth 2.1 4.1.1), or the only registered one without a request.
// The URI is an https one or an http one of a loopback host, without a fragment.
function oauth_redirect_uri(array $client, string $requested): ?string
{
    $registered = array_values(array_filter($client['redirect_uris'], 'is_string'));
    if ($requested === '' && count($registered) === 1) $requested = $registered[0];
    $url = parse_url($requested);
    if (!is_array($url) || isset($url['fragment'])) return null;
    $loopback = ($url['scheme'] ?? '') === 'http' && in_array($url['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true);
    if (($url['scheme'] ?? '') !== 'https' && !$loopback) return null;
    $withoutPort = fn(string $uri): string => (string)preg_replace('#^(http://(?:\[::1\]|[^/:]+)):\d+#', '$1', $uri);
    foreach ($registered as $uri) {
        if ($uri === $requested || ($loopback && $withoutPort($uri) === $withoutPort($requested))) return $requested;
    }
    return null;
}

// The URL of the redirect to the client with the parameters of the authorization response and the issuer of RFC 9207.
function oauth_redirect_url(string $redirectUri, array $parameters, string $state): string
{
    if ($state !== '') $parameters['state'] = $state;
    $parameters['iss'] = BASE_URL;
    return $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query($parameters);
}

// Starts the authorization request of the client to its redirect URI with the parameters of the request and returns the code of the request,
// the value in the URL of the authorization page. The row of the access token is made without the user, the token works after the approval
// and the exchange of the authorization code. The rows of the requests and of the codes that expired are removed.
// A token, an ID or a code that is already in a row is made again.
function start_authorization_request(array $client, string $redirectUri, array $request, ?int $now = null): string
{
    $now ??= time();
    $db = Database::users();
    $statement = $db->prepare('DELETE FROM access_tokens WHERE expires_at IS NULL AND code_expires_at < ?');
    $statement->bindValue(1, $now, PDO::PARAM_INT);
    $statement->execute();
    $statement = $db->prepare(
        'INSERT OR IGNORE INTO access_tokens(token, id, name, client_id, client_name, redirect_uri, request, code, code_expires_at, created_at) ' .
            'VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->bindValue(3, mb_substr($client['client_name'], 0, 100));
    $statement->bindValue(4, $client['client_id']);
    $statement->bindValue(5, $client['client_name']);
    $statement->bindValue(6, $redirectUri);
    $statement->bindValue(7, json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $statement->bindValue(9, $now + OAUTH_REQUEST_SECONDS, PDO::PARAM_INT);
    $statement->bindValue(10, date(DATE_ATOM, $now));
    do {
        $code = new_oauth_value();
        $statement->bindValue(1, new_oauth_value());
        $statement->bindValue(2, uuid_bytes(new_uuid()), PDO::PARAM_LOB);
        $statement->bindValue(8, $code);
        $statement->execute();
    } while ($statement->rowCount() !== 1);
    return $code;
}

// The authorization request of the code: the client, its redirect URI and the parameters of the request.
// Null when the code is not the one of a request that waits for the approval or the request expired.
function authorization_request(string $code, ?int $now = null): ?array
{
    if ($code === '') return null;
    $statement = Database::users()->prepare(
        'SELECT client_id, client_name, redirect_uri, request, code_expires_at FROM access_tokens WHERE code = ? AND user_uuid IS NULL AND expires_at IS NULL'
    );
    $statement->execute([$code]);
    $row = $statement->fetch();
    if ($row === false || $row['code_expires_at'] < ($now ?? time())) return null;
    return [
        'code' => $code,
        'client_id' => $row['client_id'],
        'client_name' => $row['client_name'],
        'redirect_uri' => $row['redirect_uri'],
        'request' => json_decode($row['request'], true, 4, JSON_THROW_ON_ERROR),
    ];
}

// Approves the authorization request of the code for the login UUID with the name of the access token and its default data source,
// and returns the authorization code, or null when the request is not waiting any more. The code of the request does not work after it.
function approve_authorization_request(string $code, string $uuid, ?string $name, ?string $defaultSource, string $codeChallenge, string $scope, ?int $now = null): ?string
{
    $now ??= time();
    $statement = Database::users()->prepare(
        'UPDATE access_tokens SET user_uuid = ?, name = ?, default_source = ?, code = ?, code_challenge = ?, scope = ?, code_expires_at = ? ' .
            'WHERE code = ? AND user_uuid IS NULL AND expires_at IS NULL AND code_expires_at >= ?'
    );
    $statement->bindValue(1, uuid_bytes($uuid), PDO::PARAM_LOB);
    $name = access_token_name($name);
    $statement->bindValue(2, $name, $name === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(3, $defaultSource === null ? null : uuid_bytes($defaultSource), $defaultSource === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
    $statement->bindValue(5, $codeChallenge);
    $statement->bindValue(6, $scope);
    $statement->bindValue(7, $now + OAUTH_CODE_SECONDS, PDO::PARAM_INT);
    $statement->bindValue(8, $code);
    $statement->bindValue(9, $now, PDO::PARAM_INT);
    // The authorization code is another value than the code of the request. A code that is already in a row is made again.
    do {
        $authorizationCode = new_oauth_value();
        $statement->bindValue(4, $authorizationCode);
        try {
            $statement->execute();
            return $statement->rowCount() === 1 ? $authorizationCode : null;
        } catch (PDOException $error) {
            if (!str_contains($error->getMessage(), 'UNIQUE')) throw $error;
        }
    } while (true);
}

// Ends the authorization request of the code without an access token: the user denied it or the request is not valid.
function remove_authorization_request(string $code): void
{
    $statement = Database::users()->prepare('DELETE FROM access_tokens WHERE code = ? AND expires_at IS NULL');
    $statement->execute([$code]);
}

// Exchanges the authorization code for its access token (OAuth 2.1 4.1.3). Returns the token and the scope,
// or null when the code is unknown or expired, the client, the redirect URI (when the request has it,
// OAuth 2.1 10.2) or the code verifier does not match, or the code was exchanged.
// A valid request with an exchanged code revokes the token.
function exchange_authorization_code(string $code, string $clientId, string $redirectUri, string $codeVerifier, ?int $now = null): ?array
{
    $now ??= time();
    $db = Database::users();
    $statement = $db->prepare(
        'SELECT token, client_id, redirect_uri, code_challenge, scope, code_expires_at FROM access_tokens WHERE code = ? AND user_uuid IS NOT NULL'
    );
    $statement->execute([$code]);
    $row = $statement->fetch();
    $statement->closeCursor();
    if ($row === false || $row['code_expires_at'] < $now) return null;
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    if ($row['client_id'] !== $clientId || ($redirectUri !== '' && $row['redirect_uri'] !== $redirectUri) || $row['code_challenge'] !== $challenge) return null;
    // Of the requests with the same code only one starts the token, the other ones revoke it.
    $statement = $db->prepare('UPDATE access_tokens SET expires_at = ? WHERE code = ? AND expires_at IS NULL');
    $statement->bindValue(1, access_token_expires_at($now), PDO::PARAM_INT);
    $statement->bindValue(2, $code);
    $statement->execute();
    if ($statement->rowCount() === 1) return ['token' => $row['token'], 'scope' => $row['scope']];
    $statement = $db->prepare('DELETE FROM access_tokens WHERE code = ?');
    $statement->execute([$code]);
    return null;
}
