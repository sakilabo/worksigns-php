<?php

declare(strict_types=1);

// GET /authorize, POST /authorize. The authorization endpoint of OAuth.
// The request of the client (GET with client_id) is kept in a row of access_tokens and goes to /authorize?request={code of the request},
// the page of the approval, which needs the login. Without a login the page sends the login URL with the code of the request by mail
// with a POST of login, answered with JSON and shown in place, and the login of the URL comes back to the page. A POST of the approval issues the access token with its name and its default data source,
// an existing one or a new one, and redirects to the client with the authorization code. A POST of the denial redirects with access_denied.
// The user is authenticated before any redirect to the client (OAuth 2.1 7.12.2).
require_once ROOT_DIR . '/src/access_tokens.php';

// The page is not shown in a frame of another page (OAuth 2.1 7.10).
header("Content-Security-Policy: frame-ancestors 'none'");
header('X-Frame-Options: DENY');

// A request of the client. Without the client or its redirect URI the request is not redirected.
if (filter_has_var(INPUT_GET, 'client_id')) {
    $request = [];
    foreach (['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'resource', 'scope'] as $name) {
        $request[$name] = (string)filter_input(INPUT_GET, $name);
    }
    $client = oauth_client($request['client_id']);
    if ($client === null) {
        http_response_code(400);
        print_error('接続するアプリを確認できませんでした。');
        return;
    }
    $redirectUri = oauth_redirect_uri($client, $request['redirect_uri']);
    if ($redirectUri === null) {
        http_response_code(400);
        print_error('接続するアプリの戻り先を確認できませんでした。');
        return;
    }
    header('Location: /authorize?request=' . rawurlencode(start_authorization_request($client, $redirectUri, $request)), true, 303);
    exit;
}

$code = (string)filter_input($_SERVER['REQUEST_METHOD'] === 'POST' ? INPUT_POST : INPUT_GET, 'request');
$authorization = authorization_request($code);
// A POST of login sends the login URL with the code of the request by mail, and answers with JSON.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && filter_input(INPUT_POST, 'action') === 'login') {
    header('Content-Type: application/json; charset=utf-8');
    // Answers with the status and the JSON of the value, and ends.
    $answer = function (int $status, array $value): never {
        http_response_code($status);
        echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    if ($authorization === null) {
        $answer(400, ['error' => '接続の要求が無効か、有効期限が切れています。接続するアプリから、もう一度やり直してください。']);
    }
    if (!turnstile_verified((string)filter_input(INPUT_POST, 'cf-turnstile-response'))) {
        $answer(400, ['error' => 'ブラウザーの確認ができませんでした。もう一度やり直してください。']);
    }
    try {
        $user = register_email((string)filter_input(INPUT_POST, 'email'));
        send_login_url($user['email'], issue_login_code($user['uuid']), $code);
    } catch (InvalidArgumentException $error) {
        $answer(400, ['error' => $error->getMessage()]);
    } catch (Throwable) {
        $answer(500, ['error' => 'ログインURLを送信できませんでした。']);
    }
    $answer(200, ['message' => 'ログインURLをメールで送信しました。メールの URL を開くと、この画面に戻ります。']);
}
if ($authorization === null) {
    http_response_code(400);
    print_error('接続の要求が無効か、有効期限が切れています。接続するアプリから、もう一度やり直してください。');
    return;
}
$request = $authorization['request'];
$redirectUri = $authorization['redirect_uri'];
$uuid = null;
if (isset($_COOKIE[session_name()])) {
    session_start(SESSION_OPTIONS);
    $uuid = confirm_login();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)filter_input(INPUT_POST, 'action');
    if ($uuid !== null && $action === 'deny') {
        remove_authorization_request($code);
        header('Location: ' . oauth_redirect_url($redirectUri, ['error' => 'access_denied'], $request['state']), true, 303);
        exit;
    } elseif ($uuid !== null && $action === 'approve') {
        $error = match (true) {
            $request['response_type'] !== 'code' => 'unsupported_response_type',
            $request['code_challenge'] === '' || $request['code_challenge_method'] !== 'S256' => 'invalid_request',
            !oauth_resource_valid($request['resource']) => 'invalid_target',
            default => null,
        };
        if ($error !== null) {
            remove_authorization_request($code);
            header('Location: ' . oauth_redirect_url($redirectUri, ['error' => $error], $request['state']), true, 303);
            exit;
        }
        $name = access_token_name((string)filter_input(INPUT_POST, 'name'));
        $source = (string)filter_input(INPUT_POST, 'source');
        if ($source === 'new') {
            $source = create_source($uuid, (string)filter_input(INPUT_POST, 'source_name'));
        } elseif ($source === '') {
            $source = null;
        } elseif (source_user($source) !== $uuid) {
            throw new InvalidArgumentException('データソースが見つからないか、無効です。');
        }
        $authorizationCode = approve_authorization_request($code, $uuid, $name, $source === null ? null : strtolower($source), $request['code_challenge'], $request['scope']);
        if ($authorizationCode === null) {
            http_response_code(400);
            print_error('接続の要求が無効か、有効期限が切れています。接続するアプリから、もう一度やり直してください。');
            return;
        }
        header('Location: ' . oauth_redirect_url($redirectUri, ['code' => $authorizationCode], $request['state']), true, 303);
        exit;
    }
}
$sources = [];
if ($uuid !== null) {
    foreach (user_sources($uuid) as $source) {
        if ($source['enabled']) $sources[] = ['label' => ($source['name'] ?? '（名前なし）') . '（' . $source['source_id'] . '）', 'value' => $source['source_id']];
    }
}
$pageData = json_encode([
    'loggedIn' => $uuid !== null,
    'request' => $code,
    'clientName' => $authorization['client_name'],
    'clientHost' => (string)parse_url($redirectUri, PHP_URL_HOST),
    'name' => mb_substr($authorization['client_name'], 0, 100),
    'sources' => $sources,
    'newSourceName' => $uuid === null ? '' : new_source_name($uuid),
    'turnstileSiteKey' => TURNSTILE_ENABLED ? TURNSTILE_SITE_KEY : null,
], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
$loginPage = true;
$quasarPage = 'authorize';
$turnstilePage = TURNSTILE_ENABLED && $uuid === null;
?>
<script type="application/json" id="authorize-data">
    <?= $pageData ?>
</script>
<div id="authorize-app">
    <p>Work Signs を読み込んでいます…</p>
</div>
<template id="authorize-template">
    <main class="work-portal">
        <header class="work-public-header">
            <div class="work-heading">
                <h1>Work Signs</h1>
                <nav class="work-actions" aria-label="Work Signs の案内">
                    <q-btn outline no-caps color="teal-3" href="/privacy" target="_blank" label="プライバシーポリシー"></q-btn>
                </nav>
            </div>
            <p>{{ clientName }}（{{ clientHost }}）が、Work Signs の MCP サーバーへの接続を求めています。</p>
        </header>

        <section v-if="!loggedIn" class="card" aria-labelledby="login-heading">
            <h2 id="login-heading">ログイン</h2>
            <p class="activity-note">接続を許可するには、ログインしてください。</p>
            <q-banner v-if="message" dense rounded class="message" role="status">{{ message }}</q-banner>
            <form v-else method="post" action="/authorize" aria-labelledby="login-heading" @submit.prevent="send">
                <input type="hidden" name="request" :value="request">
                <input type="hidden" name="action" value="login">
                <q-input v-model="email" outlined type="email" name="email" autocomplete="email" label="メールアドレス" required></q-input>
                <div class="work-actions">
                    <q-btn unelevated no-caps color="teal-8" type="submit" :loading="sending" label="ログイン URL をメールで受け取る"></q-btn>
                </div>
                <div ref="turnstile" class="work-turnstile"></div>
            </form>
        </section>

        <section v-else class="card" aria-labelledby="approval-heading">
            <h2 id="approval-heading">接続の許可</h2>
            <p class="activity-note">許可すると、アクセストークンが発行されます。アクセストークンはホームで管理できます。</p>
            <form method="post" action="/authorize" class="q-gutter-y-sm" aria-labelledby="approval-heading">
                <input type="hidden" name="request" :value="request">
                <input type="hidden" name="source" :value="source">
                <q-input v-model="name" outlined name="name" maxlength="100" label="アクセストークンの名前"></q-input>
                <q-select v-model="source" outlined dropdown-icon="img:data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23b3c1c7' d='M7 10l5 5 5-5z'/%3E%3C/svg%3E" emit-value map-options :options="sourceOptions" label="デフォルトのデータソース" hint="AI がデータソース ID を指定せずにアクティビティを記録するときの記録先です。"></q-select>
                <q-input v-if="source === 'new'" v-model="sourceName" outlined name="source_name" maxlength="100" label="新しいデータソースの名前" hint="API からのデータ送信（OTLP）で PC 名が送られると、その名前で上書きされます。"></q-input>
                <div class="work-actions">
                    <q-btn outline no-caps color="teal-3" type="submit" name="action" value="deny" label="拒否" formnovalidate></q-btn>
                    <q-btn unelevated no-caps color="teal-8" type="submit" name="action" value="approve" label="許可"></q-btn>
                </div>
            </form>
        </section>
    </main>
</template>