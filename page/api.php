<?php

declare(strict_types=1);

// GET /api. Public API documentation.
$apiPage = true;
?>
<main class="work-api">
    <header class="work-public-header">
        <a href="/">Work Signs</a>
        <h1>API 説明</h1>
        <p>外部ツールから計測値を送り、公開されたアクティビティを JSON で取得できます。</p>
        <nav class="work-api-nav" aria-label="API 説明の目次">
            <a href="#send">計測値を送る</a>
            <a href="#read">アクティビティを取得する</a>
        </nav>
    </header>

    <section id="send" class="work-public-card" aria-labelledby="send-heading">
        <h2 id="send-heading">計測値を送る</h2>
        <p><code>POST <?= h(BASE_URL) ?>/v1/metrics</code></p>
        <p>ホームの「データソース ID」で発行した ID を、OTLP/HTTP の Resource 属性 <code>service.instance.id</code> に入れます。PC 名を添える場合は <code>host.name</code> を追加します。どちらも <code>stringValue</code> で指定します。</p>
        <p>計測値はデータソースごとに1分単位で記録します。<code>timeUnixNano</code> は計測対象の分の開始時刻を Unix 時刻のナノ秒単位で表した10進文字列です。メトリクスごとに <code>gauge.dataPoints</code> を設け、値は <code>asDouble</code> に数値で入れます。複数分の値をまとめて送れます。</p>

        <h3>JSON の例</h3>
        <p>例の UUID を発行済みのデータソース ID に、時刻を計測対象の時刻に置き換えてください。</p>
        <pre><code>{
  "resourceMetrics": [
    {
      "resource": {
        "attributes": [
          {
            "key": "service.instance.id",
            "value": { "stringValue": "123e4567-e89b-42d3-a456-426614174000" }
          }
        ]
      },
      "scopeMetrics": [
        {
          "metrics": [
            {
              "name": "worksigns.cpu.utilization.max",
              "unit": "1",
              "gauge": {
                "dataPoints": [
                  { "timeUnixNano": "1789605300000000000", "asDouble": 0.125 }
                ]
              }
            }
          ]
        }
      ]
    }
  ]
}</code></pre>
        <p>この JSON を <code>activity.json</code> として保存した場合、次のコマンドで送れます。認証ヘッダーは不要です。</p>
        <pre><code>curl -X POST '<?= h(BASE_URL) ?>/v1/metrics' \
  -H 'Content-Type: application/json' \
  --data-binary @activity.json</code></pre>
        <p>成功時は HTTP 200 と <code>{}</code> が返ります。データソース ID の欠落や未登録の ID は HTTP 400 になります。</p>
        <p>同じデータソース ID と時刻で再送すると、その1分の記録を上書きします。再送時は残したい値をすべて含めてください。計測した結果がゼロなら <code>0</code> を送り、未計測の項目は省略します。</p>

        <h3>送信できるメトリクス</h3>
        <div class="work-api-table">
            <table>
                <thead>
                    <tr>
                        <th scope="col">メトリクス名</th>
                        <th scope="col">単位</th>
                        <th scope="col">値</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <th scope="row"><code>worksigns.input.keyboard.samples</code></th>
                        <td><code>{sample}</code></td>
                        <td>キーボード入力ありと判定した計測回数</td>
                    </tr>
                    <tr>
                        <th scope="row"><code>worksigns.input.other.samples</code></th>
                        <td><code>{sample}</code></td>
                        <td>キーボード以外の入力ありと判定した計測回数</td>
                    </tr>
                    <tr>
                        <th scope="row"><code>worksigns.cpu.utilization.max</code></th>
                        <td><code>1</code></td>
                        <td>CPU 使用率の最大値（0〜1）</td>
                    </tr>
                    <tr>
                        <th scope="row"><code>worksigns.memory.utilization.max</code></th>
                        <td><code>1</code></td>
                        <td>メモリ使用率の最大値（0〜1）</td>
                    </tr>
                    <tr>
                        <th scope="row"><code>worksigns.storage.utilization.max</code></th>
                        <td><code>1</code></td>
                        <td>システムドライブ使用率の最大値（0〜1）</td>
                    </tr>
                    <tr>
                        <th scope="row"><code>worksigns.codex.active</code></th>
                        <td><code>1</code></td>
                        <td>Codex のターン開始があれば 1、なければ 0</td>
                    </tr>
                    <tr>
                        <th scope="row"><code>worksigns.claude.active</code></th>
                        <td><code>1</code></td>
                        <td>Claude Code への発言があれば 1、なければ 0</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p>一覧にない名前のメトリクスは保存されません。</p>
    </section>

    <section id="read" class="work-public-card" aria-labelledby="read-heading">
        <h2 id="read-heading">アクティビティを取得する</h2>
        <p><code>GET <?= h(BASE_URL) ?>/v1/activity?{UUID}</code></p>
        <p>ホームの「アクティビティの共有」から「アクティビティ取得 API（JSON）」の URL をコピーします。公開がオンなら、その URL でログインせずにアクティビティを取得できます。公開されていない場合や該当する URL がない場合は HTTP 404 です。</p>

        <h3>パラメーター</h3>
        <ul>
            <li><code>h</code> は取得する時間数です。既定値は 72 です。</li>
            <li><code>b</code> は1時間あたりの区画数です。既定値は 4（15分ごと）です。60を割り切れない数は、指定値以下で最大の60の約数になります。</li>
            <li><code>detail</code> を付けると、区画ごとの詳しい計測値が得られます。</li>
        </ul>
        <pre><code>GET /v1/activity?{UUID}&amp;h=1&amp;b=2</code></pre>

        <h3>応答の例</h3>
        <pre><code>{
  "startAt": "2026-09-17T09:00:00+09:00",
  "hours": 1,
  "bucketMinutes": 30,
  "activity": [3, 0]
}</code></pre>
        <p><code>activity</code> の各要素は、<code>startAt</code> から古い順に並んだ区画ごとの活動分数です。この例では最初の30分のうち3分に活動がありました。同じ分に複数のデータソースで活動があっても1分として数えます。</p>
        <p><code>&amp;detail</code> を付けた応答では、<code>activity</code> に代わって <code>buckets</code> が返ります。各区画には、開始時刻 <code>startAt</code>、活動分数 <code>activeCount</code>、入力の合計 <code>keySamples</code>・<code>otherSamples</code>、使用率の最大値 <code>cpuMax</code>・<code>memoryMax</code>・<code>storageMax</code>、AI への発言の有無 <code>codexActive</code>・<code>claudeActive</code> が含まれます。</p>
    </section>
</main>