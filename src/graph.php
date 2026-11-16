<?php

declare(strict_types=1);

// Prints the activity graph of the login UUID. The data is put into the page as JSON and assets/app.js draws it.
function print_activity_graph(string $uuid, int $hours, int $blocksPerHour): void
{
    $summary = activity_summary($uuid, $hours, $blocksPerHour);
?>
    <section class="activity" aria-labelledby="activity-heading">
        <h2 id="activity-heading">直近のアクティビティ</h2>
        <p class="activity-note">直近<?= $hours ?>時間 · 1時間あたり<?= $blocksPerHour ?>区画 · <?= h($summary['timeZone']) ?></p>
        <div class="activity-fade">
            <div class="activity-scroll" data-scroll>
                <div class="activity-grid" data-grid></div>
            </div>
        </div>
        <p class="activity-note" data-detail aria-live="polite"></p>
        <script type="application/json" data-activity>
            <?= json_encode($summary, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?>
        </script>
    </section>
<?php
}
