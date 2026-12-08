<?php

declare(strict_types=1);

// Prints the activity graph of the login UUID. The data is put into the page as JSON and assets/app.js draws it.
function print_activity_graph(string $uuid, int $hours, int $blocksPerHour): void
{
    $summary = activity_summary($uuid, $hours, $blocksPerHour);
?>
    <section class="activity card" aria-labelledby="activity-heading">
        <h2 id="activity-heading">直近のアクティビティ</h2>
        <p class="activity-note">直近<?= $hours ?>時間 · 1時間あたり<?= $blocksPerHour ?>区画 · <?= h($summary['timeZone']) ?></p>
        <div class="activity-frame">
            <div class="activity-fade">
                <div class="activity-scroll" data-scroll>
                    <div class="activity-grid" data-grid></div>
                </div>
            </div>
            <p class="activity-note" data-detail aria-live="polite"></p>
        </div>
        <script type="application/json" data-activity>
            <?= json_encode($summary, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?>
        </script>
    </section>
<?php
}

// Prints the activity by the day of the week and the time of the day of the login UUID as a heat map, the days of the week in the rows and the time in the columns. assets/app.js draws it.
function print_activity_week(string $uuid): void
{
    $summary = activity_week_summary($uuid);
?>
    <section class="activity-week card" aria-labelledby="activity-week-heading">
        <h2 id="activity-week-heading">曜日と時間帯の統計</h2>
        <p class="activity-note">直近の記録から<?= intdiv($summary['hours'], 168) ?>週間 · 30分毎の活動割合 · <?= h($summary['timeZone']) ?></p>
        <div class="activity-frame">
            <div class="activity-scroll">
                <div class="week-grid" data-week-grid></div>
            </div>
            <p class="activity-note" data-week-detail aria-live="polite"></p>
        </div>
        <script type="application/json" data-activity-week>
            <?= json_encode($summary, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?>
        </script>
    </section>
<?php
}
