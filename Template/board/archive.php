<?= $this->projectHeader->render($project, 'LeanKanbanController', 'archive', false, 'LeanKanban') ?>
<?php
/**
 * LeanKanban — 归档 / 历史完成页（v1.2.3）。
 *
 * 归档代表大任务已经全部完成：本页不再按阶段列展示，而是按「父卡片 → 子卡片」
 * 分组，直接呈现已完成的任务成果。每条大任务仍可恢复到看板。
 *
 * 根节点使用 .lk-archive（刻意不使用 #lk-app，避免看板 JS 启动）。
 * 视图变量：$project, $title, $archive（getArchiveData）, $can_write, $can_delete, $csrf_token, $urls。
 * 恢复操作使用普通 POST 表单（urls.restore_lane + hidden csrf_token + swimlane_id），
 * 不依赖 JavaScript。
 * 管理员另有「删除大任务」：确认后通过 deleteLane（AJAX + reusable CSRF）级联删除
 * 该大任务及其全部卡片；非管理员不渲染入口，服务端亦 403。
 */
$lkCanWrite = ! empty($can_write);
$lkCanDelete = ! empty($can_delete);
$lkProjectId = (int) ($project['id'] ?? 0);
$lkArchive = is_array($archive ?? null) ? $archive : [];
$lkLanes = is_array($lkArchive['lanes'] ?? null) ? $lkArchive['lanes'] : [];
$lkTotals = is_array($lkArchive['totals'] ?? null) ? $lkArchive['totals'] : [];
$lkUrls = is_array($urls ?? null) ? $urls : [];
$lkCsrf = (string) ($csrf_token ?? '');

