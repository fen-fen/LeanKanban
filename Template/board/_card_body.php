<?php
if (! function_exists('lean_kanban_render_card_body')) {
    /**
     * Render one LeanKanban card from a prepared view-variable map.
     *
     * Declared once per request and shared by the full board renderer and the
     * single-card refresh endpoint. Keeps the card markup and derived card
     * state in one place without re-declaring helpers for every card.
     */
    function lean_kanban_render_card_body(array $__vars)
    {
        extract($__vars);
    $taskId = (int) ($task['id'] ?? 0);
    $title = trim((string) ($task['title'] ?? ''));
    if ($title === '') {
        $title = t('(Untitled task)');
    }
    $kindLabel = $kind === 'parent' ? t('Parent card') : t('Child card');
    $columnId = (int) ($task['column_id'] ?? 0);
    $swimlaneId = (int) ($task['swimlane_id'] ?? 0);
    $columnIndex = $lkColumnIndex[$columnId] ?? -1;
    $columnTitle = (string) ($task['column_name'] ?? '');
    if ($columnTitle === '' && $columnIndex >= 0) {
        $columnTitle = (string) ($lkColumns[$columnIndex]['title'] ?? '');
    }
    $colorId = trim((string) ($task['color_id'] ?? ''));
    $colorLabel = $colorId !== '' ? (string) ($lkColors[$colorId] ?? $colorId) : '';
    $description = $lkExcerpt($task['description'] ?? '');
    $taskUrl = $lkTaskUrl($taskId);

    $assignee = trim((string) ($task['assignee_name'] ?? ''));
    if ($assignee === '') {
        $assignee = trim((string) ($task['assignee_username'] ?? ''));
    }

    $started = (int) ($task['date_started'] ?? 0);
    $startedLabel = $started > 0 ? $lkCardDateLabel($started) : '';
    $startedInput = $lkCardDateInput($started);
    $due = (int) ($task['date_due'] ?? 0);
    $dueLabel = $due > 0 ? $lkCardDateLabel($due) : '';
    $dueInput = $lkCardDateInput($due);
    $isDoneColumn = isset($lkDoneColumnIds[$columnId]);
    // A date-only due value (midnight) is due through the end of that calendar
    // day, matching Kanboard's date convention. Timed values are due at their
    // exact minute. This gives date-only cards the same overdue day as before
    // while letting timed deadlines become overdue right after their time.
    $dueHasTime = $due > 0 && date('Hi', $due) !== '0000';
    $dueDeadline = $due > 0 ? ($dueHasTime ? $due : strtotime('tomorrow', $due) - 1) : 0;
    $dueNow = time();
    $isOverdue = $dueDeadline > 0 && ! $isDoneColumn && $dueDeadline < $dueNow;
    $dueSecondsLeft = $dueDeadline > 0 && ! $isDoneColumn ? $dueDeadline - $dueNow : 0;
    $isDueSoon = ! $isOverdue && $dueSecondsLeft > 0 && $dueSecondsLeft <= 2 * 86400;
    $dueDaysLeft = $isDueSoon ? max(1, (int) ceil($dueSecondsLeft / 86400)) : 0;
    $dueState = $isOverdue ? 'overdue' : ($isDueSoon ? 'due-soon' : '');
    $dueBadgeLabel = $isOverdue
        ? t('Overdue')
        : ($isDueSoon ? t('Due soon · %d days left', $dueDaysLeft) : '');

    $metaValues = is_array($task['meta_values'] ?? null) ? $task['meta_values'] : [];
    $shownCustomFields = [];
    $metaEditValues = [];
    foreach ($lkMetaFields as $metaField) {
        $metaKey = (string) ($metaField['key'] ?? '');
        if ($metaKey === '') {
            continue;
        }
        $metaValue = (string) ($metaValues[$metaKey] ?? '');
        $metaEditValues[$metaKey] = $lkMetaInputValue($metaField, $metaValue);
        if (trim($metaValue) === '') {
            continue;
        }
        $shownCustomFields[] = [
            'key' => $metaKey,
            'label' => (string) ($metaField['label'] ?? $metaKey),
            'display' => $lkFormatMetaValue($metaField, $metaValue),
            'value' => $metaValue,
        ];
    }
    $metaEditJson = json_encode($metaEditValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    if ($metaEditJson === false) {
        $metaEditJson = '{}';
    }

    $nbSubtasks = $lkNum($task['nb_subtasks'] ?? 0);
    $nbCompletedSubtasks = min($nbSubtasks, $lkNum($task['nb_completed_subtasks'] ?? 0));
    $lkProgress = max(0, min(100, (int) ($task['progress'] ?? 0)));
    $lkProgressCustom = ! empty($task['progress_custom']);
    $lkNbComments = $lkNum($task['nb_comments'] ?? 0);
    $lkTimeSpentValue = number_format((float) ($task['time_spent'] ?? 0), 2, '.', '');
    $lkProgressTitle = e('Edit progress for %s #%d (current: %d%%)', $kindLabel, $taskId, $lkProgress);
    $lkCommentTitle = e('Add a comment to %s #%d (current: %d comments)', $kindLabel, $taskId, $lkNbComments);

    $tags = [];
    if (is_array($task['tags'] ?? null)) {
        foreach ($task['tags'] as $tag) {
            if (is_array($tag)) {
                $tagName = trim((string) ($tag['name'] ?? ''));
                if ($tagName !== '') {
                    $tags[] = ['name' => $tagName, 'color' => (string) ($tag['color_id'] ?? '')];
                }
            } elseif (is_string($tag) && trim($tag) !== '') {
                $tags[] = ['name' => trim($tag), 'color' => ''];
            }
        }
    }
    $shownTags = array_slice($tags, 0, 2);
    $moreTags = count($tags) - count($shownTags);
    $allTagNames = implode(t(', '), array_map(static fn (array $tag): string => $tag['name'], $tags));
    $tagNamesJson = json_encode(array_map(static fn (array $tag): string => $tag['name'], $tags), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    if ($tagNamesJson === false) {
        $tagNamesJson = '[]';
    }

    $prevColumn = $columnIndex > 0 ? ($lkColumns[$columnIndex - 1] ?? null) : null;
    $nextColumn = ($columnIndex >= 0 && $columnIndex < $lkColumnCount - 1) ? ($lkColumns[$columnIndex + 1] ?? null) : null;
    $prevTitle = $prevColumn !== null ? (string) ($prevColumn['title'] ?? '') : '';
    $nextTitle = $nextColumn !== null ? (string) ($nextColumn['title'] ?? '') : '';
    $leftLabel = $prevColumn !== null
        ? e('Move %s #%d left to "%s"', $kindLabel, $taskId, $prevTitle)
        : e('%s #%d is already in the leftmost column and cannot move left', $kindLabel, $taskId);
    $rightLabel = $nextColumn !== null
        ? e('Move %s #%d right to "%s"', $kindLabel, $taskId, $nextTitle)
        : e('%s #%d is already in the rightmost column and cannot move right', $kindLabel, $taskId);
    $hasMoveButtons = $lkCanWrite && count($lkColumns) > 1;
    $hasMeta = $assignee !== '' || $started > 0 || $due > 0 || $nbSubtasks > 0 || ($kind === 'parent' && $childrenTotal > 0);

    ?>
    <article class="lk-card lk-card--<?= $kind ?><?= $dueState !== '' ? ' is-' . $dueState : '' ?>"
             data-task-id="<?= $taskId ?>"
             data-card-kind="<?= $kind ?>"
             data-parent-id="<?= $parentId ?>"
             data-parent-title="<?= $lkE($parentTitle) ?>"
             data-column-id="<?= $columnId ?>"
             data-column-title="<?= $lkE($columnTitle) ?>"
             data-swimlane-id="<?= $swimlaneId ?>"
             data-title="<?= $lkE($title) ?>"
             data-color-id="<?= $lkE($colorId) ?>"
             data-description="<?= $lkE((string) ($task['description'] ?? '')) ?>"
             data-tags="<?= $lkE($tagNamesJson) ?>"
             data-date-started="<?= $started > 0 ? $started : '' ?>"
             data-date-due="<?= $due > 0 ? $due : '' ?>"
             data-date-started-input="<?= $lkE($startedInput) ?>"
             data-date-due-input="<?= $lkE($dueInput) ?>"
             data-due-state="<?= $dueState ?>"
             data-custom-fields="<?= $lkE($metaEditJson) ?>"
             data-progress="<?= $lkProgress ?>"
             data-progress-custom="<?= $lkProgressCustom ? '1' : '0' ?>"
             data-comment-count="<?= $lkNbComments ?>"
             data-time-spent="<?= $lkE($lkTimeSpentValue) ?>"
             aria-label="<?= $lkA('%s #%d: %s', $kindLabel, $taskId, $title) ?>">
        <span class="lk-card-rail" aria-hidden="true"></span>
        <div class="lk-card-top">
            <span class="lk-card-id">#<?= $taskId ?></span>
            <?php if ($colorId !== ''): ?>
                <span class="lk-card-color" data-color="<?= $lkE($colorId) ?>" title="<?= $lkA('Task color: %s', $colorLabel) ?>" aria-hidden="true"></span>
            <?php endif; ?>
            <?php if ($dueState !== ''): ?>
                <span class="lk-card-due-badge lk-card-due-badge--<?= $dueState ?>" data-due-badge="<?= $dueState ?>">
                    <i class="fa <?= $isOverdue ? 'fa-exclamation-circle' : 'fa-clock-o' ?>" aria-hidden="true"></i>
                    <span><?= $lkE($dueBadgeLabel) ?></span>
                </span>
            <?php endif; ?>
            <?php if ($lkCanWrite): ?>
                <span class="lk-card-grip" title="<?= $lkA('Drag to move card') ?>" aria-hidden="true"><i class="fa fa-arrows" aria-hidden="true"></i></span>
            <?php endif; ?>
            <?php if ($lkCanWrite && $isDoneColumn): ?>
                <button type="button" class="lk-card-archive-btn" data-action="archive-card" data-task-id="<?= $taskId ?>" data-task-title="<?= $lkE($title) ?>" data-task-kind="<?= $kind ?>" aria-label="<?= $lkA('Archive %s #%d: %s', $kindLabel, $taskId, $title) ?>" title="<?= $lkA('Archive %s #%d: %s', $kindLabel, $taskId, $title) ?>">
                    <i class="fa fa-archive" aria-hidden="true"></i><span><?= t('Archive') ?></span>
                </button>
            <?php endif; ?>
        </div>
        <h4 class="lk-card-title" id="lk-card-title-<?= $taskId ?>">
            <a class="lk-card-link" href="<?= $taskUrl ?>" draggable="false" title="<?= $lkA('View %s #%d: %s', $kindLabel, $taskId, $title) ?>"><?= $lkE($title) ?></a>
        </h4>
        <?php if ($description !== ''): ?>
            <p class="lk-card-desc"><?= $lkE($description) ?></p>
        <?php endif; ?>
        <?php if ($tags !== []): ?>
            <div class="lk-card-tags" aria-label="<?= $lkA('Tags') ?>">
                <?php foreach ($shownTags as $tag): ?>
                    <span class="lk-tag"<?= $tag['color'] !== '' ? ' data-color="' . $lkE($tag['color']) . '"' : '' ?> title="<?= $lkA('Tag: %s', $tag['name']) ?>"><span class="lk-tag-dot" aria-hidden="true"></span><?= $lkE($tag['name']) ?></span>
                <?php endforeach; ?>
                <?php if ($moreTags > 0): ?>
                    <span class="lk-tag lk-tag--more" title="<?= $lkA('All tags: %s', $allTagNames) ?>">+<?= $moreTags ?></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($hasMeta): ?>
            <div class="lk-card-meta">
                <?php if ($assignee !== ''): ?>
                    <span class="lk-meta-chip lk-meta-chip--owner" title="<?= $lkA('Assignee: %s', $assignee) ?>">
                        <span class="lk-avatar" aria-hidden="true"><?= $lkE($lkInitial($assignee)) ?></span>
                        <span class="lk-meta-label"><?= $lkE($assignee) ?></span>
                    </span>
                <?php endif; ?>
                <?php if ($started > 0): ?>
                    <span class="lk-meta-chip lk-meta-chip--date lk-meta-chip--start" data-date-field="date_started" title="<?= $lkA('Start time: %s', $startedLabel) ?>">
                        <i class="fa fa-play-circle-o" aria-hidden="true"></i>
                        <span class="lk-meta-label"><span class="lk-meta-prefix"><?= t('Start') ?></span> <?= $lkE($startedLabel) ?></span>
                    </span>
                <?php endif; ?>
                <?php if ($due > 0): ?>
                    <span class="lk-meta-chip lk-meta-chip--date lk-meta-chip--due<?= $dueState !== '' ? ' is-' . $dueState : '' ?>" data-date-field="date_due" data-due-state="<?= $dueState ?>" title="<?= $isOverdue ? $lkA('Overdue · Due date: %s', $dueLabel) : $lkA('Due date: %s', $dueLabel) ?>">
                        <i class="fa fa-calendar-o" aria-hidden="true"></i>
                        <span class="lk-meta-label"><span class="lk-meta-prefix"><?= t('Due') ?></span> <?= $lkE($dueLabel) ?></span>
                    </span>
                <?php endif; ?>
                <?php if ($nbSubtasks > 0): ?>
                    <span class="lk-meta-chip" title="<?= $lkA('Subtasks completed: %d/%d', $nbCompletedSubtasks, $nbSubtasks) ?>">
                        <i class="fa fa-tasks" aria-hidden="true"></i>
                        <span class="lk-meta-label"><?= $nbCompletedSubtasks ?>/<?= $nbSubtasks ?></span>
                    </span>
                <?php endif; ?>
                <?php if ($kind === 'parent' && $childrenTotal > 0): ?>
                    <span class="lk-meta-chip lk-meta-chip--children" title="<?= $lkA('This parent card has %d child cards in this swimlane.', $childrenTotal) ?>">
                        <i class="fa fa-sitemap" aria-hidden="true"></i>
                        <span class="lk-meta-label"><?= t('Child cards: %d', $childrenTotal) ?></span>
                    </span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($shownCustomFields !== []): ?>
            <div class="lk-card-custom-fields" aria-label="<?= $lkA('Custom fields') ?>">
                <?php foreach ($shownCustomFields as $shownCustomField): ?>
                    <div class="lk-card-custom" data-custom-field="<?= $lkE($shownCustomField['key']) ?>" title="<?= $lkE($shownCustomField['label'] . ': ' . $shownCustomField['display']) ?>">
                        <span class="lk-card-custom-label"><?= $lkE($shownCustomField['label']) ?></span>
                        <span class="lk-card-custom-value"><?= $lkE($shownCustomField['display']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($lkCanWrite): ?>
            <button type="button" class="lk-card-progress is-editable" data-action="edit-progress" data-task-id="<?= $taskId ?>" data-task-title="<?= $lkE($title) ?>" data-task-kind="<?= $kind ?>" data-progress="<?= $lkProgress ?>" data-progress-custom="<?= $lkProgressCustom ? '1' : '0' ?>" data-task-time-spent="<?= $lkE($lkTimeSpentValue) ?>" aria-label="<?= $lkE($lkProgressTitle) ?>" title="<?= $lkA('Edit progress (current: %d%%)', $lkProgress) ?>">
                <span class="lk-card-progress-head"><span class="lk-card-progress-label"><?= t('Progress') ?></span><span class="lk-card-progress-value"><?= $lkProgress ?>%</span></span>
                <span class="lk-card-progress-track" aria-hidden="true"><span class="lk-card-progress-fill" style="width: <?= $lkProgress ?>%"></span></span>
            </button>
        <?php else: ?>
            <div class="lk-card-progress" data-progress="<?= $lkProgress ?>" data-progress-custom="<?= $lkProgressCustom ? '1' : '0' ?>" role="group" aria-label="<?= $lkA('Progress: %d%%', $lkProgress) ?>">
                <span class="lk-card-progress-head"><span class="lk-card-progress-label"><?= t('Progress') ?></span><span class="lk-card-progress-value"><?= $lkProgress ?>%</span></span>
                <span class="lk-card-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $lkProgress ?>" aria-label="<?= $lkA('Progress for "%s": %d%%', $title, $lkProgress) ?>"><span class="lk-card-progress-fill" style="width: <?= $lkProgress ?>%"></span></span>
            </div>
        <?php endif; ?>
        <div class="lk-card-actions">
            <?php if ($kind === 'parent' && $lkCanWrite): ?>
                <button type="button" class="lk-card-action lk-card-action--accent" data-action="new-child" data-parent-id="<?= $taskId ?>" data-parent-title="<?= $lkE($title) ?>" aria-label="<?= $lkA('Add a child card to parent card "%s"', $title) ?>" title="<?= $lkA('Add a child card to parent card "%s"', $title) ?>">
                    <i class="fa fa-plus" aria-hidden="true"></i><span><?= t('Child card') ?></span>
                </button>
            <?php elseif ($kind === 'child' && $lkCanWrite): ?>
                <button type="button" class="lk-card-action" data-action="unlink-child" data-task-id="<?= $taskId ?>" data-task-title="<?= $lkE($title) ?>" data-parent-id="<?= $parentId ?>" data-parent-title="<?= $lkE($parentTitle) ?>" aria-label="<?= $lkA('Unlink child card "%s" from its parent card', $title) ?>" title="<?= $lkA('Unlink child card "%s" from its parent card', $title) ?>">
                    <i class="fa fa-chain-broken" aria-hidden="true"></i><span><?= t('Unlink') ?></span>
                </button>
            <?php endif; ?>
            <?php if ($lkCanWrite): ?>
                <button type="button" class="lk-card-action lk-card-action--comment" data-action="add-comment" data-task-id="<?= $taskId ?>" data-task-title="<?= $lkE($title) ?>" data-task-kind="<?= $kind ?>" data-comment-count="<?= $lkNbComments ?>" aria-label="<?= $lkE($lkCommentTitle) ?>" title="<?= $lkA('Add comment (current: %d)', $lkNbComments) ?>">
                    <i class="fa fa-comment-o" aria-hidden="true"></i><span class="lk-card-comment-count"><?= $lkNbComments ?></span>
                </button>
            <?php else: ?>
                <span class="lk-card-comment is-static" data-comment-count="<?= $lkNbComments ?>" title="<?= $lkA('Comments: %d', $lkNbComments) ?>">
                    <i class="fa fa-comment-o" aria-hidden="true"></i><span class="lk-card-comment-count"><?= $lkNbComments ?></span><span class="lk-sr-only"> <?= t('comments') ?></span>
                </span>
            <?php endif; ?>
            <?php if ($hasMoveButtons): ?>
                <span class="lk-move-group" role="group" aria-label="<?= $lkA('Move %s to an adjacent column', $kindLabel) ?>">
                    <button type="button" class="lk-card-action lk-card-action--icon" data-action="move-card" data-task-id="<?= $taskId ?>" data-task-kind="<?= $kind ?>" data-task-title="<?= $lkE($title) ?>" data-target-column-id="<?= $prevColumn !== null ? (int) ($prevColumn['id'] ?? 0) : '' ?>" data-target-column-title="<?= $lkE($prevTitle) ?>"<?= $prevColumn === null ? ' disabled' : '' ?> aria-label="<?= $lkE($leftLabel) ?>" title="<?= $lkE($leftLabel) ?>">
                        <i class="fa fa-arrow-left" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="lk-card-action lk-card-action--icon" data-action="move-card" data-task-id="<?= $taskId ?>" data-task-kind="<?= $kind ?>" data-task-title="<?= $lkE($title) ?>" data-target-column-id="<?= $nextColumn !== null ? (int) ($nextColumn['id'] ?? 0) : '' ?>" data-target-column-title="<?= $lkE($nextTitle) ?>"<?= $nextColumn === null ? ' disabled' : '' ?> aria-label="<?= $lkE($rightLabel) ?>" title="<?= $lkE($rightLabel) ?>">
                        <i class="fa fa-arrow-right" aria-hidden="true"></i>
                    </button>
                </span>
            <?php endif; ?>
            <?php if ($lkCanWrite): ?>
                <button type="button" class="lk-card-action lk-card-action--edit" data-action="edit-card" data-task-id="<?= $taskId ?>" data-task-title="<?= $lkE($title) ?>" aria-label="<?= $lkA('Edit card "%s"', $title) ?>" title="<?= $lkA('Edit card "%s"', $title) ?>">
                    <i class="fa fa-pencil" aria-hidden="true"></i><span><?= t('Edit') ?></span>
                </button>
            <?php endif; ?>
            <a class="lk-card-action lk-card-action--link" href="<?= $taskUrl ?>" draggable="false" aria-label="<?= $lkA('View details for %s #%d', $kindLabel, $taskId) ?>" title="<?= $lkA('View details for %s #%d', $kindLabel, $taskId) ?>">
                <span><?= t('Details') ?></span><i class="fa fa-angle-right" aria-hidden="true"></i>
            </a>
        </div>
    </article>
<?php
    }
}
