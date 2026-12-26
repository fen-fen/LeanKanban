<?php
/**
 * LeanKanban — board partial (compact toolbar + lane rail + matrix columns + card units).
 *
 * Rendered both inside show.php and by LeanKanbanController::board() for
 * in-place refresh. JS replaces #lk-board-region with this markup.
 *
 * Contract selectors (docs/architecture.md §8.3) are emitted verbatim:
 *   .lk-lane[data-swimlane-id], .lk-lane-title,
 *   .lk-col[data-column-id][data-swimlane-id], .lk-col-title,
 *   .lk-lane .lk-add-parent, .lk-unit[data-parent-id][data-parent-in-column],
 *   .lk-parent-ref[data-parent-ref], .lk-child-slot,
 *   .lk-card[data-task-id][data-card-kind="parent|child"], .lk-card-title.
 *
 * Geometry: .lk-col-body has no horizontal padding or border, so a 100%-wide
 * parent card and .lk-parent-ref are exactly as wide as the column content box,
 * and .lk-child-slot > .lk-card is 86% of that width, right aligned.
 */
$lkCanWrite = !empty($can_write);
$lkCanDelete = !empty($can_delete);
$lkProjectId = (int) ($project['id'] ?? 0);
$lkBoard = is_array($board ?? null) ? $board : [];
$lkLanes = is_array($lkBoard['lanes'] ?? null) ? $lkBoard['lanes'] : [];
$lkColumns = is_array($columns ?? null) && $columns !== []
    ? $columns
    : (is_array($lkBoard['columns'] ?? null) ? $lkBoard['columns'] : []);
