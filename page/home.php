<?php

declare(strict_types=1);

// GET /home, POST /home
session_start(SESSION_OPTIONS);
$uuid = confirm_login();
if ($uuid === null) {
    header('Location: /', true, 303);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    set_activity_public($uuid, isset($_POST['activity_public']));
    header('Location: /home', true, 303);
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
        <header class="work-home-heading">
            <h1>Work Signs</h1>
            <div class="work-home-actions">
                <q-btn outline no-caps color="teal-3" href="/download/" label="Windows アプリをダウンロード"></q-btn>
                <q-btn flat no-caps color="teal-3" href="/api" label="API 説明"></q-btn>
                <form method="post" action="/logout">
                    <q-btn outline no-caps color="teal-3" type="submit" label="ログアウト"></q-btn>
                </form>
            </div>
        </header>

        <div v-html="graph"></div>

        <section aria-labelledby="sharing-heading">
            <div class="work-home-heading">
                <h2 id="sharing-heading">アクティビティの共有</h2>
                <form class="work-home-actions" method="post" action="/home">
                    <q-toggle v-model="activityPublic" color="teal-4" label="アクティビティを公開する"></q-toggle>
                    <input v-if="activityPublic" type="hidden" name="activity_public" value="1">
                    <q-btn unelevated no-caps color="teal-8" type="submit" label="設定を保存"></q-btn>
                </form>
            </div>
            <q-list bordered separator class="work-home-list">
                <q-item v-for="link in links" :key="link.url" class="work-home-link-row">
                    <q-item-section class="work-home-link-name">{{ link.name }}</q-item-section>
                    <q-item-section class="work-home-value">
                        <div>
                            <a :href="link.url">{{ link.url }}</a>
                            <home-copy-button :value="link.url" name="URL" :label="link.name + 'の URL をコピー'"></home-copy-button>
                        </div>
                    </q-item-section>
                </q-item>
            </q-list>
        </section>

        <section aria-labelledby="sources-heading">
            <div class="work-home-heading">
                <h2 id="sources-heading">データソース ID</h2>
                <form method="post" action="/sources">
                    <q-btn unelevated no-caps color="teal-8" type="submit" label="データソース ID を発行"></q-btn>
                </form>
            </div>
            <p class="work-home-note">発行した ID を Work Signs アプリのデータソース ID 欄に入力します。</p>
            <q-markup-table v-if="sources.length" flat bordered wrap-cells class="work-home-list work-home-sources">
                <template v-slot:default>
                    <colgroup>
                        <col class="work-home-source-id">
                        <col>
                    </colgroup>
                    <thead>
                        <tr>
                            <th scope="col">データソース ID</th>
                            <th scope="col">名前</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="source in sources" :key="source.source_id" class="work-home-source-row">
                            <td>
                                <code>{{ source.source_id }}</code>
                                <home-copy-button :value="source.source_id" name="データソース ID" :label="'データソース ID ' + source.source_id + ' をコピー'"></home-copy-button>
                            </td>
                            <td>{{ source.host_name }}</td>
                        </tr>
                    </tbody>
                </template>
            </q-markup-table>
        </section>
    </main>
</template>
<template id="home-copy-button-template">
    <q-btn class="work-home-copy-button" flat round dense size="sm" color="teal-3" :aria-label="label" title="コピー" @click="copy">
        <svg viewBox="0 0 20 20" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
            <rect x="7" y="7" width="10" height="10" rx="1.5"></rect>
            <path d="M5 13H4.5A1.5 1.5 0 0 1 3 11.5v-7A1.5 1.5 0 0 1 4.5 3h7A1.5 1.5 0 0 1 13 4.5V5"></path>
        </svg>
    </q-btn>
</template>