$lkE = function ($value): string {
    return $this->text->e((string) $value);
};
$lkA = static function (string $message, ...$args) use ($lkE): string {
    return $lkE(e($message, ...$args));
};
$lkTip = function (array $lines): string {
    return $this->helper->getHelper('LeanKanbanHelper')->renderHelpTip($lines);
};
$lkI18nJson = $this->helper->getHelper('LeanKanbanHelper')->getClientMessagesJson();
$lkNum = static function ($value): int {
    return max(0, (int) $value);
};
$lkUrl = static function (string $key) use ($lkUrls): string {
    return html_entity_decode((string) ($lkUrls[$key] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
};
$lkShowUrl = $lkUrl('show');
if ($lkShowUrl === '') {
    $lkShowUrl = (string) $this->url->to('LeanKanbanController', 'show', ['project_id' => $lkProjectId, 'plugin' => 'LeanKanban']);
}
$lkRestoreUrl = $lkUrl('restore_lane');
if ($lkRestoreUrl === '') {
    $lkRestoreUrl = (string) $this->url->to('LeanKanbanController', 'restoreLane', ['project_id' => $lkProjectId, 'plugin' => 'LeanKanban']);
}
$lkCardArchive = is_array($card_archive ?? null) ? $card_archive : [];
$lkArchivedCardLanes = is_array($lkCardArchive['lanes'] ?? null) ? $lkCardArchive['lanes'] : [];
$lkArchivedCardTotals = is_array($lkCardArchive['totals'] ?? null) ? $lkCardArchive['totals'] : [];
$lkArchivedCardTotal = $lkNum($lkArchivedCardTotals['cards'] ?? 0);
$lkArchivedCardParents = $lkNum($lkArchivedCardTotals['parents'] ?? 0);
$lkArchivedCardChildren = $lkNum($lkArchivedCardTotals['children'] ?? 0);
if ($lkArchivedCardTotal === 0 && $lkArchivedCardLanes !== []) {
    foreach ($lkArchivedCardLanes as $lkArchivedCardLaneProbe) {
        if (is_array($lkArchivedCardLaneProbe)) {
            $lkArchivedCardTotal += count(is_array($lkArchivedCardLaneProbe['cards'] ?? null) ? $lkArchivedCardLaneProbe['cards'] : []);
        }
    }
}
$lkRestoreCardUrl = $lkUrl('restore_card');
if ($lkRestoreCardUrl === '') {
    $lkRestoreCardUrl = (string) $this->url->to('LeanKanbanController', 'restoreCard', ['project_id' => $lkProjectId, 'plugin' => 'LeanKanban']);
}
$lkTaskUrl = function ($taskId): string {
    return $this->url->href('TaskViewController', 'show', ['task_id' => (int) $taskId]);
};
$lkExcerpt = static function ($value, int $limit = 150): string {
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
    if (function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($text, 'UTF-8') > $limit) {
        return rtrim(mb_substr($text, 0, $limit, 'UTF-8'), " \t\n\r\0\x0B,.;:，。；：、") . '…';
    }
    return $text;
};
$lkHours = static function ($value): string {
    $hours = (float) $value;
    if ($hours <= 0) {
        return '';
    }
    return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.') . 'h';
};
$lkCardIsComplete = static function (array $card): bool {
    if (array_key_exists('is_complete', $card)) {
        return ! empty($card['is_complete']);
    }
    if (array_key_exists('is_done', $card)) {
        return ! empty($card['is_done']);
    }
    return true;
};
$lkCardIsActive = static function (array $card): bool {
    return array_key_exists('is_active', $card) ? ! empty($card['is_active']) : true;
};

// Totals fallback (keeps the page sane even if a caller omits totals).
$lkCalcCards = 0;
$lkCalcPending = 0;
$lkCalcParents = 0;
$lkCalcChildren = 0;
$lkCalcClosed = 0;
foreach ($lkLanes as $lkLaneCalc) {
    $lkCalcStats = is_array($lkLaneCalc['stats'] ?? null) ? $lkLaneCalc['stats'] : [];
    $lkCalcCards += $lkNum($lkCalcStats['total_cards'] ?? 0);
    $lkCalcPending += array_key_exists('pending_cards', $lkCalcStats)
        ? $lkNum($lkCalcStats['pending_cards'])
        : max(0, $lkNum($lkCalcStats['total_cards'] ?? 0) - $lkNum($lkCalcStats['done_cards'] ?? 0) - $lkNum($lkCalcStats['closed_cards'] ?? 0));
    $lkCalcParents += $lkNum($lkCalcStats['parent_cards'] ?? 0);
    $lkCalcChildren += $lkNum($lkCalcStats['child_cards'] ?? 0);
    $lkCalcClosed += $lkNum($lkCalcStats['closed_cards'] ?? 0);
}
$lkTotalLanes = $lkNum($lkTotals['lanes'] ?? count($lkLanes));
$lkTotalCards = array_key_exists('cards', $lkTotals) ? $lkNum($lkTotals['cards']) : $lkCalcCards;
$lkTotalPending = array_key_exists('pending', $lkTotals) ? $lkNum($lkTotals['pending']) : $lkCalcPending;
$lkTotalComplete = max(0, $lkTotalCards - $lkTotalPending);
$lkTotalParents = array_key_exists('parents', $lkTotals) ? $lkNum($lkTotals['parents']) : $lkCalcParents;
$lkTotalChildren = array_key_exists('children', $lkTotals) ? $lkNum($lkTotals['children']) : $lkCalcChildren;
if ($lkTotalParents === 0 && $lkTotalChildren === 0 && $lkCalcParents + $lkCalcChildren > 0) {
    $lkTotalParents = $lkCalcParents;
    $lkTotalChildren = $lkCalcChildren;
}
$lkAnyIncomplete = $lkTotalPending > 0;

$lkSortCards = static function (array $a, array $b): int {
    $position = ((int) ($a['position'] ?? 0)) <=> ((int) ($b['position'] ?? 0));
    if ($position !== 0) {
        return $position;
    }
    return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
};

/**
 * Render one archived task as a compact completed card. No stage / kind /
 * progress chrome: an archived big task is all complete; the lane header
 * carries the "已全部完成" state.
 */
$lkRenderCard = function (array $lkCard, string $lkRole) use ($lkE, $lkA, $lkExcerpt, $lkTaskUrl, $lkHours, $lkCardIsComplete, $lkCardIsActive): string {
    $lkCardId = (int) ($lkCard['id'] ?? 0);
    $lkCardTitle = trim((string) ($lkCard['title'] ?? ''));
    if ($lkCardTitle === '') {
        $lkCardTitle = t('(Untitled task)');
    }
    $lkRole = $lkRole === 'child' ? 'child' : 'parent';
    $lkRoleLabel = $lkRole === 'child' ? t('Child card') : t('Parent card');
    $lkActive = $lkCardIsActive($lkCard);
    $lkComplete = $lkCardIsComplete($lkCard);
    $lkDesc = $lkExcerpt($lkCard['description'] ?? '', 180);
    $lkParentId = (int) ($lkCard['parent_id'] ?? 0);
    $lkParentTitle = trim((string) ($lkCard['parent_title'] ?? ''));
    $lkComments = max(0, (int) ($lkCard['nb_comments'] ?? 0));
    $lkAssignee = trim((string) ($lkCard['assignee_name'] ?? ''));
    $lkSpent = $lkHours($lkCard['time_spent'] ?? 0);
    $lkEstimated = $lkHours($lkCard['time_estimated'] ?? 0);
    $lkCompletedAt = (int) ($lkCard['date_completed'] ?? 0);
    $lkCompletedLabel = (! $lkActive && $lkCompletedAt > 0) ? (string) $this->dt->datetime($lkCompletedAt) : '';
    $lkParagraphTag = $lkRole === 'child' ? 'h5' : 'h4';
    $lkHasMeta = $lkAssignee !== '' || $lkComments > 0 || $lkSpent !== '' || $lkEstimated !== '' || $lkCompletedLabel !== '' || ($lkRole === 'child' && $lkParentId > 0);
    $lkCardClass = 'lk-archive-card lk-archive-card--' . $lkRole;
    if (! $lkComplete) {
        $lkCardClass .= ' is-pending';
    } elseif (! $lkActive) {
        $lkCardClass .= ' is-closed';
    }

    ob_start();
    ?>
    <article class="<?= $lkE($lkCardClass) ?>"
             data-task-id="<?= $lkCardId ?>"
             data-card-kind="<?= $lkRole ?>"
             data-complete="<?= $lkComplete ? '1' : '0' ?>"
             data-active="<?= $lkActive ? '1' : '0' ?>"
             data-progress="<?= max(0, min(100, (int) ($lkCard['progress'] ?? 0))) ?>"
             data-comment-count="<?= $lkComments ?>"
             <?php if ($lkRole === 'child' && $lkParentId > 0): ?>data-parent-id="<?= $lkParentId ?>"<?php endif; ?>
             aria-label="<?= $lkA('%s #%d: %s', $lkRoleLabel, $lkCardId, $lkCardTitle) ?><?= $lkComplete ? t('(Completed)') : '' ?>">
        <span class="lk-archive-card-rail" aria-hidden="true"></span>
        <div class="lk-archive-card-top">
            <span class="lk-archive-card-id">#<?= $lkCardId ?></span>
            <?php if (! $lkComplete): ?>
                <span class="lk-archive-status lk-archive-status--pending"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> <?= t('Unfinished') ?></span>
            <?php endif; ?>
        </div>
        <<?= $lkParagraphTag ?> class="lk-archive-card-title">
            <a href="<?= $lkE($lkTaskUrl($lkCardId)) ?>" title="<?= $lkA('View %s #%d: %s', $lkRoleLabel, $lkCardId, $lkCardTitle) ?>"><?= $lkE($lkCardTitle) ?></a>
        </<?= $lkParagraphTag ?>>
        <?php if ($lkDesc !== ''): ?>
            <p class="lk-archive-card-desc"><?= $lkE($lkDesc) ?></p>
        <?php endif; ?>
        <?php if ($lkHasMeta): ?>
            <div class="lk-archive-card-meta">
                <?php if ($lkRole === 'child' && $lkParentId > 0): ?>
                    <a class="lk-archive-meta-chip lk-archive-parent-link" href="<?= $lkE($lkTaskUrl($lkParentId)) ?>" title="<?= $lkA('View parent card #%d: %s', $lkParentId, $lkParentTitle) ?>">
                        <i class="fa fa-level-up" aria-hidden="true"></i><?= t('Parent card') ?> #<?= $lkParentId ?><?= $lkParentTitle !== '' ? ' · ' . $lkE($lkParentTitle) : '' ?>
                    </a>
                <?php endif; ?>
                <?php if ($lkAssignee !== ''): ?>
                    <span class="lk-archive-meta-chip lk-archive-meta-chip--owner" title="<?= $lkA('Assignee: %s', $lkAssignee) ?>">
                        <span class="lk-archive-avatar" aria-hidden="true"><?= $lkE(function_exists('mb_substr') ? mb_strtoupper(mb_substr($lkAssignee, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr($lkAssignee, 0, 1))) ?></span><?= $lkE($lkAssignee) ?>
                    </span>
                <?php endif; ?>
                <?php if ($lkComments > 0): ?>
                    <span class="lk-archive-meta-chip" title="<?= $lkA('Comments: %d', $lkComments) ?>"><i class="fa fa-comment-o" aria-hidden="true"></i><?= t('Comments %d', $lkComments) ?></span>
                <?php endif; ?>
                <?php if ($lkSpent !== '' || $lkEstimated !== ''): ?>
                    <span class="lk-archive-meta-chip" title="<?= $lkEstimated !== '' ? $lkA('Time spent: %s, estimated: %s', $lkSpent !== '' ? $lkSpent : '0h', $lkEstimated) : $lkA('Time spent: %s', $lkSpent !== '' ? $lkSpent : '0h') ?>">
                        <i class="fa fa-clock-o" aria-hidden="true"></i><?= $lkSpent !== '' ? $lkE($lkSpent) : '0h' ?><?= $lkEstimated !== '' ? ' / ' . $lkE($lkEstimated) : '' ?>
                    </span>
                <?php endif; ?>
                <?php if ($lkCompletedLabel !== ''): ?>
                    <span class="lk-archive-meta-chip"><i class="fa fa-calendar-o" aria-hidden="true"></i><?= t('Completed on %s', $lkCompletedLabel) ?></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </article>
    <?php
    return (string) ob_get_clean();
};
?>
<div class="lk-archive"
     data-project-id="<?= $lkProjectId ?>"
     data-can-write="<?= $lkCanWrite ? '1' : '0' ?>"
     data-can-delete="<?= $lkCanDelete ? '1' : '0' ?>"
     data-delete-lane-url="<?= $lkE($lkUrl('delete_lane')) ?>"
     data-archive-lanes="<?= count($lkLanes) ?>"
     data-archive-cards="<?= $lkArchivedCardTotal ?>"
     data-lk-i18n="<?= $lkE($lkI18nJson) ?>">

    <header class="lk-archive-head">
        <div class="lk-archive-head-copy">
            <p class="lk-archive-kicker"><span class="lk-archive-kicker-mark" aria-hidden="true"></span><?= t('History & archive') ?></p>
            <div class="lk-title-row">
                <h1 class="lk-archive-title"><?= t('Archived big tasks') ?></h1>
                <?= $lkTip([
                    t('Archiving means the big task is fully complete. This page shows completed deliverables grouped by parent card → child card instead of stage columns. Each big task can be collapsed or expanded; parent-child links, comments, and ownership stay intact, and project members can restore it to the board at any time.'),
                    t('Restoring moves the big task to the end of the board. Cards and links stay the same.'),
                ]) ?>
            </div>
        </div>
        <div class="lk-archive-head-actions">
            <?php if ($lkLanes !== []): ?>
                <button type="button" class="lk-btn lk-btn--ghost lk-archive-collapse-all" data-archive-toggle-all aria-label="<?= $lkA('Collapse all archived big tasks') ?>" title="<?= $lkA('Collapse all archived big tasks') ?>" hidden>
                    <i class="fa fa-compress" aria-hidden="true"></i><span data-archive-toggle-all-label><?= t('Collapse all') ?></span>
                </button>
            <?php endif; ?>
            <a class="lk-btn lk-btn--ghost" href="<?= $lkE($lkShowUrl) ?>" aria-label="<?= $lkA('Back to Lean Kanban') ?>" title="<?= $lkA('Back to Lean Kanban') ?>">
                <i class="fa fa-arrow-left" aria-hidden="true"></i><span><?= t('Back to board') ?></span>
            </a>
        </div>
    </header>

    <div class="lk-archive-summary" aria-label="<?= $lkA('Archive overview') ?>">
        <div class="lk-archive-summary-item">
            <span class="lk-archive-summary-label"><?= t('Archived big tasks total') ?></span>
            <strong class="lk-archive-summary-value"><?= $lkTotalLanes ?></strong>
        </div>
        <div class="lk-archive-summary-item">
            <span class="lk-archive-summary-label"><?= t('Completed cards') ?></span>
            <strong class="lk-archive-summary-value"><?= $lkTotalComplete ?></strong>
        </div>
        <div class="lk-archive-summary-item">
            <span class="lk-archive-summary-label"><?= t('Parent cards') ?></span>
            <strong class="lk-archive-summary-value"><?= $lkTotalParents ?></strong>
        </div>
        <div class="lk-archive-summary-item">
            <span class="lk-archive-summary-label"><?= t('Child cards') ?></span>
            <strong class="lk-archive-summary-value"><?= $lkTotalChildren ?></strong>
        </div>
        <?php if ($lkTotalLanes > 0): ?>
            <?php if ($lkAnyIncomplete): ?>
                <p class="lk-archive-summary-note lk-archive-summary-note--warn"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i><?= t('Where %d cards are legacy unfinished items', $lkTotalPending) ?></p>
            <?php else: ?>
                <p class="lk-archive-summary-note"><i class="fa fa-check-circle" aria-hidden="true"></i><?= t('Only fully completed big tasks are archived') ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if (! $lkCanWrite): ?>
        <div class="lk-archive-readonly" role="status">
            <span class="lk-archive-readonly-icon" aria-hidden="true"><i class="fa fa-lock"></i></span>
            <p><strong><?= t('Read-only view') ?></strong><span><?= t('You can browse archived big tasks and cards; restoring a big task requires project member permissions.') ?></span></p>
        </div>
    <?php endif; ?>

    <?php if ($lkLanes === [] && $lkArchivedCardTotal === 0): ?>
        <div class="lk-archive-empty">
            <span class="lk-archive-empty-art" aria-hidden="true"><i class="fa fa-archive"></i></span>
            <p class="lk-archive-empty-kicker"><?= t('The archive is empty') ?></p>
            <h2 class="lk-archive-empty-title"><?= t('No archived big tasks yet') ?></h2>
            <p class="lk-archive-empty-text"><?= t('When every card in a big task is completed, click "Archive as complete" on the left side of Lean Kanban and it will appear here. It can be restored at any time.') ?></p>
            <div class="lk-archive-empty-actions">
                <a class="lk-btn lk-btn--primary" href="<?= $lkE($lkShowUrl) ?>" aria-label="<?= $lkA('Back to Lean Kanban') ?>" title="<?= $lkA('Back to Lean Kanban') ?>">
                    <i class="fa fa-arrow-left" aria-hidden="true"></i><span><?= t('Back to board') ?></span>
                </a>
            </div>
        </div>
    <?php else: ?>
        <div class="lk-archive-list">
            <?php foreach ($lkLanes as $lkLaneIndex => $lkLane): ?>
                <?php
                $lkLaneId = (int) ($lkLane['id'] ?? 0);
                $lkLaneName = (string) ($lkLane['name'] ?? '');
                if ($lkLaneName === '') {
                    $lkLaneName = t('(Untitled big task)');
                }
                $lkLaneDesc = trim((string) ($lkLane['description'] ?? ''));
                $lkAccent = (int) ($lkLane['accent'] ?? ($lkLaneIndex % 6));
                $lkAccent = (($lkAccent % 6) + 6) % 6;
                $lkArchivedAt = (int) ($lkLane['archived_at'] ?? 0);
                $lkArchivedAtLabel = $lkArchivedAt > 0 ? (string) $this->dt->datetime($lkArchivedAt) : '';
                $lkArchivedBy = trim((string) ($lkLane['archived_by_name'] ?? ''));
                $lkLaneStats = is_array($lkLane['stats'] ?? null) ? $lkLane['stats'] : [];
                $lkLaneCards = is_array($lkLane['cards'] ?? null) ? $lkLane['cards'] : [];
                $lkLaneCardsTotal = $lkNum($lkLaneStats['total_cards'] ?? count($lkLaneCards));
                $lkLaneParents = $lkNum($lkLaneStats['parent_cards'] ?? 0);
                $lkLaneChildren = $lkNum($lkLaneStats['child_cards'] ?? 0);
                $lkLaneClosed = $lkNum($lkLaneStats['closed_cards'] ?? 0);
                $lkLanePending = array_key_exists('pending_cards', $lkLaneStats)
                    ? $lkNum($lkLaneStats['pending_cards'])
                    : 0;
                if (! array_key_exists('pending_cards', $lkLaneStats)) {
                    foreach ($lkLaneCards as $lkPendingProbe) {
                        if (is_array($lkPendingProbe) && ! $lkCardIsComplete($lkPendingProbe)) {
                            $lkLanePending++;
                        }
                    }
                }
                $lkLaneAllComplete = array_key_exists('all_complete', $lkLaneStats)
                    ? ! empty($lkLaneStats['all_complete'])
                    : ($lkLaneCardsTotal > 0 && $lkLanePending === 0);

                // Build completed-task groups: parent cards first, their children
                // nested below; a child whose parent is outside this lane becomes
                // its own group (with the parent reference chip).
                $lkCardsById = [];
                foreach ($lkLaneCards as $lkLaneCard) {
                    if (is_array($lkLaneCard)) {
                        $lkCardsById[(int) ($lkLaneCard['id'] ?? 0)] = $lkLaneCard;
                    }
                }
                $lkChildrenByParent = [];
                $lkGroupedChildIds = [];
                foreach ($lkLaneCards as $lkLaneCard) {
                    if (! is_array($lkLaneCard) || (string) ($lkLaneCard['kind'] ?? 'parent') !== 'child') {
                        continue;
                    }
                    $lkChildCardId = (int) ($lkLaneCard['id'] ?? 0);
                    $lkChildParentId = (int) ($lkLaneCard['parent_id'] ?? 0);
                    if ($lkChildParentId > 0 && $lkChildParentId !== $lkChildCardId && isset($lkCardsById[$lkChildParentId])) {
                        $lkChildrenByParent[$lkChildParentId][] = $lkLaneCard;
                        $lkGroupedChildIds[$lkChildCardId] = true;
                    }
                }
                $lkGroupRoots = [];
                foreach ($lkLaneCards as $lkLaneCard) {
                    if (! is_array($lkLaneCard)) {
                        continue;
                    }
                    $lkRootId = (int) ($lkLaneCard['id'] ?? 0);
                    if (isset($lkGroupedChildIds[$lkRootId])) {
                        continue;
                    }
                    $lkGroupRoots[] = $lkLaneCard;
                }
                usort($lkGroupRoots, $lkSortCards);
                $lkGroups = [];
                foreach ($lkGroupRoots as $lkRootCard) {
                    $lkRootId = (int) ($lkRootCard['id'] ?? 0);
                    $lkGroupChildren = isset($lkChildrenByParent[$lkRootId]) ? $lkChildrenByParent[$lkRootId] : [];
                    usort($lkGroupChildren, $lkSortCards);
                    $lkGroups[] = [
                        'root' => $lkRootCard,
                        'children' => $lkGroupChildren,
                        'root_kind' => (string) ($lkRootCard['kind'] ?? 'parent') === 'child' ? 'child' : 'parent',
                    ];
                }
                ?>
                <section class="lk-archive-lane" data-accent="<?= $lkAccent ?>" data-swimlane-id="<?= $lkLaneId ?>" data-all-complete="<?= $lkLaneAllComplete ? '1' : '0' ?>" aria-labelledby="lk-archive-lane-title-<?= $lkLaneId ?>">
                    <header class="lk-archive-lane-head">
                        <div class="lk-archive-lane-heading">
                            <div class="lk-archive-lane-kicker">
                                <span class="lk-archive-lane-index"><span class="lk-archive-lane-dot" aria-hidden="true"></span><?= t('Big task %s', str_pad((string) ($lkLaneIndex + 1), 2, '0', STR_PAD_LEFT)) ?></span>
                                <span class="lk-archive-lane-id">#<?= $lkLaneId ?></span>
                                <?php if ($lkLaneAllComplete): ?>
                                    <span class="lk-archive-done-badge"><i class="fa fa-check-circle" aria-hidden="true"></i> <?= t('All complete') ?></span>
                                <?php else: ?>
                                    <span class="lk-archive-pending-badge"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> <?= t('%d cards were still unfinished when archived', $lkLanePending) ?></span>
                                <?php endif; ?>
                                <?php if ($lkArchivedAtLabel !== ''): ?>
                                    <span class="lk-archive-lane-when"><i class="fa fa-clock-o" aria-hidden="true"></i> <?= t('Archived on %s', $lkArchivedAtLabel) ?></span>
                                <?php endif; ?>
                                <?php if ($lkArchivedBy !== ''): ?>
                                    <span class="lk-archive-lane-who"><i class="fa fa-user" aria-hidden="true"></i> <?= t('Archived by: %s', $lkArchivedBy) ?></span>
                                <?php endif; ?>
                            </div>
                            <h2 class="lk-archive-lane-title" id="lk-archive-lane-title-<?= $lkLaneId ?>"><?= $lkE($lkLaneName) ?></h2>
                            <?php if ($lkLaneDesc !== ''): ?>
                                <p class="lk-archive-lane-desc"><?= $lkE($lkLaneDesc) ?></p>
                            <?php endif; ?>
                            <p class="lk-archive-lane-stats">
                                <span class="lk-archive-stat"><?= t('Parent cards:') ?> <strong><?= $lkLaneParents ?></strong></span>
                                <span class="lk-archive-stat-sep" aria-hidden="true">·</span>
                                <span class="lk-archive-stat"><?= t('Child cards:') ?> <strong><?= $lkLaneChildren ?></strong></span>
                                <span class="lk-archive-stat-sep" aria-hidden="true">·</span>
                                <span class="lk-archive-stat"><?= t('Total:') ?> <strong><?= $lkLaneCardsTotal ?></strong> <?= t('cards') ?></span>
                                <?php if ($lkLaneClosed > 0): ?>
                                    <span class="lk-archive-stat-sep" aria-hidden="true">·</span>
                                    <span class="lk-archive-stat"><?= t('Closed:') ?> <strong><?= $lkLaneClosed ?></strong></span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="lk-archive-lane-side">
                            <div class="lk-archive-side-actions">
                                <button type="button" class="lk-btn lk-btn--ghost lk-btn--sm lk-archive-collapse" data-archive-toggle="<?= $lkLaneId ?>" data-lane-name="<?= $lkE($lkLaneName) ?>" aria-expanded="true" aria-controls="lk-archive-lane-body-<?= $lkLaneId ?>" aria-label="<?= $lkA('Collapse deliverables for big task "%s"', $lkLaneName) ?>" title="<?= $lkA('Collapse deliverables for big task "%s"', $lkLaneName) ?>" hidden>
                                    <i class="fa fa-chevron-up" aria-hidden="true"></i><span data-archive-toggle-label><?= t('Collapse') ?></span>
                                </button>
                                <?php if ($lkCanWrite): ?>
                                    <form class="lk-archive-restore" method="post" action="<?= $lkE($lkRestoreUrl) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                                        <input type="hidden" name="swimlane_id" value="<?= $lkLaneId ?>">
                                        <button type="submit" class="lk-btn lk-btn--primary lk-btn--sm" aria-label="<?= $lkA('Restore big task "%s" to the board', $lkLaneName) ?>" title="<?= $lkA('Restore big task "%s" to the board', $lkLaneName) ?>">
                                            <i class="fa fa-undo" aria-hidden="true"></i><span><?= t('Restore big task') ?></span>
                                        </button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($lkCanDelete): ?>
                                    <button type="button" class="lk-btn lk-btn--ghost lk-btn--sm lk-archive-delete" data-archive-delete data-swimlane-id="<?= $lkLaneId ?>" data-lane-name="<?= $lkE($lkLaneName) ?>" data-card-count="<?= count($lkLaneCards) ?>" data-closed-count="<?= $lkLaneClosed ?>" aria-label="<?= $lkA('Delete big task "%s" and all %d cards', $lkLaneName, count($lkLaneCards)) ?>" title="<?= $lkA('Delete big task "%s" and all %d cards', $lkLaneName, count($lkLaneCards)) ?>" hidden>
                                        <i class="fa fa-trash-o" aria-hidden="true"></i><span><?= t('Delete') ?></span>
                                    </button>
                                <?php endif; ?>
                            </div>
                            <?php if (! $lkCanWrite): ?>
                                <p class="lk-archive-readonly-note"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Read-only view; this big task cannot be restored') ?></p>
                            <?php endif; ?>
                        </div>
                    </header>

                    <div class="lk-archive-lane-body" id="lk-archive-lane-body-<?= $lkLaneId ?>" data-archive-body="<?= $lkLaneId ?>">
                        <?php if ($lkGroups === []): ?>
                            <p class="lk-archive-lane-empty"><?= t('This archived big task has no cards.') ?></p>
                        <?php else: ?>
                            <div class="lk-archive-done-head">
                                <div class="lk-archive-done-copy">
                                    <div class="lk-title-row">
                                        <h3 class="lk-archive-done-title"><i class="fa fa-check-circle" aria-hidden="true"></i> <?= t('Deliverables') ?></h3>
                                        <?= $lkTip([
                                            t('Grouped as parent card → child card. Every task is complete; click a title to view task details.'),
                                        ]) ?>
                                    </div>
                                </div>
                                <span class="lk-archive-done-count"><?= t('%d cards completed', count($lkLaneCards)) ?></span>
                            </div>
                            <div class="lk-archive-groups">
                                <?php foreach ($lkGroups as $lkGroup): ?>
                                    <?php
                                    $lkGroupRoot = $lkGroup['root'];
                                    $lkGroupChildren = $lkGroup['children'];
                                    $lkGroupRootId = (int) ($lkGroupRoot['id'] ?? 0);
                                    $lkGroupRootKind = $lkGroup['root_kind'];
                                    ?>
                                    <article class="lk-archive-group<?= $lkGroupChildren !== [] ? ' lk-archive-group--with-children' : '' ?> lk-archive-group--<?= $lkGroupRootKind ?>" data-group-id="<?= $lkGroupRootId ?>" data-group-kind="<?= $lkGroupRootKind ?>">
                                        <?= $lkRenderCard($lkGroupRoot, $lkGroupRootKind) ?>
                                        <?php if ($lkGroupChildren !== []): ?>
                                            <div class="lk-archive-children" aria-label="<?= $lkA('Linked child tasks') ?>">
                                                <?php foreach ($lkGroupChildren as $lkGroupChild): ?>
                                                    <?= $lkRenderCard($lkGroupChild, 'child') ?>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php /* ── 已归档卡片（活动大任务内被归档的父/子卡片） ───────────────────── */ ?>
    <section class="lk-card-archive" id="lk-card-archive" aria-labelledby="lk-card-archive-title" data-archived-card-count="<?= $lkArchivedCardTotal ?>" data-archived-parents="<?= $lkArchivedCardParents ?>" data-archived-children="<?= $lkArchivedCardChildren ?>">
        <header class="lk-card-archive-head">
            <div class="lk-card-archive-copy">
                <p class="lk-card-archive-kicker"><span class="lk-card-archive-kicker-mark" aria-hidden="true"></span><?= t('Card archive') ?></p>
                <div class="lk-title-row">
                    <h2 class="lk-card-archive-title" id="lk-card-archive-title">
                        <i class="fa fa-archive" aria-hidden="true"></i>
                        <?= t('Archived cards') ?>
                        <span class="lk-card-archive-total"><?= $lkArchivedCardTotal ?></span>
                    </h2>
                    <?= $lkTip([
                        t('Cards archived from active big tasks stay hidden on the board. Restoring a card returns it to its original column; its parent-child links, progress, and comments stay unchanged.'),
                    ]) ?>
                </div>
            </div>
        </header>

        <?php if ($lkArchivedCardTotal === 0): ?>
            <p class="lk-card-archive-empty"><i class="fa fa-inbox" aria-hidden="true"></i><span><?= t('No archived cards yet. Use the archive button on a completed card in the "Done" column to move it here.') ?></span></p>
        <?php else: ?>
            <div class="lk-card-archive-groups">
                <?php foreach ($lkArchivedCardLanes as $lkCardLaneIndex => $lkCardLane): ?>
                    <?php
                    if (! is_array($lkCardLane)) {
                        continue;
                    }
                    $lkCardLaneId = (int) ($lkCardLane['id'] ?? 0);
                    $lkCardLaneName = trim((string) ($lkCardLane['name'] ?? ''));
                    if ($lkCardLaneName === '') {
                        $lkCardLaneName = t('(Untitled big task)');
                    }
                    $lkCardLaneCards = is_array($lkCardLane['cards'] ?? null) ? $lkCardLane['cards'] : [];
                    $lkCardLaneCount = count($lkCardLaneCards);
                    $lkCardLaneAccent = (int) ($lkCardLane['accent'] ?? ($lkCardLaneIndex % 6));
                    $lkCardLaneAccent = (($lkCardLaneAccent % 6) + 6) % 6;
                    ?>
                    <section class="lk-card-archive-lane" data-accent="<?= $lkCardLaneAccent ?>" data-swimlane-id="<?= $lkCardLaneId ?>" data-archived-card-count="<?= $lkCardLaneCount ?>" aria-label="<?= $lkA('Archived cards in "%s"', $lkCardLaneName) ?>">
                        <header class="lk-card-archive-lane-head">
                            <h3 class="lk-card-archive-lane-title">
                                <span class="lk-card-archive-lane-dot" aria-hidden="true"></span>
                                <span><?= $lkE($lkCardLaneName) ?></span>
                                <span class="lk-card-archive-lane-id">#<?= $lkCardLaneId ?></span>
                            </h3>
                            <span class="lk-card-archive-lane-count"><?= t('%d archived cards', $lkCardLaneCount) ?></span>
                        </header>
                        <ul class="lk-archived-card-list" role="list">
                            <?php foreach ($lkCardLaneCards as $lkArchivedCard): ?>
                                <?php
                                if (! is_array($lkArchivedCard)) {
                                    continue;
                                }
                                $lkArchCardId = (int) ($lkArchivedCard['id'] ?? 0);
                                $lkArchCardTitle = trim((string) ($lkArchivedCard['title'] ?? ''));
                                if ($lkArchCardTitle === '') {
                                    $lkArchCardTitle = t('(Untitled task)');
                                }
                                $lkArchCardKind = (string) ($lkArchivedCard['kind'] ?? 'parent') === 'child' ? 'child' : 'parent';
                                $lkArchCardParentId = (int) ($lkArchivedCard['parent_id'] ?? 0);
                                $lkArchCardParentTitle = trim((string) ($lkArchivedCard['parent_title'] ?? ''));
                                $lkArchCardDesc = $lkExcerpt($lkArchivedCard['description'] ?? '', 180);
                                $lkArchCardColumn = trim((string) ($lkArchivedCard['column_name'] ?? ''));
                                $lkArchCardArchivedAt = (int) ($lkArchivedCard['archived_at'] ?? 0);
                                $lkArchCardArchivedLabel = $lkArchCardArchivedAt > 0 ? (string) $this->dt->datetime($lkArchCardArchivedAt) : '';
                                $lkArchCardArchivedBy = trim((string) ($lkArchivedCard['archived_by_name'] ?? ''));
                                $lkArchCardAssignee = trim((string) ($lkArchivedCard['assignee_name'] ?? ''));
                                $lkArchCardComments = $lkNum($lkArchivedCard['nb_comments'] ?? 0);
                                ?>
                                <li class="lk-archived-card lk-archived-card--<?= $lkArchCardKind ?>" data-task-id="<?= $lkArchCardId ?>" data-card-kind="<?= $lkArchCardKind ?>">
                                    <div class="lk-archived-card-main">
                                        <div class="lk-archived-card-top">
                                            <span class="lk-archived-card-id">#<?= $lkArchCardId ?></span>
                                            <span class="lk-archived-card-kind"><?= $lkArchCardKind === 'child' ? t('Child card') : t('Parent card') ?></span>
                                            <?php if ($lkArchCardKind === 'child' && $lkArchCardParentId > 0): ?>
                                                <a class="lk-archived-card-parent" href="<?= $lkE($lkTaskUrl($lkArchCardParentId)) ?>" title="<?= $lkA('View parent card #%d: %s', $lkArchCardParentId, $lkArchCardParentTitle) ?>">
                                                    <i class="fa fa-level-up" aria-hidden="true"></i><?= t('Parent card') ?> #<?= $lkArchCardParentId ?><?= $lkArchCardParentTitle !== '' ? ' · ' . $lkE($lkArchCardParentTitle) : '' ?>
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($lkArchCardColumn !== ''): ?>
                                                <span class="lk-archived-card-chip"><i class="fa fa-columns" aria-hidden="true"></i><?= $lkE($lkArchCardColumn) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <h4 class="lk-archived-card-title">
                                            <a href="<?= $lkE($lkTaskUrl($lkArchCardId)) ?>" title="<?= $lkA('View card #%d: %s', $lkArchCardId, $lkArchCardTitle) ?>"><?= $lkE($lkArchCardTitle) ?></a>
                                        </h4>
                                        <?php if ($lkArchCardDesc !== ''): ?>
                                            <p class="lk-archived-card-desc"><?= $lkE($lkArchCardDesc) ?></p>
                                        <?php endif; ?>
                                        <div class="lk-archived-card-meta">
                                            <?php if ($lkArchCardArchivedLabel !== ''): ?>
                                                <span class="lk-archived-card-meta-item"><i class="fa fa-clock-o" aria-hidden="true"></i><?= t('Archived on %s', $lkArchCardArchivedLabel) ?></span>
                                            <?php endif; ?>
                                            <?php if ($lkArchCardArchivedBy !== ''): ?>
                                                <span class="lk-archived-card-meta-item"><i class="fa fa-user" aria-hidden="true"></i><?= t('Archived by: %s', $lkArchCardArchivedBy) ?></span>
                                            <?php endif; ?>
                                            <?php if ($lkArchCardAssignee !== ''): ?>
                                                <span class="lk-archived-card-meta-item"><i class="fa fa-user-o" aria-hidden="true"></i><?= $lkE($lkArchCardAssignee) ?></span>
                                            <?php endif; ?>
                                            <?php if ($lkArchCardComments > 0): ?>
                                                <span class="lk-archived-card-meta-item"><i class="fa fa-comment-o" aria-hidden="true"></i><?= t('Comments %d', $lkArchCardComments) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php if ($lkCanWrite): ?>
                                        <form class="lk-archived-card-restore" method="post" action="<?= $lkE($lkRestoreCardUrl) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                                            <input type="hidden" name="task_id" value="<?= $lkArchCardId ?>">
                                            <button type="submit" class="lk-btn lk-btn--soft lk-btn--sm" aria-label="<?= $lkA('Restore card "%s" to the board', $lkArchCardTitle) ?>" title="<?= $lkA('Restore card "%s" to the board', $lkArchCardTitle) ?>">
                                                <i class="fa fa-undo" aria-hidden="true"></i><span><?= t('Restore card') ?></span>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($lkCanDelete && $lkLanes !== []): ?>
        <dialog id="lk-archive-delete-dialog" class="lk-dialog lk-dialog--confirm lk-archive-delete-dialog" data-archive-delete-dialog aria-labelledby="lk-archive-delete-title" aria-describedby="lk-archive-delete-message">
            <div class="lk-dialog-card">
                <header class="lk-dialog-head">
                    <div class="lk-dialog-heading">
                        <p class="lk-dialog-kicker"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> <?= t('Dangerous action') ?></p>
                        <h2 class="lk-dialog-title" id="lk-archive-delete-title"><?= t('Delete big task?') ?></h2>
                    </div>
                    <button type="button" class="lk-icon-btn lk-dialog-close" data-archive-delete-cancel aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                        <i class="fa fa-times" aria-hidden="true"></i>
                    </button>
                </header>
                <form id="lk-archive-delete-form" class="lk-form" method="post" action="<?= $lkE($lkUrl('delete_lane')) ?>" novalidate autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                    <input type="hidden" name="swimlane_id" id="lk-archive-delete-lane-id" value="">
                    <div class="lk-form-error" id="lk-archive-delete-error" role="alert" hidden>
                        <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                    </div>
                    <div class="lk-confirm-body">
                        <span class="lk-confirm-icon" aria-hidden="true"><i class="fa fa-trash-o"></i></span>
                        <p class="lk-confirm-message" id="lk-archive-delete-message"></p>
                    </div>
                    <p class="lk-confirm-note" id="lk-archive-delete-note"><?= t('This action cannot be undone and no archive record will be kept.') ?></p>
                    <footer class="lk-dialog-foot">
                        <button type="button" class="lk-btn lk-btn--ghost" data-archive-delete-cancel autofocus aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                        <button type="submit" id="lk-archive-delete-submit" class="lk-btn lk-btn--danger" aria-label="<?= $lkA('Delete permanently') ?>" title="<?= $lkA('Delete permanently') ?>">
                            <i class="fa fa-trash-o" aria-hidden="true"></i><span data-archive-delete-submit-label><?= t('Delete permanently') ?></span>
                        </button>
                    </footer>
                </form>
            </div>
        </dialog>
    <?php endif; ?>
</div>