$lkSummary = is_array($lkBoard['summary'] ?? null) ? $lkBoard['summary'] : [];
$lkColors = is_array($colors ?? null) ? $colors : [];
$lkUrls = is_array($urls ?? null) ? $urls : [];
$lkProjectTags = is_array($project_tags ?? null) ? array_values($project_tags) : [];
$lkProjectTagsJson = json_encode($lkProjectTags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
if ($lkProjectTagsJson === false) {
    $lkProjectTagsJson = '[]';
}
$lkMetaFields = is_array($meta_fields ?? null)
    ? array_values($meta_fields)
    : (is_array($lkBoard['meta_fields'] ?? null) ? array_values($lkBoard['meta_fields']) : []);

$lkE = function ($value): string {
    return $this->text->e((string) $value);
};
$lkA = static function (string $message, ...$args) use ($lkE): string {
    return $lkE(e($message, ...$args));
};
$lkNum = static function ($value): int {
    return max(0, (int) $value);
};

$lkColumnCount = count($lkColumns);
$lkColumnIndex = [];
foreach ($lkColumns as $lkI => $lkColumn) {
    $lkColumnIndex[(int) ($lkColumn['id'] ?? 0)] = (int) $lkI;
}
$lkLastColumnId = $lkColumnCount > 0 ? (int) ($lkColumns[$lkColumnCount - 1]['id'] ?? 0) : 0;
// "Done" columns are every column sharing the highest position (same rule as
// LeanKanbanModel::getDoneColumnIds()) — used for card archive eligibility.
$lkDoneColumnIds = [];
$lkLastColumnPosition = null;
foreach ($lkColumns as $lkDoneProbe) {
    $lkDonePos = (int) ($lkDoneProbe['position'] ?? 0);
    if ($lkLastColumnPosition === null || $lkDonePos > $lkLastColumnPosition) {
        $lkLastColumnPosition = $lkDonePos;
    }
}
if ($lkLastColumnPosition !== null) {
    foreach ($lkColumns as $lkDoneProbe) {
        if ((int) ($lkDoneProbe['position'] ?? 0) === $lkLastColumnPosition) {
            $lkDoneColumnIds[(int) ($lkDoneProbe['id'] ?? 0)] = true;
        }
    }
}

// The visual summary block is gone (v1.2.0); keep the payload for tests/debug
// on .lk-board[data-summary] and reuse the lane count in the matrix corner.
$lkSummaryData = [
    'lanes' => $lkNum($lkSummary['lanes'] ?? count($lkLanes)),
    'parents' => $lkNum($lkSummary['parents'] ?? 0),
    'children' => $lkNum($lkSummary['children'] ?? 0),
    'cards' => $lkNum($lkSummary['cards'] ?? 0),
    'done' => $lkNum($lkSummary['done'] ?? 0),
    'percent' => max(0, min(100, (int) ($lkSummary['percent'] ?? 0))),
];
$lkSummaryLanes = $lkSummaryData['lanes'];
$lkSummaryJson = json_encode($lkSummaryData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
if ($lkSummaryJson === false) {
    $lkSummaryJson = '{}';
}
$lkArchiveCount = $lkNum($lkBoard['archive_count'] ?? 0);
$lkCardArchiveCount = $lkNum($lkBoard['card_archive_count'] ?? 0);
$lkUrl = static function (string $key) use ($lkUrls): string {
    return html_entity_decode((string) ($lkUrls[$key] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
};
$lkArchiveUrl = $lkUrl('archive');
if ($lkArchiveUrl === '') {
    $lkArchiveUrl = (string) $this->url->to('LeanKanbanController', 'archive', ['project_id' => $lkProjectId, 'plugin' => 'LeanKanban']);
}

$lkTaskUrl = function ($taskId): string {
    return $this->url->href('TaskViewController', 'show', ['task_id' => (int) $taskId]);
};

$lkExcerpt = static function ($value, int $limit = 140): string {
    $text = (string) $value;
    if (trim($text) === '') {
        return '';
    }
    $text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/[`*_~>#]+/u', ' ', $text) ?? $text;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') > $limit) {
            return rtrim(mb_substr($text, 0, $limit, 'UTF-8'), " \t\n\r\0\x0B,.;:，。；：、") . '…';
        }
    } elseif (strlen($text) > $limit) {
        return rtrim(substr($text, 0, $limit), " \t\n\r\0\x0B,.;:") . '…';
    }
    return $text;
};

$lkInitial = static function (string $name): string {
    $name = trim($name);
    if ($name === '') {
        return '·';
    }
    if (function_exists('mb_substr')) {
        return mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    }
    return strtoupper(substr($name, 0, 1));
};

$lkCardDateLabel = function (int $timestamp): string {
    if ($timestamp <= 0) {
        return '';
    }

    // Same convention as Kanboard's native task footer: midnight means a
    // date-only value; any other time is shown with the configured time format.
    return date('Hi', $timestamp) === '0000'
        ? (string) $this->dt->date($timestamp)
        : (string) $this->dt->datetime($timestamp);
};

$lkCardDateInput = static function (int $timestamp): string {
    return $timestamp > 0 ? date('Y-m-d\TH:i', $timestamp) : '';
};

/**
 * Human-readable value for one MetaMagik custom field, used on the card.
 * Returns the stored value when it is unknown/unmapped (never drops data).
 */
$lkFormatMetaValue = function (array $field, string $value): string {
    $type = (string) ($field['data_type'] ?? 'text');

    if ($type === 'date') {
        $timestamp = ctype_digit($value) ? (int) $value : strtotime($value);
        return $timestamp !== false && $timestamp > 0 ? (string) $this->dt->date($timestamp) : $value;
    }

    if ($type === 'number') {
        return (string) ($field['options'] ?? '').$value;
    }

    if ($type === 'check') {
        $selected = [];
        foreach (explode(',', $value) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $selected[$item] = true;
            }
        }
        $labels = [];
        foreach ((array) ($field['choices'] ?? []) as $choice) {
            $choiceValue = (string) ($choice['value'] ?? '');
            if ($choiceValue !== '' && isset($selected[$choiceValue])) {
                $labels[] = (string) ($choice['label'] ?? $choiceValue);
                unset($selected[$choiceValue]);
            }
        }
        foreach (array_keys($selected) as $rest) {
            $labels[] = (string) $rest;
        }
        return implode(', ', $labels);
    }

    if (in_array($type, ['list', 'radio', 'users', 'table', 'columneqcriteria'], true)) {
        foreach ((array) ($field['choices'] ?? []) as $choice) {
            if ((string) ($choice['value'] ?? '') === $value) {
                return (string) ($choice['label'] ?? $value);
            }
        }
    }

    return $value;
};

/**
 * Value stored in data-custom-fields for the edit dialog's native inputs.
 * MetaMagik dates are saved as Y-m-d strings (HTML date inputs need this).
 */
$lkMetaInputValue = function (array $field, string $value): string {
    if ((string) ($field['data_type'] ?? 'text') !== 'date' || $value === '') {
        return $value;
    }

    $timestamp = ctype_digit($value) ? (int) $value : strtotime($value);
    return $timestamp !== false && $timestamp > 0 ? date('Y-m-d', $timestamp) : '';
};

/**
 * Render one card. Kind is "parent" or "child"; parentId is the owning parent
 * task id (for a parent card this is its own id).
 */
$lkRenderCard = function (array $task, string $kind, int $parentId, string $parentTitle, int $childrenTotal = 0) use (
    $lkE,
    $lkA,
    $lkExcerpt,
    $lkInitial,
    $lkNum,
    $lkCanWrite,
    $lkColumns,
    $lkColumnIndex,
    $lkColumnCount,
    $lkLastColumnId,
    $lkDoneColumnIds,
    $lkColors,
    $lkTaskUrl,
    $lkMetaFields,
    $lkCardDateLabel,
    $lkCardDateInput,
    $lkFormatMetaValue,
    $lkMetaInputValue
): string {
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

    ob_start();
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
            <button type="button" class="lk-card-progress is-editable" data-action="edit-progress" data-task-id="<?= $taskId ?>" data-task-title="<?= $lkE($title) ?>" data-task-kind="<?= $kind ?>" data-progress="<?= $lkProgress ?>" data-progress-custom="<?= $lkProgressCustom ? '1' : '0' ?>" aria-label="<?= $lkE($lkProgressTitle) ?>" title="<?= $lkA('Edit progress (current: %d%%)', $lkProgress) ?>">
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
    return (string) ob_get_clean();
};
?>
<div class="lk-board"
     data-summary="<?= $lkE($lkSummaryJson) ?>"
     data-archive-count="<?= $lkArchiveCount ?>"
     data-card-archive-count="<?= $lkCardArchiveCount ?>"
     data-project-tags="<?= $lkE($lkProjectTagsJson) ?>">

    <div class="lk-toolbar">
        <div class="lk-toolbar-actions">
            <a class="lk-btn lk-btn--ghost lk-btn--sm lk-toolbar-archive" href="<?= $lkE($lkArchiveUrl) ?>" data-archive-count="<?= $lkArchiveCount ?>" data-card-archive-count="<?= $lkCardArchiveCount ?>" aria-label="<?= $lkA('Archive: %d archived big tasks', $lkArchiveCount) ?>" title="<?= $lkA('View archived big tasks and completed history') ?>">
                <i class="fa fa-archive" aria-hidden="true"></i><span><?= t('View archive') ?></span><span class="lk-toolbar-badge"><?= $lkArchiveCount ?></span>
                <?php if ($lkCardArchiveCount > 0): ?>
                    <span class="lk-toolbar-badge lk-toolbar-badge--cards" title="<?= $lkA('Archived cards: %d', $lkCardArchiveCount) ?>">+<?= $lkCardArchiveCount ?></span>
                <?php endif; ?>
            </a>
            <?php if ($lkCanWrite): ?>
                <button type="button" class="lk-btn lk-btn--primary lk-btn--sm" data-action="new-lane" aria-label="<?= $lkA('New big task') ?>" title="<?= $lkA('New big task') ?>">
                    <i class="fa fa-plus" aria-hidden="true"></i><span><?= t('New big task') ?></span>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (! $lkCanWrite): ?>
        <div class="lk-readonly" role="status">
            <span class="lk-readonly-icon" aria-hidden="true"><i class="fa fa-lock"></i></span>
            <p><strong><?= t('Read-only view') ?></strong><span><?= t('You can view all swimlanes and cards; creating, dragging, and editing require project member permissions.') ?></span></p>
        </div>
    <?php endif; ?>

    <?php if ($lkColumnCount === 0): ?>
        <div class="lk-board-scroller" tabindex="0" role="region" aria-label="<?= $lkA('Lean Kanban empty state') ?>">
            <div class="lk-empty">
                <span class="lk-empty-art" aria-hidden="true"><i class="fa fa-columns"></i></span>
                <p class="lk-empty-kicker"><?= t('Configure project columns') ?></p>
                <h2 class="lk-empty-title"><?= t('The board has no columns yet') ?></h2>
                <p class="lk-empty-text"><?= t('Add columns in the project settings first, then come back to break down tasks.') ?></p>
                <div class="lk-empty-actions">
                    <a class="lk-btn lk-btn--primary" href="<?= $this->url->href('ColumnController', 'index', ['project_id' => $lkProjectId]) ?>" aria-label="<?= $lkA('Go to project settings') ?>" title="<?= $lkA('Go to project settings') ?>">
                        <i class="fa fa-cog" aria-hidden="true"></i><span><?= t('Go to project settings') ?></span>
                    </a>
                </div>
            </div>
        </div>
    <?php elseif ($lkLanes === []): ?>
        <div class="lk-board-scroller" tabindex="0" role="region" aria-label="<?= $lkA('Lean Kanban empty state') ?>">
            <div class="lk-empty lk-empty--lanes">
                <span class="lk-empty-art" aria-hidden="true"><i class="fa fa-sitemap"></i></span>
                <p class="lk-empty-kicker"><?= t('Start breaking down work') ?></p>
                <h2 class="lk-empty-title"><?= t('No big tasks yet') ?></h2>
                <p class="lk-empty-text"><?= t('Create your first big task to split the work into horizontal swimlanes.') ?></p>
                <div class="lk-empty-actions">
                    <?php if ($lkCanWrite): ?>
                        <button type="button" class="lk-btn lk-btn--primary lk-btn--lg" data-action="new-lane" aria-label="<?= $lkA('New big task') ?>" title="<?= $lkA('New big task') ?>">
                            <i class="fa fa-plus" aria-hidden="true"></i><span><?= t('New big task') ?></span>
                        </button>
                    <?php else: ?>
                        <p class="lk-empty-readonly"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('This view is read-only. Contact a project member to create big tasks.') ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="lk-board-scroller" tabindex="0" role="region" aria-label="<?= $lkA('Lean Kanban matrix: big tasks on the left, stage columns on top, scroll horizontally') ?>">
            <div class="lk-board-inner" style="--lk-cols: <?= $lkColumnCount ?>;">
                <?php
                // Column totals across all big tasks, shown once in the matrix header.
                $lkColumnTotals = [];
                foreach ($lkColumns as $lkColumnForTotals) {
                    $lkColumnTotals[(int) ($lkColumnForTotals['id'] ?? 0)] = 0;
                }
                foreach ($lkLanes as $lkLaneForTotals) {
                    $lkLaneColsForTotals = is_array($lkLaneForTotals['columns'] ?? null) ? $lkLaneForTotals['columns'] : [];
                    foreach ($lkLaneColsForTotals as $lkLaneColForTotals) {
                        $lkCidForTotals = (int) ($lkLaneColForTotals['id'] ?? 0);
                        if (array_key_exists($lkCidForTotals, $lkColumnTotals)) {
                            $lkColumnTotals[$lkCidForTotals] += $lkNum($lkLaneColForTotals['card_count'] ?? 0);
                        }
                    }
                }
                ?>
                <div class="lk-board-head" role="row">
                    <div class="lk-corner" role="columnheader">
                        <span class="lk-corner-icon" aria-hidden="true"><i class="fa fa-sitemap"></i></span>
                        <span class="lk-corner-copy">
                            <span class="lk-corner-kicker"><?= t('Horizontal swimlanes') ?></span>
                            <span class="lk-corner-title"><?= t('Big task') ?></span>
                        </span>
                        <span class="lk-corner-count"><?= t('%d lanes', $lkSummaryLanes) ?></span>
                    </div>
                    <div class="lk-head-columns" role="row">
                        <?php foreach ($lkColumns as $lkColIndex => $lkColDef): ?>
                            <?php
                            $lkHeadColId = (int) ($lkColDef['id'] ?? 0);
                            $lkHeadColTitle = (string) ($lkColDef['title'] ?? '');
                            $lkHeadStage = $lkColIndex % 4;
                            $lkHeadOrdinal = str_pad((string) ($lkColIndex + 1), 2, '0', STR_PAD_LEFT);
                            ?>
                            <div class="lk-head-col" role="columnheader" data-column-id="<?= $lkHeadColId ?>" data-stage="<?= $lkHeadStage ?>">
                                <span class="lk-head-index" aria-hidden="true"><?= $lkHeadOrdinal ?></span>
                                <h3 class="lk-head-title" title="<?= $lkE($lkHeadColTitle) ?>"><?= $lkE($lkHeadColTitle) ?></h3>
                                <span class="lk-head-count" title="<?= $lkA('Total cards in this column across all big tasks') ?>"><strong><?= $lkColumnTotals[$lkHeadColId] ?? 0 ?></strong> <?= t('cards') ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="lk-lanes">
                <?php $lkLaneCount = count($lkLanes); ?>
                <?php foreach ($lkLanes as $lkLaneIndex => $lkLane): ?>
                    <?php
                    $lkLaneId = (int) ($lkLane['id'] ?? 0);
                    $lkLaneName = (string) ($lkLane['name'] ?? '');
                    $lkLaneDesc = (string) ($lkLane['description'] ?? '');
                    $lkAccent = (int) ($lkLane['accent'] ?? ($lkLaneIndex % 6));
                    $lkAccent = (($lkAccent % 6) + 6) % 6;
                    $lkStats = is_array($lkLane['stats'] ?? null) ? $lkLane['stats'] : [];
                    $lkStatParents = $lkNum($lkStats['parent_cards'] ?? 0);
                    $lkStatChildren = $lkNum($lkStats['child_cards'] ?? 0);
                    $lkStatTotal = $lkNum($lkStats['total_cards'] ?? 0);
                    $lkStatDone = $lkNum($lkStats['done_cards'] ?? 0);
                    $lkLanePercent = max(0, min(100, (int) ($lkStats['percent'] ?? 0)));
                    $lkLaneArchived = array_key_exists('closed_cards', $lkLane) ? $lkNum($lkLane['closed_cards']) : 0;
                    $lkLaneColumns = is_array($lkLane['columns'] ?? null) ? $lkLane['columns'] : [];
                    $lkLaneColumnsById = [];
                    foreach ($lkLaneColumns as $lkLaneColumn) {
                        if (is_array($lkLaneColumn)) {
                            $lkLaneColumnsById[(int) ($lkLaneColumn['id'] ?? 0)] = $lkLaneColumn;
                        }
                    }
                    $lkFirstColumnId = $lkColumnCount > 0 ? (int) ($lkColumns[0]['id'] ?? 0) : 0;
                    $lkFirstColumnTitle = $lkColumnCount > 0 ? (string) ($lkColumns[0]['title'] ?? '') : '';
                    $lkLaneKicker = e('Big task %s', str_pad((string) ($lkLaneIndex + 1), 2, '0', STR_PAD_LEFT));
                    $lkLaneDone = $lkStatTotal > 0 && $lkLanePercent >= 100;
                    ?>
                    <section class="lk-lane"
                             data-swimlane-id="<?= $lkLaneId ?>"
                             data-accent="<?= $lkAccent ?>"
                             data-lane-position="<?= (int) ($lkLane['position'] ?? ($lkLaneIndex + 1)) ?>"
                             data-lane-name="<?= $lkE($lkLaneName) ?>"
                             data-lane-description="<?= $lkE($lkLaneDesc) ?>"
                             aria-labelledby="lk-lane-title-<?= $lkLaneId ?>">
                        <header class="lk-lane-head lk-lane-rail" data-lane-index="<?= str_pad((string) ($lkLaneIndex + 1), 2, '0', STR_PAD_LEFT) ?>">
                            <div class="lk-lane-heading">
                                <div class="lk-lane-kicker">
                                    <?php if ($lkCanWrite): ?>
                                        <?php
                                        $lkLaneUpTarget = $lkLaneIndex; // 1-based position when moving up
                                        $lkLaneDownTarget = $lkLaneIndex + 2; // 1-based position when moving down
                                        $lkLaneUpLabel = $lkLaneIndex > 0
                                            ? e('Move big task "%s" up to position %d', $lkLaneName, $lkLaneUpTarget)
                                            : e('Big task "%s" is already first and cannot move up', $lkLaneName);
                                        $lkLaneDownLabel = $lkLaneIndex < $lkLaneCount - 1
                                            ? e('Move big task "%s" down to position %d', $lkLaneName, $lkLaneDownTarget)
                                            : e('Big task "%s" is already last and cannot move down', $lkLaneName);
                                        ?>
                                        <span class="lk-lane-reorder" role="group" aria-label="<?= $lkA('Reorder big task "%s"', $lkLaneName) ?>">
                                            <span class="lk-lane-grip" data-lane-grip title="<?= $lkA('Drag to reorder big task') ?>" aria-hidden="true"><i class="fa fa-bars" aria-hidden="true"></i></span>
                                            <button type="button" class="lk-lane-move" data-action="move-lane" data-swimlane-id="<?= $lkLaneId ?>" data-position="<?= $lkLaneIndex > 0 ? $lkLaneIndex : '' ?>" aria-label="<?= $lkE($lkLaneUpLabel) ?>" title="<?= $lkE($lkLaneUpLabel) ?>"<?= $lkLaneIndex > 0 ? '' : ' disabled' ?>>
                                                <i class="fa fa-arrow-up" aria-hidden="true"></i>
                                            </button>
                                            <button type="button" class="lk-lane-move" data-action="move-lane" data-swimlane-id="<?= $lkLaneId ?>" data-position="<?= $lkLaneIndex < $lkLaneCount - 1 ? $lkLaneDownTarget : '' ?>" aria-label="<?= $lkE($lkLaneDownLabel) ?>" title="<?= $lkE($lkLaneDownLabel) ?>"<?= $lkLaneIndex < $lkLaneCount - 1 ? '' : ' disabled' ?>>
                                                <i class="fa fa-arrow-down" aria-hidden="true"></i>
                                            </button>
                                        </span>
                                    <?php endif; ?>
                                    <span class="lk-lane-index"><span class="lk-lane-dot" aria-hidden="true"></span><?= $lkLaneKicker ?></span>
                                    <?php if ($lkStatTotal === 0 && $lkLaneArchived > 0): ?>
                                        <span class="lk-lane-flag lk-lane-flag--archived"><i class="fa fa-archive" aria-hidden="true"></i> <?= t('All cards archived') ?></span>
                                    <?php elseif ($lkStatTotal === 0): ?>
                                        <span class="lk-lane-flag"><?= t('Empty swimlane') ?></span>
                                    <?php elseif ($lkLaneDone): ?>
                                        <span class="lk-lane-flag lk-lane-flag--done"><i class="fa fa-check" aria-hidden="true"></i> <?= t('All delivered') ?></span>
                                    <?php endif; ?>
                                </div>
                                <h2 class="lk-lane-title" id="lk-lane-title-<?= $lkLaneId ?>"><?= $lkE($lkLaneName) ?></h2>
                                <?php if (trim($lkLaneDesc) !== ''): ?>
                                    <p class="lk-lane-desc"><?= $lkE($lkLaneDesc) ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="lk-lane-side">
                                <div class="lk-lane-actions">
                                    <?php if ($lkCanWrite): ?>
                                        <button type="button" class="lk-btn lk-btn--soft lk-btn--sm" data-action="new-parent" data-swimlane-id="<?= $lkLaneId ?>" data-column-id="<?= $lkFirstColumnId ?>" data-column-title="<?= $lkE($lkFirstColumnTitle) ?>" data-lane-name="<?= $lkE($lkLaneName) ?>" aria-label="<?= $lkA('New parent card in "%s"', $lkLaneName) ?>" title="<?= $lkA('New parent card in "%s"', $lkLaneName) ?>">
                                            <i class="fa fa-plus" aria-hidden="true"></i><span><?= t('New parent card') ?></span>
                                        </button>
                                        <button type="button" class="lk-icon-btn" data-action="edit-lane" data-swimlane-id="<?= $lkLaneId ?>" data-lane-name="<?= $lkE($lkLaneName) ?>" data-lane-description="<?= $lkE($lkLaneDesc) ?>" aria-label="<?= $lkA('Edit big task "%s"', $lkLaneName) ?>" title="<?= $lkA('Edit big task "%s"', $lkLaneName) ?>">
                                            <i class="fa fa-pencil" aria-hidden="true"></i>
                                        </button>
                                        <?php if ($lkCanDelete): ?>
                                            <?php
                                            $lkDeleteCards = array_key_exists('all_cards', $lkLane) ? $lkNum($lkLane['all_cards']) : $lkStatTotal;
                                            $lkDeleteClosed = array_key_exists('closed_cards', $lkLane) ? $lkNum($lkLane['closed_cards']) : 0;
                                            $lkDeleteLabel = $lkDeleteCards > 0
                                                ? e('Delete big task "%s" and all %d cards', $lkLaneName, $lkDeleteCards)
                                                : e('Delete big task "%s"', $lkLaneName);
                                            ?>
                                            <button type="button" class="lk-icon-btn lk-icon-btn--danger lk-lane-delete" data-action="delete-lane" data-swimlane-id="<?= $lkLaneId ?>" data-lane-name="<?= $lkE($lkLaneName) ?>" data-lane-cards="<?= $lkDeleteCards ?>" data-lane-closed="<?= $lkDeleteClosed ?>" aria-label="<?= $lkE($lkDeleteLabel) ?>" title="<?= $lkE($lkDeleteLabel) ?>">
                                                <i class="fa fa-trash-o" aria-hidden="true"></i>
                                            </button>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <button type="button" class="lk-icon-btn lk-lane-toggle" data-action="toggle-lane" data-swimlane-id="<?= $lkLaneId ?>" aria-expanded="true" aria-label="<?= $lkA('Collapse big task "%s"', $lkLaneName) ?>" title="<?= $lkA('Collapse big task "%s"', $lkLaneName) ?>">
                                        <i class="fa fa-chevron-down" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <div class="lk-lane-progress-wrap">
                                    <div class="lk-lane-progress-head">
                                        <span class="lk-lane-progress-label"><?= t('Done') ?></span>
                                        <span class="lk-lane-progress-value"><?= $lkLanePercent ?>%</span>
                                    </div>
                                    <div class="lk-lane-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $lkLanePercent ?>" aria-label="<?= $lkA('Completion for "%s"', $lkLaneName) ?>">
                                        <span style="width: <?= $lkLanePercent ?>%"></span>
                                    </div>
                                    <p class="lk-lane-stats">
                                        <span class="lk-stat"><?= t('Parent cards:') ?> <strong><?= $lkStatParents ?></strong></span>
                                        <span class="lk-stat-sep" aria-hidden="true">·</span>
                                        <span class="lk-stat"><?= t('Child cards:') ?> <strong><?= $lkStatChildren ?></strong></span>
                                        <span class="lk-stat-sep" aria-hidden="true">·</span>
                                        <span class="lk-stat"><?= t('Total:') ?> <strong><?= $lkStatTotal ?></strong> <?= t('cards') ?></span>
                                        <span class="lk-stat-sep" aria-hidden="true">·</span>
                                        <span class="lk-stat"><?= t('Delivered:') ?> <strong><?= $lkStatDone ?></strong></span>
                                        <?php if ($lkLaneArchived > 0): ?>
                                            <span class="lk-stat-sep" aria-hidden="true">·</span>
                                            <span class="lk-stat lk-stat--archived"><i class="fa fa-archive" aria-hidden="true"></i> <?= t('Archived') ?>: <strong><?= $lkLaneArchived ?></strong></span>
                                        <?php endif; ?>
                                    </p>
                                </div>
                                <?php if ($lkCanWrite): ?>
                                    <?php
                                    $lkLanePending = array_key_exists('pending_cards', $lkLane)
                                        ? $lkNum($lkLane['pending_cards'])
                                        : max(0, $lkStatTotal - $lkStatDone);
                                    $lkLaneArchiveEligible = array_key_exists('archive_eligible', $lkLane)
                                        ? ! empty($lkLane['archive_eligible'])
                                        : ($lkStatTotal > 0 && $lkLanePending === 0);
                                    $lkLaneArchiveReason = $lkLaneArchiveEligible
                                        ? t('The big task is fully complete and can be archived')
                                        : ($lkStatTotal === 0
                                            ? t('The empty swimlane has no tasks to archive. Delete the empty swimlane instead.')
                                            : e('There are still %d unfinished cards. Please move them all to the "Done" column before archiving.', $lkLanePending));
                                    ?>
                                    <div class="lk-lane-archive-wrap">
                                        <button type="button" class="lk-btn lk-btn--ghost lk-btn--sm lk-lane-archive" data-action="archive-lane" data-swimlane-id="<?= $lkLaneId ?>" data-lane-name="<?= $lkE($lkLaneName) ?>" data-lane-total="<?= $lkStatTotal ?>" data-lane-completed="<?= $lkStatDone ?>" data-lane-pending="<?= $lkLanePending ?>" data-lane-eligible="<?= $lkLaneArchiveEligible ? '1' : '0' ?>" aria-label="<?= $lkA('Complete and archive big task "%s": %s', $lkLaneName, $lkLaneArchiveReason) ?>" title="<?= $lkE($lkLaneArchiveReason) ?>"<?= $lkLaneArchiveEligible ? '' : ' disabled' ?>>
                                            <i class="fa fa-archive" aria-hidden="true"></i><span><?= t('Archive as complete') ?></span>
                                        </button>
                                        <?php if (! $lkLaneArchiveEligible): ?>
                                            <p class="lk-lane-archive-note"><?= $lkStatTotal === 0 ? t('Empty swimlanes can be deleted directly') : e('Unfinished: <strong>%d</strong> · All cards must be completed before archiving', $lkLanePending) ?></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </header>
                        <div class="lk-lane-body">
                            <?php if ($lkStatTotal === 0 && $lkLaneArchived > 0): ?>
                                <p class="lk-lane-onboarding lk-lane-onboarding--archived"><i class="fa fa-archive" aria-hidden="true"></i><span><?= t('All cards in this big task are archived. Restore them from Archive when needed.') ?></span></p>
                            <?php elseif ($lkStatTotal === 0): ?>
                                <p class="lk-lane-onboarding"><i class="fa fa-lightbulb-o" aria-hidden="true"></i><span><?= t('This swimlane has no parent cards yet. Click "＋ Add parent card" at the bottom of any column on the right to start breaking down work.') ?></span></p>
                            <?php endif; ?>
                            <div class="lk-lane-columns">
                                <?php foreach ($lkColumns as $lkColIndex => $lkColDef): ?>
                                    <?php
                                    $lkColId = (int) ($lkColDef['id'] ?? 0);
                                    $lkColTitle = (string) ($lkColDef['title'] ?? '');
                                    $lkColData = $lkLaneColumnsById[$lkColId] ?? null;
                                    $lkUnits = is_array($lkColData['units'] ?? null) ? $lkColData['units'] : [];
                                    if (is_array($lkColData) && array_key_exists('card_count', $lkColData)) {
                                        $lkColCards = $lkNum($lkColData['card_count']);
                                    } else {
                                        $lkColCards = 0;
                                        foreach ($lkUnits as $lkUnitForCount) {
                                            if (! is_array($lkUnitForCount)) {
                                                continue;
                                            }
                                            $lkColCards += count(is_array($lkUnitForCount['children'] ?? null) ? $lkUnitForCount['children'] : []);
                                            if (! empty($lkUnitForCount['parent_in_column']) && is_array($lkUnitForCount['parent'] ?? null)) {
                                                $lkColCards++;
                                            }
                                        }
                                    }
                                    $lkColOrdinal = str_pad((string) ($lkColIndex + 1), 2, '0', STR_PAD_LEFT);
                                    ?>
                                    <div class="lk-col"
                                         data-column-id="<?= $lkColId ?>"
                                         data-swimlane-id="<?= $lkLaneId ?>"
                                         data-column-title="<?= $lkE($lkColTitle) ?>"
                                         data-lane-name="<?= $lkE($lkLaneName) ?>"
                                         role="group"
                                         aria-label="<?= $lkA('Column: %s (%s)', $lkColTitle, $lkLaneName) ?>">
                                        <div class="lk-col-head">
                                            <span class="lk-col-index lk-sr-only" aria-hidden="true"><?= $lkColOrdinal ?></span>
                                            <span class="lk-col-title lk-sr-only" id="lk-col-title-<?= $lkLaneId ?>-<?= $lkColId ?>"><?= $lkE($lkColTitle) ?></span>
                                            <span class="lk-col-count" aria-label="<?= $lkA('Cards in this column: %d', $lkColCards) ?>" title="<?= $lkA('Cards in this column: %d', $lkColCards) ?>"><?= $lkColCards ?></span>
                                        </div>
                                        <div class="lk-col-body">
                                            <?php if ($lkUnits === []): ?>
                                                <div class="lk-col-empty">
                                                    <span class="lk-col-empty-icon" aria-hidden="true"><i class="fa fa-inbox"></i></span>
                                                    <p class="lk-col-empty-text"><?= t('No cards') ?></p>
                                                </div>
                                            <?php else: ?>
                                                <?php foreach ($lkUnits as $lkUnit): ?>
                                                    <?php
                                                    if (! is_array($lkUnit)) {
                                                        continue;
                                                    }
                                                    $lkParentId = (int) ($lkUnit['parent_id'] ?? 0);
                                                    $lkParent = is_array($lkUnit['parent'] ?? null) ? $lkUnit['parent'] : null;
                                                    $lkNested = ! empty($lkUnit['parent_in_column']) && $lkParent !== null;
                                                    $lkInactive = ! empty($lkUnit['parent_inactive']);
                                                    $lkMissing = ! empty($lkUnit['parent_missing']);
                                                    $lkParentTitle = (string) ($lkUnit['parent_title'] ?? '');
                                                    if ($lkParentTitle === '' && $lkParent !== null) {
                                                        $lkParentTitle = (string) ($lkParent['title'] ?? '');
                                                    }
                                                    if ($lkParentTitle === '') {
                                                        $lkParentTitle = $lkMissing ? t('Parent card removed') : t('(Untitled parent card)');
                                                    }
                                                    $lkParentColTitle = (string) ($lkUnit['parent_column_title'] ?? '');
                                                    $lkParentLaneId = (int) ($lkUnit['parent_lane_id'] ?? $lkLaneId);
                                                    $lkParentLaneName = (string) ($lkUnit['parent_lane_name'] ?? '');
                                                    $lkChildren = is_array($lkUnit['children'] ?? null) ? $lkUnit['children'] : [];
                                                    $lkChildrenTotal = $lkNum($lkUnit['children_total'] ?? count($lkChildren));
                                                    if ($lkChildrenTotal < count($lkChildren)) {
                                                        $lkChildrenTotal = count($lkChildren);
                                                    }
                                                    $lkUnitClass = 'lk-unit ' . ($lkNested ? 'lk-unit--nested' : 'lk-unit--proxy');
                                                    if ($lkInactive) {
                                                        $lkUnitClass .= ' lk-unit--archived';
                                                    }
                                                    $lkParentInColumnAttr = $lkNested ? '1' : '0';
                                                    ?>
                                                    <div class="<?= $lkUnitClass ?>"
                                                         data-parent-id="<?= $lkParentId ?>"
                                                         data-parent-in-column="<?= $lkParentInColumnAttr ?>"
                                                         data-parent-inactive="<?= $lkInactive ? '1' : '0' ?>"
                                                         data-parent-title="<?= $lkE($lkParentTitle) ?>">
                                                        <?php if ($lkNested): ?>
                                                            <?= $lkRenderCard($lkParent, 'parent', $lkParentId, $lkParentTitle, $lkChildrenTotal) ?>
                                                        <?php else: ?>
                                                            <?php
                                                            $lkCrossLaneParent = ! $lkInactive && ! $lkMissing
                                                                && $lkParentLaneName !== '' && $lkParentLaneId > 0 && $lkParentLaneId !== $lkLaneId;
                                                            if ($lkInactive) {
                                                                $lkRefLocation = t('Archived');
                                                            } elseif ($lkMissing) {
                                                                $lkRefLocation = t('Removed');
                                                            } elseif ($lkParentColTitle !== '') {
                                                                $lkRefLocation = e('In "%s"', ($lkCrossLaneParent ? $lkParentLaneName . ' / ' : '') . $lkParentColTitle);
                                                            } else {
                                                                $lkRefLocation = '';
                                                            }
                                                            $lkRefAria = $lkRefLocation !== ''
                                                                ? e('Parent card: %s; %s', $lkParentTitle, $lkRefLocation)
                                                                : e('Parent card: %s', $lkParentTitle);
                                                            $lkRefTitleAttr = ($lkInactive || $lkMissing) ? t('View parent card details') : t('Click to locate the parent card');
                                                            ?>
                                                            <div class="lk-parent-ref<?= $lkInactive ? ' is-archived' : '' ?><?= $lkMissing ? ' is-missing' : '' ?>"
                                                                 data-parent-ref="<?= $lkParentId ?>"
                                                                 data-parent-inactive="<?= $lkInactive ? '1' : '0' ?>"
                                                                 role="group"
                                                                 aria-label="<?= $lkE($lkRefAria) ?>">
                                                                <span class="lk-parent-ref-icon" aria-hidden="true"><i class="fa <?= $lkInactive ? 'fa-archive' : 'fa-link' ?>" aria-hidden="true"></i></span>
                                                                <div class="lk-parent-ref-main">
                                                                    <div class="lk-parent-ref-top">
                                                                        <span class="lk-parent-ref-id">#<?= $lkParentId ?></span>
                                                                        <?php if ($lkRefLocation !== ''): ?>
                                                                            <span class="lk-parent-ref-loc<?= $lkInactive ? ' lk-parent-ref-loc--archived' : '' ?><?= $lkCrossLaneParent ? ' lk-parent-ref-loc--lane' : '' ?>">
                                                                                <i class="fa <?= $lkInactive ? 'fa-archive' : ($lkMissing ? 'fa-chain-broken' : ($lkCrossLaneParent ? 'fa-sitemap' : 'fa-map-marker')) ?>" aria-hidden="true"></i>
                                                                                <?= $lkE($lkRefLocation) ?>
                                                                            </span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                    <?php if ($lkMissing || $lkParentId <= 0): ?>
                                                                        <span class="lk-parent-ref-title"><?= $lkE($lkParentTitle) ?></span>
                                                                    <?php else: ?>
                                                                        <a class="lk-parent-ref-title" href="<?= $lkTaskUrl($lkParentId) ?>" draggable="false" data-parent-ref-link="<?= $lkParentId ?>" title="<?= $lkE($lkRefTitleAttr) ?>" aria-label="<?= $lkE($lkRefAria) ?>"><?= $lkE($lkParentTitle) ?></a>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if ($lkChildren !== []): ?>
                                                            <div class="lk-child-slot">
                                                                <?php foreach ($lkChildren as $lkChild): ?>
                                                                    <?php if (is_array($lkChild)): ?>
                                                                        <?= $lkRenderCard($lkChild, 'child', $lkParentId, $lkParentTitle) ?>
                                                                    <?php endif; ?>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($lkCanWrite): ?>
                                            <div class="lk-col-foot">
                                                <button type="button" class="lk-add-parent"
                                                        data-action="new-parent"
                                                        data-swimlane-id="<?= $lkLaneId ?>"
                                                        data-column-id="<?= $lkColId ?>"
                                                        data-lane-name="<?= $lkE($lkLaneName) ?>"
                                                        data-column-title="<?= $lkE($lkColTitle) ?>"
                                                        aria-label="<?= $lkA('Add a parent card to "%s" in the "%s" column', $lkLaneName, $lkColTitle) ?>"
                                                        title="<?= $lkA('Add a parent card to "%s" in the "%s" column', $lkLaneName, $lkColTitle) ?>">
                                                    <i class="fa fa-plus" aria-hidden="true"></i><span><?= t('Add parent card') ?></span>
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </section>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php if ($lkCanWrite): ?>
            <p class="lk-board-tip">
                <i class="fa fa-lightbulb-o" aria-hidden="true"></i>
                <span><?= t('Parent cards and child cards move independently: when you drag a parent card, child cards stay in their column and show their parent via a full-width label; dragging a child card back into its parent column nests it again automatically.') ?></span>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
