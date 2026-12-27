<?php
/**
 * LeanKanban override of `task/analytics` (v1.2.0).
 *
 * 没有子卡时与核心 Kanboard 展示完全一致；父卡片存在关联子卡时，在核心
 * 单卡口径之外给出「含子卡片」聚合：工作时间/周期时间跨度、每列用时合计、
 * 以及子卡片时间明细。
 */
$lkTask = is_array($task ?? null) ? $task : [];
$lkAnalytics = null;
try {
    $lkHelper = $this->helper->getHelper('LeanKanbanHelper');
    if ($lkHelper && method_exists($lkHelper, 'getAnalytics')) {
        $lkAnalytics = $lkHelper->getAnalytics($lkTask);
    }
} catch (\Throwable $lkHelperError) {
    $lkAnalytics = null;
}
$lkChildren = is_array($lkAnalytics['children'] ?? null) ? $lkAnalytics['children'] : [];
$lkHasChildren = ($lkAnalytics !== null) && (! empty($lkAnalytics['has_children']) || $lkChildren !== []);
$lkTip = function (array $lines): string {
    return $this->helper->getHelper('LeanKanbanHelper')->renderHelpTip($lines);
};

if (! $lkHasChildren) {
    // ── 无子卡：与核心 task/analytics.php 完全一致 ──────────────────────
    ?>
    <?= $this->render('task/details', [
        'task' => $task,
        'tags' => $tags,
        'project' => $project,
        'editable' => false,
    ]) ?>

    <div class="page-header">
        <div class="lk-title-row">
            <h2><?= t('Analytics') ?></h2>
            <?= $lkTip([
                t('The lead time is the duration between the task creation and the completion.'),
                t('The cycle time is the duration between the start date and the completion.'),
                t('If the task is not closed the current time is used instead of the completion date.'),
            ]) ?>
        </div>
    </div>

    <div class="panel">
        <ul>
            <li><?= t('Lead time: ').'<strong>'.$this->dt->duration($lead_time) ?></strong></li>
            <li><?= t('Cycle time: ').'<strong>'.$this->dt->duration($cycle_time) ?></strong></li>
        </ul>
    </div>

    <h3><?= t('Time spent in each column') ?></h3>

    <?= $this->app->component('chart-task-time-column', [
        'metrics' => $time_spent_columns,
        'label' => t('Time spent'),
    ]) ?>

    <table class="table-striped">
        <tr>
            <th><?= t('Column') ?></th>
            <th><?= t('Time spent') ?></th>
        </tr>
        <?php foreach ($time_spent_columns as $column): ?>
        <tr>
            <td><?= $this->text->e($column['title']) ?></td>
            <td><?= $this->dt->duration($column['time_spent']) ?></td>
        </tr>
        <?php endforeach ?>
    </table>

    <?php
    return;
}

$lkE = function ($value): string {
    return $this->text->e((string) $value);
};
$lkA = static function (string $message, ...$args) use ($lkE): string {
    return $lkE(e($message, ...$args));
};
$lkNum = static function ($value): int {
    return max(0, (int) $value);
};
$lkTaskUrl = function ($taskId): string {
    return $this->url->href('TaskViewController', 'show', ['task_id' => (int) $taskId]);
};

$lkAggLead = (int) ($lkAnalytics['lead_time'] ?? $lead_time ?? 0);
$lkAggCycle = (int) ($lkAnalytics['cycle_time'] ?? $cycle_time ?? 0);
$lkSelfLead = (int) ($lkAnalytics['self_lead_time'] ?? $lead_time ?? 0);
$lkSelfCycle = (int) ($lkAnalytics['self_cycle_time'] ?? $cycle_time ?? 0);
$lkAggColumns = is_array($lkAnalytics['time_spent_columns'] ?? null)
    ? $lkAnalytics['time_spent_columns']
    : (is_array($time_spent_columns ?? null) ? $time_spent_columns : []);
$lkSelfColumns = is_array($lkAnalytics['self_time_spent_columns'] ?? null)
    ? $lkAnalytics['self_time_spent_columns']
    : (is_array($time_spent_columns ?? null) ? $time_spent_columns : []);
