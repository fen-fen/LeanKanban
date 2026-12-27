<?php
/**
 * LeanKanban override of core `subtask/show` (v1.2.0).
 *
 * 任务详情「子任务」折叠区：
 *   - 子卡片 → 顶部显示「所属父卡片」；
 *   - 父卡片 → 列出关联子卡片（标题链接、列、状态、进度、负责人、时间、评论数）；
 *   - 原生 subtasks（如果项目本来就有）继续显示在下方。
 * 当任务没有任何 LeanKanban 关系时，输出与核心模板完全一致。
 */
$lkRelations = ['parent' => null, 'children' => []];
try {
    $lkHelper = $this->helper->getHelper('LeanKanbanHelper');
    if ($lkHelper && method_exists($lkHelper, 'getTaskRelations')) {
        $lkRelations = $lkHelper->getTaskRelations($task);
    }
} catch (\Throwable $lkHelperError) {
    $lkRelations = ['parent' => null, 'children' => []];
}
$lkParent = is_array($lkRelations['parent'] ?? null) ? $lkRelations['parent'] : null;
$lkChildren = is_array($lkRelations['children'] ?? null) ? $lkRelations['children'] : [];
$lkHasRelations = $lkParent !== null || $lkChildren !== [];
$lkNativeSubtasks = is_array($subtasks ?? null) ? $subtasks : [];

if (! $lkHasRelations) {
    // 与核心 subtask/show.php 完全一致，不干扰没有关联子卡的任务。
    ?>
    <details class="accordion-section" <?= empty($lkNativeSubtasks) ? '' : 'open' ?>>
        <summary class="accordion-title"><?= t('Sub-Tasks') ?></summary>
        <div class="accordion-content">
            <?= $this->render('subtask/table', [
                'subtasks' => $lkNativeSubtasks,
                'task' => $task,
                'editable' => $editable,
            ]) ?>
        </div>
    </details>
    <?php
    return;
}

