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
$sources = user_sources($uuid);
$publicUrl = BASE_URL . '/activity?' . $uuid;
?>
<h1>Work Signs</h1>
<form method="post" action="/home">
    <label><span><input type="checkbox" name="activity_public" value="1" <?= (int)$user['activity_public'] === 1 ? ' checked' : '' ?>> アクティビティを公開する</span></label>
    <button type="submit">設定を保存</button>
</form>
<h2>公開URL</h2>
<p><a href="<?= h($publicUrl) ?>"><?= h($publicUrl) ?></a></p>
<h2>データソースID</h2>
<p>Work SignsアプリのデータソースID欄に入力します。</p>
<?php if (count($sources) > 0): ?>
    <ul>
        <?php foreach ($sources as $source): ?>
            <li><code><?= h($source['source_id']) ?></code><?= $source['host_name'] === null ? '' : ' ' . h($source['host_name']) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<form method="post" action="/sources">
    <button type="submit">データソースIDを発行</button>
</form>
<?php print_activity_graph($uuid, $hours, $blocksPerHour) ?>
<form method="post" action="/logout">
    <button type="submit">ログアウト</button>
</form>