$lkChildCount = $lkNum($lkAnalytics['child_count'] ?? count($lkChildren));
$lkChildrenLeadSum = $lkNum($lkAnalytics['children_lead_sum'] ?? 0);
$lkChildrenTimeSpentTotal = $lkNum($lkAnalytics['children_time_spent_total'] ?? 0);

// Merge per-column aggregation with the single-task values by column id/title.
$lkColumnRows = [];
foreach ($lkAggColumns as $lkColRow) {
    if (! is_array($lkColRow)) {
        continue;
    }
    $lkColKey = (string) ($lkColRow['id'] ?? $lkColRow['title'] ?? '');
    if ($lkColKey === '') {
        continue;
    }
    $lkColumnRows[$lkColKey] = [
        'id' => $lkColRow['id'] ?? '',
        'title' => (string) ($lkColRow['title'] ?? ''),
        'agg' => (int) ($lkColRow['time_spent'] ?? 0),
        'self' => 0,
    ];
}
foreach ($lkSelfColumns as $lkSelfColRow) {
    if (! is_array($lkSelfColRow)) {
        continue;
    }
    $lkColKey = (string) ($lkSelfColRow['id'] ?? $lkSelfColRow['title'] ?? '');
    if ($lkColKey === '') {
        continue;
    }
    if (! isset($lkColumnRows[$lkColKey])) {
        $lkColumnRows[$lkColKey] = [
            'id' => $lkSelfColRow['id'] ?? '',
            'title' => (string) ($lkSelfColRow['title'] ?? ''),
            'agg' => 0,
            'self' => 0,
        ];
    }
    $lkColumnRows[$lkColKey]['self'] = (int) ($lkSelfColRow['time_spent'] ?? 0);
    if ($lkColumnRows[$lkColKey]['title'] === '') {
        $lkColumnRows[$lkColKey]['title'] = (string) ($lkSelfColRow['title'] ?? '');
    }
}
$lkAggLeadDisplay = $lkAggLead > 0 ? (string) $this->dt->duration($lkAggLead) : '0';
$lkAggCycleDisplay = $lkAggCycle > 0 ? (string) $this->dt->duration($lkAggCycle) : '0';
$lkSelfLeadDisplay = $lkSelfLead > 0 ? (string) $this->dt->duration($lkSelfLead) : '0';
$lkSelfCycleDisplay = $lkSelfCycle > 0 ? (string) $this->dt->duration($lkSelfCycle) : '0';
$lkAggColSum = 0;
$lkSelfColSum = 0;
foreach ($lkColumnRows as $lkColSumRow) {
    $lkAggColSum += (int) $lkColSumRow['agg'];
    $lkSelfColSum += (int) $lkColSumRow['self'];
}

$lkAnalyticsHelpTip = $lkTip([
    t('Lead time and cycle time combine the parent card and all child cards from the earliest creation/start to the latest completion (unfinished tasks use the current time); time per column is summed across tasks. The parent-card-only values match the core analytics and are shown alongside for comparison.'),
    t('%d child cards · Parallel time is counted once in the combined span', $lkChildCount),
    t('Lead time and cycle time including child cards use the combined span (overlapping time is counted once); the sum of child lead times (%s) and total time in columns (%s) are sums of independent per-card statistics.', $lkChildrenLeadSum > 0 ? (string) $this->dt->duration($lkChildrenLeadSum) : '0', $lkChildrenTimeSpentTotal > 0 ? (string) $this->dt->duration($lkChildrenTimeSpentTotal) : '0'),
    t('The lead time is the duration between the task creation and the completion.'),
    t('The cycle time is the duration between the start date and the completion.'),
    t('If the task is not closed the current time is used instead of the completion date.'),
]);
?>
<?= $this->render('task/details', [
    'task' => $task,
    'tags' => $tags,
    'project' => $project,
    'editable' => false,
]) ?>

<div class="page-header">
    <h2><?= t('Analytics') ?></h2>
</div>

