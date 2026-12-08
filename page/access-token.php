<?php

declare(strict_types=1);

// GET /access-token?{ID}. The page of an access token of the login: its name, its default data source, the tools that it is allowed to use,
// the value of a token issued by hand, whether it is enabled, and its deletion.
// POST /access-token. A JSON object with action changes the access tokens of the login and is answered with JSON:
// issue (name) issues an access token by hand and answers with its ID. The other actions have id of the token and answer with the token and the data sources:
// name (name), default_source (source_id, null for none, or new_source_name for a new data source), denied_tools (denied_tools),
// enabled (enabled) and delete.
require_once ROOT_DIR . '/src/mcp.php';

session_start(SESSION_OPTIONS);
$uuid = confirm_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    // Answers with the status and the JSON of the value, and ends.
    $answer = function (int $status, array $value): never {
        http_response_code($status);
        echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    if ($uuid === null) $answer(401, ['error' => 'ログインしていません。']);
    $request = json_decode((string)file_get_contents('php://input'), true, 8);
    if (!is_array($request)) $answer(400, ['error' => '要求を読み取れませんでした。']);
    $action = $request['action'] ?? null;
    $id = strtolower((string)($request['id'] ?? ''));
    try {
        $done = match ($action) {
            'issue' => $answer(200, ['id' => issue_access_token($uuid, (string)($request['name'] ?? ''))]),
            'name' => set_access_token_name($uuid, $id, (string)($request['name'] ?? '')),
            'default_source' => find_access_token($uuid, $id) !== null && set_access_token_default_source(
                $uuid,
                $id,
                isset($request['new_source_name']) ? create_source($uuid, (string)$request['new_source_name']) : (is_string($request['source_id'] ?? null) ? $request['source_id'] : null)
            ),
            'denied_tools' => set_access_token_denied_tools($uuid, $id, is_array($request['denied_tools'] ?? null) ? $request['denied_tools'] : [], mcp_tool_names()),
            'enabled' => set_access_token_enabled($uuid, $id, ($request['enabled'] ?? false) === true),
            'delete' => delete_access_token($uuid, $id) ? $answer(200, ['deleted' => true]) : false,
            default => $answer(400, ['error' => '要求を読み取れませんでした。']),
        };
    } catch (InvalidArgumentException $error) {
        $answer(400, ['error' => $error->getMessage()]);
    }
    $token = find_access_token($uuid, $id);
    if (!$done || $token === null) $answer(404, ['error' => 'アクセストークンかデータソースが見つかりません。']);
    $answer(200, ['token' => $token, 'sources' => user_sources($uuid)]);
}
if ($uuid === null) {
    header('Location: /', true, 303);
    exit;
}
$token = find_access_token($uuid, explode('&', $_SERVER['QUERY_STRING'] ?? '')[0]);
if ($token === null) {
    http_response_code(404);
    print_error('アクセストークンが見つかりません。');
    return;
}
$pageData = json_encode([
    'token' => $token,
    'sources' => user_sources($uuid),
    'newSourceName' => new_source_name($uuid),
    'tools' => array_map(fn(array $tool): array => ['name' => $tool['name'], 'label' => $tool['label']], MCP_TOOLS),
    'mcpUrl' => OAUTH_RESOURCE,
], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
$homePage = true;
$quasarPage = 'access-token';
?>
<script type="application/json" id="access-token-data">
    <?= $pageData ?>
</script>
<div id="access-token-app">
    <p>Work Signs を読み込んでいます…</p>
</div>
<template id="access-token-template">
    <main class="work-home">
        <header class="work-heading">
            <h1>アクセストークン</h1>
            <div class="work-actions">
                <q-btn outline no-caps color="teal-3" href="/home" label="ホームへ戻る"></q-btn>
            </div>
        </header>

        <section class="card" aria-labelledby="token-heading">
            <div class="work-heading">
                <h2 id="token-heading">{{ token.name ?? '（名前なし）' }}</h2>
                <q-toggle :model-value="token.enabled" color="teal-4" left-label label="有効" @update:model-value="enabled => send({ action: 'enabled', enabled })"></q-toggle>
            </div>
            <q-list bordered separator :class="{ 'work-home-source-disabled': !token.enabled }">
                <q-item class="work-home-link-row">
                    <q-item-section class="work-home-link-name">名前</q-item-section>
                    <q-item-section class="work-home-value">
                        <div class="work-copy-value">
                            <span>{{ token.name ?? '（名前なし）' }}</span>
                            <q-popup-edit :model-value="token.name ?? ''" auto-save v-slot="scope" @save="name => send({ action: 'name', name })">
                                <q-input v-model="scope.value" dense autofocus maxlength="100" @keyup.enter="scope.set"></q-input>
                            </q-popup-edit>
                        </div>
                    </q-item-section>
                </q-item>
                <q-item class="work-home-link-row">
                    <q-item-section class="work-home-link-name">接続しているアプリ</q-item-section>
                    <q-item-section class="work-home-value">{{ token.client_name ?? '手動で発行' }}</q-item-section>
                </q-item>
                <q-item class="work-home-link-row">
                    <q-item-section class="work-home-link-name">MCP サーバーの URL</q-item-section>
                    <q-item-section class="work-home-value">
                        <div class="work-copy-value">
                            <code>{{ mcpUrl }}</code>
                            <home-copy-button :value="mcpUrl" name="URL" label="MCP サーバーの URL をコピー"></home-copy-button>
                        </div>
                    </q-item-section>
                </q-item>
                <q-item v-if="token.token" class="work-home-link-row">
                    <q-item-section class="work-home-link-name">アクセストークン</q-item-section>
                    <q-item-section class="work-home-value">
                        <div class="work-copy-value">
                            <code>{{ token.token }}</code>
                            <home-copy-button :value="token.token" name="アクセストークン" label="アクセストークンをコピー"></home-copy-button>
                        </div>
                    </q-item-section>
                </q-item>
                <q-item class="work-home-link-row">
                    <q-item-section class="work-home-link-name">作成日時</q-item-section>
                    <q-item-section class="work-home-value">{{ time(token.created_at) }}</q-item-section>
                </q-item>
                <q-item class="work-home-link-row">
                    <q-item-section class="work-home-link-name">最終使用日時</q-item-section>
                    <q-item-section class="work-home-value">{{ time(token.last_used_at) }}</q-item-section>
                </q-item>
                <q-item class="work-home-link-row">
                    <q-item-section class="work-home-link-name">有効期限</q-item-section>
                    <q-item-section class="work-home-value">{{ time(token.expires_at) }}</q-item-section>
                </q-item>
            </q-list>
            <ul class="activity-note">
                <li v-if="token.token">MCP クライアントの設定で、Authorization ヘッダーに <code>Bearer {アクセストークン}</code> を指定してください。</li>
                <li>有効期限は最後に使用した時点から1か月です。有効に切り替えた時点からも1か月延長されます。</li>
                <li>無効になったアクセストークンは、無効になってから<?= RETENTION_DAYS ?>日を過ぎた時点で自動的に削除されます。</li>
            </ul>
        </section>

        <section class="card" aria-labelledby="default-source-heading">
            <div class="work-heading">
                <h2 id="default-source-heading">デフォルトのデータソース</h2>
            </div>
            <p class="activity-note">AI がデータソース ID を指定せずにアクティビティを記録するときの記録先です。</p>
            <q-form class="q-gutter-y-sm" @submit="saveDefaultSource">
                <q-select v-model="sourceChoice" outlined dropdown-icon="img:data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23b3c1c7' d='M7 10l5 5 5-5z'/%3E%3C/svg%3E" emit-value map-options :options="sourceOptions" label="データソース"></q-select>
                <q-input v-if="sourceChoice === 'new'" v-model="newSourceName" outlined maxlength="100" label="新しいデータソースの名前" hint="API からのデータ送信（OTLP）で PC 名が送られると、その名前で上書きされます。"></q-input>
                <div class="work-actions">
                    <q-btn unelevated no-caps color="teal-8" type="submit" label="保存"></q-btn>
                </div>
            </q-form>
        </section>

        <section class="card" aria-labelledby="tools-heading">
            <div class="work-heading">
                <h2 id="tools-heading">ツールの許可</h2>
            </div>
            <q-list bordered separator>
                <q-item v-for="tool in tools" :key="tool.name" tag="label">
                    <q-item-section>
                        <q-item-label>{{ tool.label }}</q-item-label>
                        <q-item-label caption><code>{{ tool.name }}</code></q-item-label>
                    </q-item-section>
                    <q-item-section side>
                        <q-toggle :model-value="!token.denied_tools.includes(tool.name)" color="teal-4" :aria-label="tool.label + 'を許可する'" @update:model-value="allowed => setToolAllowed(tool.name, allowed)"></q-toggle>
                    </q-item-section>
                </q-item>
            </q-list>
        </section>

        <section class="card" aria-labelledby="delete-heading">
            <div class="work-heading">
                <h2 id="delete-heading">アクセストークンの削除</h2>
                <q-btn outline no-caps color="teal-3" label="削除" @click="deleteDialog = true"></q-btn>
            </div>
            <p class="activity-note">削除したアクセストークンは使えなくなり、元に戻せません。</p>
        </section>

        <q-dialog v-model="deleteDialog">
            <q-card class="card">
                <h2>アクセストークンの削除</h2>
                <p>「{{ token.name ?? '（名前なし）' }}」を削除します。削除したアクセストークンは元に戻せません。</p>
                <div class="work-actions">
                    <q-btn outline no-caps color="teal-3" label="キャンセル" v-close-popup></q-btn>
                    <q-btn unelevated no-caps color="teal-8" label="削除" @click="deleteToken"></q-btn>
                </div>
            </q-card>
        </q-dialog>
    </main>
</template>
<?php require ROOT_DIR . '/src/copy-button.php'; ?>