$lkE = function ($value): string {
    return $this->text->e((string) $value);
};
$lkA = static function (string $message, ...$args) use ($lkE): string {
    return $lkE(e($message, ...$args));
};
$lkTip = function (array $lines): string {
    return $this->helper->getHelper('LeanKanbanHelper')->renderHelpTip($lines);
};
$lkNum = static function ($value): int {
    return max(0, (int) $value);
};
$lkTaskUrl = function ($taskId): string {
    return $this->url->href('TaskViewController', 'show', ['task_id' => (int) $taskId]);
};
$lkHours = static function ($value): string {
    $hours = (float) $value;
    if ($hours <= 0) {
        return '';
    }
    return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.') . 'h';
};
$lkProgress = $lkParent !== null ? max(0, min(100, (int) ($lkParent['progress'] ?? 0))) : 0;
?>
<details class="accordion-section lk-task-scope lk-task-subtasks" open>
    <summary class="accordion-title">
        <?= t('Sub-Tasks') ?>
        <?php if ($lkChildren !== []): ?>
            <span class="lk-task-count" title="<?= $lkA('Linked child cards: %d', count($lkChildren)) ?>"><i class="fa fa-sitemap" aria-hidden="true"></i> <?= count($lkChildren) ?></span>
        <?php endif; ?>
    </summary>
    <div class="accordion-content">
        <?php if ($lkParent !== null): ?>
            <?php $lkParentId = (int) ($lkParent['id'] ?? 0); ?>
            <div class="lk-task-parent" data-parent-task-id="<?= $lkParentId ?>">
                <span class="lk-task-parent-icon" aria-hidden="true"><i class="fa fa-level-up"></i></span>
                <div class="lk-task-parent-body">
                    <p class="lk-task-kicker"><?= t('Belongs to parent card') ?></p>
                    <a class="lk-task-parent-link" href="<?= $lkParentId > 0 ? $lkTaskUrl($lkParentId) : '#' ?>" title="<?= $lkParentId > 0 ? $lkA('View parent card #%d: %s', $lkParentId, (string) ($lkParent['title'] ?? '')) : $lkA('View parent card: %s', (string) ($lkParent['title'] ?? '')) ?>">
                        <span class="lk-task-parent-id">#<?= $lkParentId ?></span>
                        <span><?= $lkE($lkParent['title'] ?? t('(Untitled parent card)')) ?></span>
                    </a>
                    <div class="lk-task-child-meta">
                        <?php if (! empty($lkParent['column_name'])): ?>
                            <span class="lk-task-chip"><i class="fa fa-columns" aria-hidden="true"></i><?= $lkE($lkParent['column_name']) ?></span>
                        <?php endif; ?>
                        <?php if (array_key_exists('is_active', $lkParent) && empty($lkParent['is_active'])): ?>
                            <span class="lk-task-chip lk-task-chip--closed"><i class="fa fa-check-circle" aria-hidden="true"></i> <?= t('Status closed') ?></span>
                        <?php else: ?>
                                    <span class="lk-task-chip lk-task-chip--open"><i class="fa fa-dot-circle-o" aria-hidden="true"></i> <?= t('Status open') ?></span>
                        <?php endif; ?>
                        <span class="lk-task-chip"><i class="fa fa-tachometer" aria-hidden="true"></i><?= t('Progress:') ?> <strong><?= $lkProgress ?>%</strong></span>
                    </div>
                    <div class="lk-task-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $lkProgress ?>" aria-label="<?= $lkA('Parent card "%s" progress: %d%%', (string) ($lkParent['title'] ?? ''), $lkProgress) ?>">
                        <span style="width: <?= $lkProgress ?>%"></span>
                    </div>
                </div>
                <span class="lk-task-parent-progress" aria-hidden="true"><?= $lkProgress ?>%</span>
            </div>
        <?php endif; ?>

        <?php if ($lkChildren !== []): ?>
            <section class="lk-task-children" aria-label="<?= $lkA('Linked child cards') ?>">
                <div class="lk-task-children-head">
                    <div class="lk-title-row">
                        <h4 class="lk-task-children-title"><i class="fa fa-sitemap" aria-hidden="true"></i> <?= t('Linked child cards') ?> <span class="lk-task-children-count"><?= count($lkChildren) ?></span></h4>
                        <?= $lkTip([
                            t('The cards below are attached to the current card through native internal links. Click a title to open task details; progress can be changed in Lean Kanban.'),
                        ]) ?>
                    </div>
                </div>
                <ul class="lk-task-child-list">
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
                        $lkChildProgress = max(0, min(100, (int) ($lkChild['progress'] ?? 0)));
                        $lkChildColumn = trim((string) ($lkChild['column_name'] ?? ''));
                        $lkChildAssignee = trim((string) ($lkChild['assignee_name'] ?? ''));
                        $lkChildComments = $lkNum($lkChild['nb_comments'] ?? 0);
                        $lkChildSpent = $lkHours($lkChild['time_spent'] ?? 0);
                        $lkChildEstimated = $lkHours($lkChild['time_estimated'] ?? 0);
                        $lkChildCompletedAt = (int) ($lkChild['date_completed'] ?? 0);
                        $lkChildCompletedLabel = $lkChildCompletedAt > 0 ? (string) $this->dt->datetime($lkChildCompletedAt) : '';
                        ?>
                        <li class="lk-task-child<?= $lkChildActive ? '' : ' is-closed' ?>" data-child-task-id="<?= $lkChildId ?>">
                            <div class="lk-task-child-main">
                                <a class="lk-task-child-title" href="<?= $lkChildId > 0 ? $lkTaskUrl($lkChildId) : '#' ?>" title="<?= $lkA('View child card #%d: %s', $lkChildId, $lkChildTitle) ?>">
                                    <span class="lk-task-child-id">#<?= $lkChildId ?></span>
                                    <span class="lk-task-child-name"><?= $lkE($lkChildTitle) ?></span>
                                </a>
                                <div class="lk-task-child-meta">
                                    <?php if ($lkChildColumn !== ''): ?>
                                        <span class="lk-task-chip"><i class="fa fa-columns" aria-hidden="true"></i><?= $lkE($lkChildColumn) ?></span>
                                    <?php endif; ?>
                                    <?php if ($lkChildActive): ?>
                            <span class="lk-task-chip lk-task-chip--open"><i class="fa fa-dot-circle-o" aria-hidden="true"></i> <?= t('Status open') ?></span>
                                    <?php else: ?>
                                        <span class="lk-task-chip lk-task-chip--closed"><i class="fa fa-check-circle" aria-hidden="true"></i> <?= t('Status closed') ?></span>
                                    <?php endif; ?>
                                    <?php if ($lkChildAssignee !== ''): ?>
                                        <span class="lk-task-chip" title="<?= $lkA('Assignee: %s', $lkChildAssignee) ?>"><i class="fa fa-user" aria-hidden="true"></i><?= $lkE($lkChildAssignee) ?></span>
                                    <?php endif; ?>
                                    <span class="lk-task-chip" title="<?= $lkA('Comments: %d', $lkChildComments) ?>"><i class="fa fa-comment-o" aria-hidden="true"></i><?= $lkChildComments ?> <?= t('comments') ?></span>
                                    <?php if ($lkChildSpent !== '' || $lkChildEstimated !== ''): ?>
                                        <span class="lk-task-chip" title="<?= $lkChildEstimated !== '' ? $lkA('Time spent: %s, estimated: %s', $lkChildSpent !== '' ? $lkChildSpent : '0h', $lkChildEstimated) : $lkA('Time spent: %s', $lkChildSpent !== '' ? $lkChildSpent : '0h') ?>">
                                            <i class="fa fa-clock-o" aria-hidden="true"></i><?= $lkChildSpent !== '' ? $lkE($lkChildSpent) : '0h' ?><?= $lkChildEstimated !== '' ? ' / ' . t('estimated %s', $lkChildEstimated) : '' ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if ($lkChildCompletedLabel !== ''): ?>
                                        <span class="lk-task-chip"><i class="fa fa-calendar-o" aria-hidden="true"></i><?= t('Completed on %s', $lkChildCompletedLabel) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="lk-task-child-progress">
                                <div class="lk-task-progress-head">
                                    <span><?= t('Progress') ?></span>
                                    <strong><?= $lkChildProgress ?>%</strong>
                                </div>
                                <div class="lk-task-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $lkChildProgress ?>" aria-label="<?= $lkA('Progress for "%s": %d%%', $lkChildTitle, $lkChildProgress) ?>">
                                    <span style="width: <?= $lkChildProgress ?>%"></span>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if (! empty($lkNativeSubtasks)): ?>
            <section class="lk-task-native-subtasks" aria-label="<?= $lkA('Native subtasks') ?>">
                <h4 class="lk-task-native-title"><i class="fa fa-tasks" aria-hidden="true"></i> <?= t('Native subtasks') ?></h4>
                <?= $this->render('subtask/table', [
                    'subtasks' => $lkNativeSubtasks,
                    'task' => $task,
                    'editable' => $editable,
                ]) ?>
            </section>
        <?php endif; ?>
    </div>
</details>