<div class="lk-task-scope lk-analytics">
    <section class="lk-analytics-hero" aria-label="<?= $lkA('Time statistics including child cards') ?>">
        <div class="lk-analytics-hero-copy">
            <p class="lk-analytics-kicker"><span class="lk-analytics-kicker-icon" aria-hidden="true"><i class="fa fa-sitemap"></i></span><?= t('Including child cards scope') ?></p>
            <div class="lk-title-row">
                <h3 class="lk-analytics-hero-title"><?= t('Combined effort: parent card + %d child cards', $lkChildCount) ?></h3>
                <?= $lkAnalyticsHelpTip ?>
            </div>
        </div>
        <div class="lk-analytics-hero-metrics">
            <div class="lk-analytics-metric lk-analytics-metric--lead">
                <span class="lk-analytics-metric-label"><?= t('Lead time (including child cards)') ?></span>
                <strong class="lk-analytics-metric-value"><?= $lkE($lkAggLeadDisplay) ?></strong>
                <span class="lk-analytics-metric-sub"><?= t('Parent card only: %s', $lkSelfLeadDisplay) ?></span>
            </div>
            <div class="lk-analytics-metric lk-analytics-metric--cycle">
                <span class="lk-analytics-metric-label"><?= t('Cycle time (including child cards)') ?></span>
                <strong class="lk-analytics-metric-value"><?= $lkE($lkAggCycleDisplay) ?></strong>
                <span class="lk-analytics-metric-sub"><?= t('Parent card only: %s', $lkSelfCycleDisplay) ?></span>
            </div>
            <div class="lk-analytics-metric lk-analytics-metric--sum">
                <span class="lk-analytics-metric-label"><?= t('Sum of child lead times') ?></span>
                <strong class="lk-analytics-metric-value"><?= $lkE($lkChildrenLeadSum > 0 ? (string) $this->dt->duration($lkChildrenLeadSum) : '0') ?></strong>
            </div>
        </div>
    </section>

    <div class="lk-analytics-grid">
        <section class="lk-analytics-panel lk-analytics-panel--chart" aria-label="<?= $lkA('Time spent in each task column (including child cards)') ?>">
            <div class="lk-analytics-panel-head">
                <div class="lk-title-row">
                    <h3 class="lk-analytics-panel-title"><i class="fa fa-bar-chart" aria-hidden="true"></i> <?= t('Time spent in each task column (including child cards)') ?></h3>
                    <?= $lkTip([
                        t('Total time spent by the parent card and all child cards in each column.'),
                    ]) ?>
                </div>
            </div>
            <?= $this->app->component('chart-task-time-column', [
                'metrics' => $lkAggColumns,
                'label' => t('Time spent'),
            ]) ?>
        </section>

        <section class="lk-analytics-panel lk-analytics-panel--table" aria-label="<?= $lkA('Time spent comparison by column') ?>">
            <div class="lk-analytics-panel-head">
                <div class="lk-title-row">
                    <h3 class="lk-analytics-panel-title"><i class="fa fa-columns" aria-hidden="true"></i> <?= t('Time spent comparison by column') ?></h3>
                    <?= $lkTip([
                        t('Including child cards total vs. parent card only.'),
                    ]) ?>
                </div>
            </div>
            <div class="lk-analytics-table-wrap">
                <table class="lk-analytics-table lk-analytics-column-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= t('Column header') ?></th>
                            <th scope="col" class="lk-analytics-num"><?= t('Including child cards') ?></th>
                            <th scope="col" class="lk-analytics-num"><?= t('Parent card only') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($lkColumnRows as $lkColRow): ?>
                            <tr>
                                <td><span class="lk-analytics-col-name"><?= $lkE($lkColRow['title'] !== '' ? $lkColRow['title'] : '—') ?></span></td>
                                <td class="lk-analytics-num lk-analytics-num--strong"><?= $lkE($lkColRow['agg'] > 0 ? (string) $this->dt->duration($lkColRow['agg']) : '0') ?></td>
                                <td class="lk-analytics-num"><?= $lkE($lkColRow['self'] > 0 ? (string) $this->dt->duration($lkColRow['self']) : '0') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($lkColumnRows === []): ?>
                            <tr><td colspan="3" class="lk-analytics-empty"><?= t('No column time data yet') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row"><?= t('Total (time in all columns)') ?></th>
                            <td class="lk-analytics-num lk-analytics-num--strong"><?= $lkE($lkAggColSum > 0 ? (string) $this->dt->duration($lkAggColSum) : '0') ?></td>
                            <td class="lk-analytics-num"><?= $lkE($lkSelfColSum > 0 ? (string) $this->dt->duration($lkSelfColSum) : '0') ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    </div>

    <section class="lk-analytics-children" aria-label="<?= $lkA('Child card time details') ?>">
        <div class="lk-analytics-panel-head">
            <div class="lk-title-row">
                <h3 class="lk-analytics-panel-title"><i class="fa fa-list-ul" aria-hidden="true"></i> <?= t('Child card time details') ?> <span class="lk-analytics-count"><?= $lkChildCount ?></span></h3>
                <?= $lkTip([
                    t('Each child card shows its current column, status, lead time, cycle time, total time in columns, and assignee; click a title to open the child task details.'),
                ]) ?>
            </div>
        </div>
        <div class="lk-analytics-table-wrap">
            <table class="lk-analytics-table lk-analytics-children-table">
                <thead>
                    <tr>
                        <th scope="col"><?= t('Child card') ?></th>
                        <th scope="col"><?= t('Current column') ?></th>
                        <th scope="col"><?= t('Status') ?></th>
                        <th scope="col" class="lk-analytics-num"><?= t('Work time') ?></th>
                        <th scope="col" class="lk-analytics-num"><?= t('Cycle time') ?></th>
                        <th scope="col" class="lk-analytics-num"><?= t('Total time in columns') ?></th>
                        <th scope="col"><?= t('Owner name') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lkChildren as $lkChild): ?>
                        <?php
                        if (! is_array($lkChild)) {
                            continue;
                        }
                        $lkChildId = (int) ($lkChild['id'] ?? 0);
                        $lkChildTitle = trim((string) ($lkChild['title'] ?? ''));
                        if ($lkChildTitle === '') {
                            $lkChildTitle = t('(Untitled child task)');
                        }
                        $lkChildActive = array_key_exists('is_active', $lkChild) ? ! empty($lkChild['is_active']) : true;
                        $lkChildColumn = trim((string) ($lkChild['column_name'] ?? ''));
                        $lkChildLead = (int) ($lkChild['lead_time'] ?? 0);
                        $lkChildCycle = (int) ($lkChild['cycle_time'] ?? 0);
                        $lkChildColumnTotal = (int) ($lkChild['column_time_total'] ?? 0);
                        $lkChildAssignee = trim((string) ($lkChild['assignee_name'] ?? ''));
                        ?>
                        <tr class="lk-analytics-child-row<?= $lkChildActive ? '' : ' is-closed' ?>" data-child-task-id="<?= $lkChildId ?>">
                            <td>
                                <a class="lk-analytics-child-link" href="<?= $lkChildId > 0 ? $lkTaskUrl($lkChildId) : '#' ?>" title="<?= $lkA('View child card #%d: %s', $lkChildId, $lkChildTitle) ?>">
                                    <span class="lk-analytics-child-id">#<?= $lkChildId ?></span>
                                    <span class="lk-analytics-child-title"><?= $lkE($lkChildTitle) ?></span>
                                </a>
                            </td>
                            <td><?= $lkE($lkChildColumn !== '' ? $lkChildColumn : '—') ?></td>
                            <td>
                                <?php if ($lkChildActive): ?>
                            <span class="lk-analytics-status lk-analytics-status--open"><i class="fa fa-dot-circle-o" aria-hidden="true"></i> <?= t('Status open') ?></span>
                                <?php else: ?>
                                    <span class="lk-analytics-status lk-analytics-status--closed"><i class="fa fa-check-circle" aria-hidden="true"></i> <?= t('Status closed') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="lk-analytics-num"><?= $lkE($lkChildLead > 0 ? (string) $this->dt->duration($lkChildLead) : '0') ?></td>
                            <td class="lk-analytics-num"><?= $lkE($lkChildCycle > 0 ? (string) $this->dt->duration($lkChildCycle) : '0') ?></td>
                            <td class="lk-analytics-num lk-analytics-num--strong"><?= $lkE($lkChildColumnTotal > 0 ? (string) $this->dt->duration($lkChildColumnTotal) : '0') ?></td>
                            <td><?= $lkE($lkChildAssignee !== '' ? $lkChildAssignee : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
