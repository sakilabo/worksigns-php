<?php

declare(strict_types=1);

// GET /home, POST /home
require_once ROOT_DIR . '/src/access_tokens.php';
// POST /home sets the publication of the activity (public with activity_public) and answers with JSON, the page switches it in place.
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if ($uuid === null) {
        http_response_code(401);
        echo json_encode(['error' => 'ログインしていません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $public = isset($_POST['activity_public']);
    set_activity_public($uuid, $public);
    echo json_encode(['activityPublic' => $public]);
    exit;
}
if ($uuid === null) {
    header('Location: /', true, 303);
    exit;
}
$hours = filter_input(INPUT_GET, 'h', FILTER_VALIDATE_INT, ['options' => ['default' => 72, 'min_range' => 1]]);
$blocksPerHour = blocks_per_hour(filter_input(INPUT_GET, 'b', FILTER_VALIDATE_INT, ['options' => ['default' => 4, 'min_range' => 1]]));
$user = find_user($uuid);
$links = [
    ['name' => '共有ページ', 'url' => BASE_URL . '/activity?' . $uuid],
    ['name' => 'アクティビティ取得 API（JSON）', 'url' => BASE_URL . '/v1/activity?' . $uuid],
];
ob_start();
print_activity_graph($uuid, $hours, $blocksPerHour);
print_activity_week($uuid);
$graph = ob_get_clean();
$homeData = json_encode([
    'activityPublic' => (int)$user['activity_public'] === 1,
    'links' => $links,
    'sources' => user_sources($uuid),
    'newSourceName' => new_source_name($uuid),
    'tokens' => user_access_tokens($uuid),
    'newTokenName' => new_access_token_name($uuid),
    'mcpUrl' => OAUTH_RESOURCE,
    'graph' => $graph,
], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
$homePage = true;
?>
<script type="application/json" id="home-data">
    <?= $homeData ?>
</script>
<div id="home-app">
    <p>Work Signs を読み込んでいます…</p>
</div>
<template id="home-template">
    <main class="work-home">
        <header class="work-heading">
            <h1>Work Signs</h1>
            <div class="work-actions">
                <q-btn outline no-caps color="teal-3" href="/download/" label="ダウンロード"></q-btn>
                <q-btn outline no-caps color="teal-3" href="/api" label="API 説明"></q-btn>
                <q-btn outline no-caps color="teal-3" href="/privacy" label="プライバシーポリシー"></q-btn>
                <form method="post" action="/logout">
                    <q-btn outline no-caps color="teal-3" type="submit" label="ログアウト"></q-btn>
                </form>
            </div>
        </header>

        <div v-html="graph"></div>

        <section class="card" aria-labelledby="sharing-heading">
            <div class="work-heading">
                <h2 id="sharing-heading">アクティビティの共有</h2>
                <q-toggle :model-value="activityPublic" color="teal-4" left-label label="アクティビティを公開する" @update:model-value="setActivityPublic"></q-toggle>
            </div>
            <q-list bordered separator>
                <q-item v-for="link in links" :key="link.url" class="work-home-link-row">
                    <q-item-section class="work-home-link-name">{{ link.name }}</q-item-section>
                    <q-item-section class="work-home-value">
                        <div class="work-copy-value">
                            <a :href="link.url" target="_blank">{{ link.url }}</a>
                            <home-copy-button :value="link.url" name="URL" :label="link.name + 'の URL をコピー'"></home-copy-button>
                        </div>
                    </q-item-section>
                </q-item>
            </q-list>
        </section>

        <section class="card" aria-labelledby="sources-heading">
            <div class="work-heading">
                <h2 id="sources-heading">データソース</h2>
                <q-btn unelevated no-caps color="teal-8" label="データソース ID を発行" @click="openSourceDialog"></q-btn>
            </div>
            <ul class="activity-note">
                <li>発行された ID を Work Signs アプリのデータソース ID 欄に入力してください。</li>
                <li>Work Signs アプリを利用しない場合は <a href="/api">API 説明</a> に従ってデータを送信してください。</li>
                <li>名前は、データの送信（OTLP）で PC 名が送られるとその名前で上書きされ、編集できなくなります。それまでは名前をクリックして編集できます。</li>
                <li>無効にしたデータソースは、最後のデータ送信から<?= RETENTION_DAYS ?>日を過ぎた時点で自動的に削除されます。</li>
            </ul>
            <q-markup-table v-if="sources.length" flat bordered wrap-cells class="work-home-sources">
                <template v-slot:default>
                    <colgroup>
                        <col>
                        <col class="work-home-source-name">
                        <col>
                        <col>
                        <col>
                    </colgroup>
                    <thead>
                        <tr>
                            <th scope="col" class="work-home-nowrap">データソース ID</th>
                            <th scope="col">名前</th>
                            <th scope="col" class="work-home-nowrap">作成日時</th>
                            <th scope="col" class="work-home-nowrap">最終送信日時</th>
                            <th scope="col" class="work-home-nowrap">有効</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="source in sources" :key="source.source_id" class="work-home-source-row" :class="{ 'work-home-source-disabled': !source.enabled }">
                            <td class="work-home-nowrap">
                                <div class="work-copy-value">
                                    <code>{{ source.source_id }}</code>
                                    <home-copy-button :value="source.source_id" name="データソース ID" :label="'データソース ID ' + source.source_id + ' をコピー'"></home-copy-button>
                                </div>
                            </td>
                            <td :class="{ 'cursor-pointer': source.name_editable }">
                                {{ source.name }}
                                <q-popup-edit v-if="source.name_editable" :model-value="source.name ?? ''" auto-save v-slot="scope" @save="name => setSourceName(source, name)">
                                    <q-input v-model="scope.value" dense autofocus maxlength="100" hint="データの送信で PC 名が送られると上書きされます。" @keyup.enter="scope.set"></q-input>
                                </q-popup-edit>
                            </td>
                            <td class="work-home-nowrap">{{ time(source.created_at) }}</td>
                            <td class="work-home-nowrap">{{ time(source.last_sent_at) }}</td>
                            <td class="work-home-nowrap">
                                <q-toggle :model-value="source.enabled" color="teal-4" dense :aria-label="'データソース ID ' + source.source_id + ' を有効にする'" @update:model-value="enabled => setSourceEnabled(source, enabled)"></q-toggle>
                            </td>
                        </tr>
                    </tbody>
                </template>
            </q-markup-table>
        </section>

        <section class="card" aria-labelledby="tokens-heading">
            <div class="work-heading">
                <h2 id="tokens-heading">アクセストークン</h2>
                <q-btn unelevated no-caps color="teal-8" label="アクセストークンを発行" @click="openTokenDialog"></q-btn>
            </div>
            <ul class="activity-note">
                <li>MCP サーバーの URL：<code>{{ mcpUrl }}</code> <home-copy-button :value="mcpUrl" name="URL" label="MCP サーバーの URL をコピー"></home-copy-button></li>
                <li>MCP クライアントから接続を許可すると、アクセストークンが発行されます。OAuth に対応していないクライアントには、手動で発行したアクセストークンを設定してください。</li>
                <li>アクセストークンの名前をクリックすると、デフォルトのデータソースやツールの許可を設定できます。</li>
                <li>有効期限は最後に使用した時点から1か月です。無効になったアクセストークンは、無効になってから<?= RETENTION_DAYS ?>日を過ぎた時点で自動的に削除されます。</li>
            </ul>
            <q-markup-table v-if="tokens.length" flat bordered wrap-cells class="work-home-sources">
                <template v-slot:default>
                    <colgroup>
                        <col class="work-home-source-name">
                        <col>
                        <col>
                        <col>
                        <col>
                        <col>
                    </colgroup>
                    <thead>
                        <tr>
                            <th scope="col">名前</th>
                            <th scope="col" class="work-home-nowrap">接続しているアプリ</th>
                            <th scope="col" class="work-home-nowrap">作成日時</th>
                            <th scope="col" class="work-home-nowrap">最終使用日時</th>
                            <th scope="col" class="work-home-nowrap">有効期限</th>
                            <th scope="col" class="work-home-nowrap">有効</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="token in tokens" :key="token.id" class="work-home-source-row" :class="{ 'work-home-source-disabled': !token.enabled }">
                            <td><a :href="'/access-token?' + token.id">{{ token.name ?? '（名前なし）' }}</a></td>
                            <td class="work-home-nowrap">{{ token.client_name ?? '手動で発行' }}</td>
                            <td class="work-home-nowrap">{{ time(token.created_at) }}</td>
                            <td class="work-home-nowrap">{{ time(token.last_used_at) }}</td>
                            <td class="work-home-nowrap">{{ time(token.expires_at) }}</td>
                            <td class="work-home-nowrap">
                                <q-toggle :model-value="token.enabled" color="teal-4" dense :aria-label="'アクセストークン ' + (token.name ?? token.id) + ' を有効にする'" @update:model-value="enabled => setTokenEnabled(token, enabled)"></q-toggle>
                            </td>
                        </tr>
                    </tbody>
                </template>
            </q-markup-table>
        </section>

        <section class="card" aria-labelledby="export-heading">
            <div class="work-heading">
                <h2 id="export-heading">データのエクスポート</h2>
                <q-btn unelevated no-caps color="teal-8" href="/export" label="アクティビティをダウンロード"></q-btn>
            </div>
            <p class="activity-note">保存されているアクティビティの全件を JSON Lines 形式（.jsonl）でダウンロードします。</p>
        </section>

        <section class="card" aria-labelledby="account-heading">
            <div class="work-heading">
                <h2 id="account-heading">アカウントの削除</h2>
                <q-btn outline no-caps color="teal-3" label="アカウントを削除" @click="accountDialog = true"></q-btn>
            </div>
            <p class="activity-note">アカウントを削除すると、アクティビティ、データソース、アクセストークン、アカウントの情報がすべて削除されます。削除したデータは元に戻せません。</p>
        </section>

        <q-dialog v-model="accountDialog" @hide="accountEmail = ''">
            <q-card class="card">
                <h2>アカウントの削除</h2>
                <p>アクティビティ、データソース、アクセストークン、アカウントの情報がすべて削除され、元に戻せません。確認のため、アカウントのメールアドレスを入力してください。</p>
                <q-form @submit="deleteAccount">
                    <q-input v-model="accountEmail" outlined type="email" label="メールアドレス" autocomplete="off" autofocus></q-input>
                    <div class="work-actions">
                        <q-btn outline no-caps color="teal-3" label="キャンセル" v-close-popup></q-btn>
                        <q-btn unelevated no-caps color="teal-8" type="submit" label="削除" :disable="accountEmail.trim() === ''" :loading="accountDeleting"></q-btn>
                    </div>
                </q-form>
            </q-card>
        </q-dialog>

        <q-dialog v-model="sourceDialog">
            <q-card class="card">
                <h2>データソース ID の発行</h2>
                <q-form @submit="createSource">
                    <q-input v-model="sourceName" outlined maxlength="100" label="名前" autofocus hint="データの送信（OTLP）で PC 名が送られると、その名前で上書きされます。"></q-input>
                    <div class="work-actions">
                        <q-btn outline no-caps color="teal-3" label="キャンセル" v-close-popup></q-btn>
                        <q-btn unelevated no-caps color="teal-8" type="submit" label="発行"></q-btn>
                    </div>
                </q-form>
            </q-card>
        </q-dialog>

        <q-dialog v-model="tokenDialog">
            <q-card class="card">
                <h2>アクセストークンの発行</h2>
                <p>発行したあと、アクセストークンの設定画面へ移動します。</p>
                <q-form @submit="issueToken">
                    <q-input v-model="tokenName" outlined maxlength="100" label="名前" autofocus></q-input>
                    <div class="work-actions">
                        <q-btn outline no-caps color="teal-3" label="キャンセル" v-close-popup></q-btn>
                        <q-btn unelevated no-caps color="teal-8" type="submit" label="発行"></q-btn>
                    </div>
                </q-form>
            </q-card>
        </q-dialog>
    </main>
</template>
<?php require ROOT_DIR . '/src/copy-button.php'; ?>