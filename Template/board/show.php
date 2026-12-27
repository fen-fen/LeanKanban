<?= $this->projectHeader->render($project, 'LeanKanbanController', 'show', false, 'LeanKanban') ?>
<?php
/**
 * LeanKanban — full page (project header + board region + dialogs).
 *
 * Expected view variables (see docs/architecture.md §7):
 *   $project, $title, $board, $columns, $colors, $default_color,
 *   $can_write, $csrf_token, $urls.
 */
$lkCanWrite = !empty($can_write);
$lkCanDelete = !empty($can_delete);
$lkProjectId = (int) ($project['id'] ?? 0);
$lkBoard = is_array($board ?? null) ? $board : ['lanes' => [], 'columns' => [], 'summary' => []];
$lkColumns = is_array($columns ?? null) && $columns !== []
    ? $columns
    : (is_array($lkBoard['columns'] ?? null) ? $lkBoard['columns'] : []);
$lkColors = is_array($colors ?? null) ? $colors : [];
$lkDefaultColor = (string) ($default_color ?? '');
$lkCsrf = (string) ($csrf_token ?? '');
$lkUrls = is_array($urls ?? null) ? $urls : [];
$lkProjectTags = is_array($project_tags ?? null) ? array_values($project_tags) : [];
$lkMetaFields = is_array($meta_fields ?? null) ? array_values($meta_fields) : [];

// Accept URLs built with url->to() (raw "&") or url->href() ("&amp;") and
// always emit a single, attribute-safe value.
$lkUrl = static function (string $key) use ($lkUrls): string {
    $value = (string) ($lkUrls[$key] ?? '');
    return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
};
$lkE = function ($value): string {
    return $this->text->e((string) $value);
};
$lkA = static function (string $message, ...$args) use ($lkE): string {
    return $lkE(e($message, ...$args));
};
$lkI18nJson = $this->helper->getHelper('LeanKanbanHelper')->getClientMessagesJson();
$lkTip = function (array $lines): string {
    return $this->helper->getHelper('LeanKanbanHelper')->renderHelpTip($lines);
};
$lkDefaultColorLabel = '';
if ($lkDefaultColor !== '' && isset($lkColors[$lkDefaultColor])) {
    $lkDefaultColorLabel = (string) $lkColors[$lkDefaultColor];
}

/**
 * Shared tag picker used by the create-parent, create-child and edit-card
 * dialogs. It is a dropdown multi-select: the trigger button shows the current
 * selection and expands a panel of existing project tags rendered as
 * checkboxes (name="tags[]"). Only those existing tags can be selected (new
 * tags are added on the task details page).
 */
$lkTagPickerIndex = 0;
$lkRenderTagPicker = static function () use ($lkProjectTags, $lkE, $lkA, &$lkTagPickerIndex): string {
    $lkTagPickerIndex++;
    $lkTagPanelId = 'lk-tag-options-' . $lkTagPickerIndex;
    ob_start();
    ?>
    <fieldset class="lk-field lk-tag-picker" data-tag-picker>
        <legend class="lk-label"><?= t('Tags') ?> <span class="lk-optional"><?= t('(optional)') ?></span></legend>
        <div class="lk-tag-select" data-tag-select>
            <button type="button" class="lk-tag-select-trigger" data-tag-toggle aria-expanded="false" aria-controls="<?= $lkE($lkTagPanelId) ?>" title="<?= $lkA('Select tags…') ?>">
                <span class="lk-tag-select-value is-placeholder" data-tag-summary><?= t('Select tags…') ?></span>
                <i class="fa fa-chevron-down lk-tag-select-caret" aria-hidden="true"></i>
            </button>
            <div class="lk-tag-options" id="<?= $lkE($lkTagPanelId) ?>" data-tag-options hidden>
                <?php if ($lkProjectTags === []): ?>
                    <p class="lk-tag-options-empty"><?= t('No project tags yet. Add tags on the task details page first.') ?></p>
                <?php else: ?>
                    <?php foreach ($lkProjectTags as $lkTagName): ?>
                        <label class="lk-tag-option"><input type="checkbox" name="tags[]" value="<?= $lkE($lkTagName) ?>"><span class="lk-tag-option-name"><?= $lkE($lkTagName) ?></span></label>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </fieldset>
    <?php
    return (string) ob_get_clean();
};

/**
 * Shared optional start/end date-time row for the create-parent, create-child
 * and edit-card dialogs. Values are filled by lean-kanban.js from the card's
 * data-date-*-input attributes when editing; new cards start empty.
 */
$lkRenderScheduleFields = static function (string $prefix) use ($lkE): string {
    $startId = 'lk-' . $prefix . '-date-started';
    $dueId = 'lk-' . $prefix . '-date-due';
    ob_start();
    ?>
    <div class="lk-field-row lk-schedule-row">
        <div class="lk-field">
            <label class="lk-label" for="<?= $lkE($startId) ?>"><?= t('Start time') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
            <input class="lk-input" id="<?= $lkE($startId) ?>" name="date_started" type="datetime-local" step="60" autocomplete="off">
        </div>
        <div class="lk-field">
            <label class="lk-label" for="<?= $lkE($dueId) ?>"><?= t('End time') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
            <input class="lk-input" id="<?= $lkE($dueId) ?>" name="date_due" type="datetime-local" step="60" autocomplete="off">
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
};

/**
 * Shared MetaMagik custom-field inputs for the three card dialogs.
 *
 * Input names and value formats follow MetaMagik itself (metamagikkey_<name>,
 * checkbox groups ...[] with comma-joined values), so values saved from this
 * board remain visible/editable on Kanboard's native task pages and vice versa.
 */
$lkRenderMetaFields = static function (string $prefix) use ($lkMetaFields, $lkE): string {
    if ($lkMetaFields === []) {
        return '';
    }
    ob_start();
    ?>
    <div class="lk-meta-fields" data-meta-fields>
        <input type="hidden" name="lk_meta_submitted" value="1">
        <p class="lk-meta-fields-title"><i class="fa fa-list-alt" aria-hidden="true"></i><?= t('Custom fields') ?></p>
        <?php foreach ($lkMetaFields as $lkMetaIndex => $lkMetaField): ?>
            <?php
            $lkMetaKey = (string) ($lkMetaField['key'] ?? '');
            if ($lkMetaKey === '') {
                continue;
            }
            $lkMetaType = (string) ($lkMetaField['data_type'] ?? 'text');
            $lkMetaLabel = (string) ($lkMetaField['label'] ?? $lkMetaKey);
            $lkMetaRequired = ! empty($lkMetaField['is_required']);
            $lkMetaInputName = 'metamagikkey_' . $lkMetaKey;
            $lkMetaId = 'lk-' . $prefix . '-meta-' . (int) $lkMetaIndex;
            $lkMetaLabelId = $lkMetaId . '-label';
            $lkMetaChoices = is_array($lkMetaField['choices'] ?? null) ? $lkMetaField['choices'] : [];
            $lkMetaRequiredAttr = $lkMetaRequired ? ' required aria-required="true"' : '';
            ?>
            <?php if ($lkMetaType === 'check' || $lkMetaType === 'radio'): ?>
                <div class="lk-field lk-meta-field lk-meta-field--<?= $lkE($lkMetaType) ?>"
                     role="group"
                     aria-labelledby="<?= $lkE($lkMetaLabelId) ?>"
                     data-meta-field="<?= $lkE($lkMetaKey) ?>"
                     <?php if ($lkMetaRequired): ?>aria-required="true"<?php endif; ?>
                     <?php if ($lkMetaRequired): ?>data-lk-required-group="1" data-lk-field-label="<?= $lkE($lkMetaLabel) ?>"<?php endif; ?>>
                    <span class="lk-label" id="<?= $lkE($lkMetaLabelId) ?>"><?= $lkE($lkMetaLabel) ?><?php if ($lkMetaRequired): ?> <span class="lk-required" aria-hidden="true">*</span><?php else: ?> <span class="lk-optional"><?= t('(optional)') ?></span><?php endif; ?></span>
                    <div class="lk-meta-options">
                        <?php if ($lkMetaChoices === []): ?>
                            <span class="lk-help">—</span>
                        <?php endif; ?>
                        <?php foreach ($lkMetaChoices as $lkChoiceIndex => $lkChoice): ?>
                            <?php
                            $lkChoiceValue = (string) ($lkChoice['value'] ?? '');
                            $lkChoiceLabel = (string) ($lkChoice['label'] ?? $lkChoiceValue);
                            $lkChoiceId = $lkMetaId . '-' . (int) $lkChoiceIndex;
                            $lkChoiceName = $lkMetaType === 'check' ? $lkMetaInputName . '[]' : $lkMetaInputName;
                            ?>
                            <label class="lk-meta-option" for="<?= $lkE($lkChoiceId) ?>">
                                <input type="<?= $lkMetaType === 'check' ? 'checkbox' : 'radio' ?>" id="<?= $lkE($lkChoiceId) ?>" name="<?= $lkE($lkChoiceName) ?>" value="<?= $lkE($lkChoiceValue) ?>">
                                <span><?= $lkE($lkChoiceLabel) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="lk-field lk-meta-field lk-meta-field--<?= $lkE($lkMetaType) ?>" data-meta-field="<?= $lkE($lkMetaKey) ?>">
                    <label class="lk-label" for="<?= $lkE($lkMetaId) ?>"><?= $lkE($lkMetaLabel) ?><?php if ($lkMetaRequired): ?> <span class="lk-required" aria-hidden="true">*</span><?php else: ?> <span class="lk-optional"><?= t('(optional)') ?></span><?php endif; ?></label>
                    <?php if ($lkMetaType === 'textarea'): ?>
                        <textarea class="lk-input lk-textarea lk-meta-textarea" id="<?= $lkE($lkMetaId) ?>" name="<?= $lkE($lkMetaInputName) ?>" rows="2" autocomplete="off"<?= $lkMetaRequiredAttr ?>></textarea>
                    <?php elseif ($lkMetaType === 'number'): ?>
                        <div class="lk-meta-input-affix">
                            <?php if ((string) ($lkMetaField['options'] ?? '') !== ''): ?><span aria-hidden="true"><?= $lkE((string) $lkMetaField['options']) ?></span><?php endif; ?>
                            <input class="lk-input" id="<?= $lkE($lkMetaId) ?>" name="<?= $lkE($lkMetaInputName) ?>" type="number" step="any" inputmode="decimal" autocomplete="off"<?= $lkMetaRequiredAttr ?>>
                        </div>
                    <?php elseif ($lkMetaType === 'date'): ?>
                        <input class="lk-input" id="<?= $lkE($lkMetaId) ?>" name="<?= $lkE($lkMetaInputName) ?>" type="date" autocomplete="off"<?= $lkMetaRequiredAttr ?>>
                    <?php elseif ($lkMetaType === 'text'): ?>
                        <input class="lk-input" id="<?= $lkE($lkMetaId) ?>" name="<?= $lkE($lkMetaInputName) ?>" type="text" autocomplete="off"<?= $lkMetaRequiredAttr ?>>
                    <?php else: ?>
                        <select class="lk-input lk-select" id="<?= $lkE($lkMetaId) ?>" name="<?= $lkE($lkMetaInputName) ?>"<?= $lkMetaRequiredAttr ?>>
                            <option value="">—</option>
                            <?php foreach ($lkMetaChoices as $lkChoice): ?>
                                <?php $lkChoiceValue = (string) ($lkChoice['value'] ?? ''); ?>
                                <option value="<?= $lkE($lkChoiceValue) ?>"><?= $lkE((string) ($lkChoice['label'] ?? $lkChoiceValue)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <?php
    return (string) ob_get_clean();
};
?>
<div id="lk-app"
     class="lk-app"
     data-project-id="<?= $lkProjectId ?>"
     data-can-write="<?= $lkCanWrite ? '1' : '0' ?>"
     data-can-delete="<?= $lkCanDelete ? '1' : '0' ?>"
     data-board-url="<?= $lkE($lkUrl('board')) ?>"
     data-card-url="<?= $lkE($lkUrl('card')) ?>"
     data-move-url="<?= $lkE($lkUrl('move_card')) ?>"
     data-create-lane-url="<?= $lkE($lkUrl('create_lane')) ?>"
     data-update-lane-url="<?= $lkE($lkUrl('update_lane')) ?>"
     data-delete-lane-url="<?= $lkE($lkUrl('delete_lane')) ?>"
     data-create-parent-url="<?= $lkE($lkUrl('create_parent')) ?>"
     data-create-child-url="<?= $lkE($lkUrl('create_child')) ?>"
     data-unlink-child-url="<?= $lkE($lkUrl('unlink_child')) ?>"
     data-archive-url="<?= $lkE($lkUrl('archive')) ?>"
     data-update-progress-url="<?= $lkE($lkUrl('update_progress')) ?>"
     data-add-comment-url="<?= $lkE($lkUrl('add_comment')) ?>"
     data-archive-lane-url="<?= $lkE($lkUrl('archive_lane')) ?>"
     data-archive-card-url="<?= $lkE($lkUrl('archive_card')) ?>"
     data-move-lane-url="<?= $lkE($lkUrl('move_lane')) ?>"
     data-update-card-url="<?= $lkE($lkUrl('update_card')) ?>"
     data-lk-i18n="<?= $lkE($lkI18nJson) ?>">

    <div id="lk-board-region" class="lk-board-region" aria-busy="false">
        <?= $this->render('LeanKanban:board/_board', [
            'project' => $project,
            'board' => $lkBoard,
            'columns' => $lkColumns,
            'colors' => $lkColors,
            'default_color' => $lkDefaultColor,
            'can_write' => $lkCanWrite,
            'can_delete' => $lkCanDelete,
            'csrf_token' => $lkCsrf,
            'urls' => $lkUrls,
            'project_tags' => $lkProjectTags,
            'meta_fields' => $lkMetaFields,
        ]) ?>
    </div>

    <noscript>
        <div class="lk-noscript" role="note">
            <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
            <?= t('JavaScript is disabled in this browser. You can view the board, but dragging cards, refreshing parts of the page, and editing forms require JavaScript.') ?>
        </div>
    </noscript>

    <?php /* ── 新建 / 编辑大任务 ─────────────────────────────────────────── */ ?>
    <dialog id="lk-lane-dialog" class="lk-dialog" aria-labelledby="lk-lane-dialog-title">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-sitemap" aria-hidden="true"></i> <?= t('Big task') ?></p>
                    <div class="lk-title-row">
                        <h2 class="lk-dialog-title" id="lk-lane-dialog-title"><?= t('New big task') ?></h2>
                        <?= $lkTip([
                            t('A big task is a horizontal swimlane that groups parent and child cards for the same goal.'),
                            t('1–120 characters; names must be unique within the project.'),
                        ]) ?>
                    </div>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-lane-form" class="lk-form" data-form-kind="lane" method="post" action="<?= $lkE($lkUrl('create_lane')) ?>" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <input type="hidden" name="swimlane_id" value="">
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-lane-name"><?= t('Big task name') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                    <input class="lk-input" id="lk-lane-name" name="name" type="text" required maxlength="120" placeholder="<?= $lkA('e.g. Payment refactoring') ?>" autocomplete="off" autofocus>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-lane-description"><?= t('Description') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <textarea class="lk-input lk-textarea" id="lk-lane-description" name="description" rows="3" maxlength="2000" placeholder="<?= $lkA('Describe the goal or scope of this big task') ?>"></textarea>
                </div>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-lane-submit" class="lk-btn lk-btn--primary" aria-label="<?= $lkA('Create big task') ?>" title="<?= $lkA('Create big task') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-lane-submit-label"><?= t('Create big task') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <?php /* ── 新建父卡片 ────────────────────────────────────────────────── */ ?>
    <dialog id="lk-parent-dialog" class="lk-dialog" aria-labelledby="lk-parent-dialog-title">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-object-group" aria-hidden="true"></i> <?= t('Parent card') ?></p>
                    <div class="lk-title-row">
                        <h2 class="lk-dialog-title" id="lk-parent-dialog-title"><?= t('New parent card') ?></h2>
                        <?= $lkTip([
                            t('A parent card spans the full column width. After creating it, you can add child cards beneath it or drag it to another column.'),
                            t('Leave empty to clear. End time cannot be earlier than start time.'),
                        ]) ?>
                    </div>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-parent-form" class="lk-form" data-form-kind="parent" method="post" action="<?= $lkE($lkUrl('create_parent')) ?>" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <input type="hidden" name="swimlane_id" value="">
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-context-card">
                    <span class="lk-context-icon" aria-hidden="true"><i class="fa fa-sitemap"></i></span>
                    <div class="lk-context-body">
                        <p class="lk-context-label"><?= t('Big task') ?></p>
                        <p class="lk-context-value" id="lk-parent-lane-name">—</p>
                    </div>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-parent-title"><?= t('Parent card title') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                    <input class="lk-input" id="lk-parent-title" name="title" type="text" required maxlength="255" placeholder="<?= $lkA('e.g. Payment process redesign') ?>" autocomplete="off" autofocus>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-parent-description"><?= t('Description') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <textarea class="lk-input lk-textarea" id="lk-parent-description" name="description" rows="3" maxlength="5000" placeholder="<?= $lkA('Add acceptance criteria or context') ?>"></textarea>
                </div>
                <?= $lkRenderScheduleFields('parent') ?>
                <?= $lkRenderTagPicker() ?>
                <div class="lk-field-row">
                    <div class="lk-field">
                        <label class="lk-label" for="lk-parent-column"><?= t('Stage column') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                        <select class="lk-input lk-select" id="lk-parent-column" name="column_id" required>
                            <?php foreach ($lkColumns as $lkCol): ?>
                                <option value="<?= (int) ($lkCol['id'] ?? 0) ?>"><?= $lkE($lkCol['title'] ?? '') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="lk-field">
                        <label class="lk-label" for="lk-parent-color"><?= t('Color') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                        <select class="lk-input lk-select" id="lk-parent-color" name="color_id">
                            <option value=""><?= t('Project default color') ?><?= $lkDefaultColorLabel !== '' ? $lkA(' (%s)', $lkDefaultColorLabel) : '' ?></option>
                            <?php foreach ($lkColors as $lkColorKey => $lkColorName): ?>
                                <option value="<?= $lkE($lkColorKey) ?>"><?= $lkE($lkColorName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <?= $lkRenderMetaFields('parent') ?>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-parent-submit" class="lk-btn lk-btn--primary" aria-label="<?= $lkA('Create parent card') ?>" title="<?= $lkA('Create parent card') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-parent-submit-label"><?= t('Create parent card') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <?php /* ── 新建子卡片 ────────────────────────────────────────────────── */ ?>
    <dialog id="lk-child-dialog" class="lk-dialog" aria-labelledby="lk-child-dialog-title">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-link" aria-hidden="true"></i> <?= t('Child card') ?></p>
                    <div class="lk-title-row">
                        <h2 class="lk-dialog-title" id="lk-child-dialog-title"><?= t('Add child card') ?></h2>
                        <?= $lkTip([
                            t('The new child card is nested below its parent in the same column; it can then be dragged to any other column independently.'),
                            t('Leave empty to clear. End time cannot be earlier than start time.'),
                        ]) ?>
                    </div>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-child-form" class="lk-form" data-form-kind="child" method="post" action="<?= $lkE($lkUrl('create_child')) ?>" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <input type="hidden" name="parent_task_id" value="">
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-context-card">
                    <span class="lk-context-icon" aria-hidden="true"><i class="fa fa-link"></i></span>
                    <div class="lk-context-body">
                        <p class="lk-context-label"><?= t('Parent card') ?></p>
                        <p class="lk-context-value" id="lk-child-parent-title">—</p>
                    </div>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-child-title"><?= t('Child card title') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                    <input class="lk-input" id="lk-child-title" name="title" type="text" required maxlength="255" placeholder="<?= $lkA('e.g. Review refund rules') ?>" autocomplete="off" autofocus>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-child-description"><?= t('Description') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <textarea class="lk-input lk-textarea" id="lk-child-description" name="description" rows="3" maxlength="5000" placeholder="<?= $lkA('Add implementation details or expected output for this step') ?>"></textarea>
                </div>
                <?= $lkRenderScheduleFields('child') ?>
                <div class="lk-field lk-field--half">
                    <label class="lk-label" for="lk-child-color"><?= t('Color') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <select class="lk-input lk-select" id="lk-child-color" name="color_id">
                        <option value=""><?= t('Project default color') ?><?= $lkDefaultColorLabel !== '' ? $lkA(' (%s)', $lkDefaultColorLabel) : '' ?></option>
                        <?php foreach ($lkColors as $lkColorKey => $lkColorName): ?>
                            <option value="<?= $lkE($lkColorKey) ?>"><?= $lkE($lkColorName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?= $lkRenderTagPicker() ?>
                <?= $lkRenderMetaFields('child') ?>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-child-submit" class="lk-btn lk-btn--primary" aria-label="<?= $lkA('Add child card') ?>" title="<?= $lkA('Add child card') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-child-submit-label"><?= t('Add child card') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <?php /* ── 编辑卡片内容（标题 / 描述 / 颜色 / 标签） ─────────────────── */ ?>
    <dialog id="lk-card-dialog" class="lk-dialog" aria-labelledby="lk-card-dialog-title">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-pencil" aria-hidden="true"></i> <?= t('Card') ?></p>
                    <div class="lk-title-row">
                        <h2 class="lk-dialog-title" id="lk-card-dialog-title"><?= t('Edit card') ?></h2>
                        <?= $lkTip([
                            t('Change the card title, description, color, tags, start/end time or custom fields. The card stays in its current big task, column and position.'),
                            t('Leave empty to clear. End time cannot be earlier than start time.'),
                        ]) ?>
                    </div>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-card-form" class="lk-form" data-form-kind="card" method="post" action="<?= $lkE($lkUrl('update_card')) ?>" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <input type="hidden" name="task_id" value="">
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-context-card">
                    <span class="lk-context-icon" aria-hidden="true"><i class="fa fa-pencil"></i></span>
                    <div class="lk-context-body">
                        <p class="lk-context-label" id="lk-card-dialog-kind"><?= t('Card') ?></p>
                        <p class="lk-context-value" id="lk-card-dialog-context">—</p>
                    </div>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-edit-card-title"><?= t('Card title') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                    <input class="lk-input" id="lk-edit-card-title" name="title" type="text" required maxlength="255" autocomplete="off" autofocus>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-edit-card-description"><?= t('Description') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <textarea class="lk-input lk-textarea" id="lk-edit-card-description" name="description" rows="4" maxlength="5000"></textarea>
                </div>
                <?= $lkRenderScheduleFields('edit') ?>
                <div class="lk-field lk-field--half">
                    <label class="lk-label" for="lk-edit-card-color"><?= t('Color') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <select class="lk-input lk-select" id="lk-edit-card-color" name="color_id">
                        <option value=""><?= t('Project default color') ?><?= $lkDefaultColorLabel !== '' ? $lkA(' (%s)', $lkDefaultColorLabel) : '' ?></option>
                        <?php foreach ($lkColors as $lkColorKey => $lkColorName): ?>
                            <option value="<?= $lkE($lkColorKey) ?>"><?= $lkE($lkColorName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?= $lkRenderTagPicker() ?>
                <?= $lkRenderMetaFields('edit') ?>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-card-submit" class="lk-btn lk-btn--primary" aria-label="<?= $lkA('Save changes') ?>" title="<?= $lkA('Save changes') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-card-submit-label"><?= t('Save changes') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <?php /* ── 修改卡片进度 ──────────────────────────────────────────────── */ ?>
    <dialog id="lk-progress-dialog" class="lk-dialog" aria-labelledby="lk-progress-dialog-title">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-tachometer" aria-hidden="true"></i> <?= t('Card progress') ?></p>
                    <div class="lk-title-row">
                        <h2 class="lk-dialog-title" id="lk-progress-dialog-title"><?= t('Edit progress') ?></h2>
                        <?= $lkTip([
                            t('Drag the slider or enter an integer from 0 to 100. Progress only changes when you save it here, or when the card is moved into the Done column (100%%).'),
                            t('0 means not started and 100 means completed; or choose a quick preset below.'),
                        ]) ?>
                    </div>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-progress-form" class="lk-form" data-form-kind="progress" method="post" action="<?= $lkE($lkUrl('update_progress')) ?>" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <input type="hidden" name="task_id" value="">
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-context-card">
                    <span class="lk-context-icon" aria-hidden="true"><i class="fa fa-tachometer"></i></span>
                    <div class="lk-context-body">
                        <p class="lk-context-label"><?= t('Card') ?></p>
                        <p class="lk-context-value" id="lk-progress-task-title">—</p>
                    </div>
                </div>
                <div class="lk-progress-editor">
                    <div class="lk-progress-readout">
                        <span class="lk-progress-readout-value" id="lk-progress-preview-value" aria-hidden="true">0%</span>
                        <span class="lk-progress-readout-label"><?= t('Current value') ?></span>
                    </div>
                    <input class="lk-progress-range" type="range" id="lk-progress-range" min="0" max="100" step="1" value="0" aria-label="<?= $lkA('Drag to set progress (0–100)') ?>" title="<?= $lkA('Drag to set progress') ?>">
                    <div class="lk-field lk-progress-number-field">
                        <label class="lk-label" for="lk-progress-number"><?= t('Progress value') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                        <div class="lk-progress-number-wrap">
                            <input class="lk-input" id="lk-progress-number" name="progress" type="number" min="0" max="100" step="1" required inputmode="numeric" value="0" autocomplete="off" autofocus>
                            <span class="lk-progress-number-unit" aria-hidden="true">%</span>
                        </div>
                    </div>
                    <div class="lk-progress-presets" role="group" aria-label="<?= $lkA('Quick progress presets') ?>">
                        <?php foreach ([0, 25, 50, 75, 100] as $lkPreset): ?>
                            <button type="button" class="lk-chip-btn" data-progress-preset="<?= $lkPreset ?>" aria-label="<?= $lkA('Set to %d%%', $lkPreset) ?>" title="<?= $lkA('Set to %d%%', $lkPreset) ?>"><?= $lkPreset ?>%</button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="lk-field lk-progress-time-spent-field">
                    <label class="lk-label" for="lk-progress-time-spent"><?= t('Time spent:') ?></label>
                    <div class="lk-progress-number-wrap">
                        <input class="lk-input" id="lk-progress-time-spent" name="time_spent" type="number" min="0" max="999999.99" step="0.01" inputmode="decimal" value="0.00" autocomplete="off">
                        <span class="lk-progress-number-unit" aria-hidden="true"><?= t('hours') ?></span>
                    </div>
                </div>
                <div class="lk-field lk-progress-comment-field">
                    <label class="lk-label" for="lk-progress-comment"><?= t('Comment content') ?> <span class="lk-optional"><?= t('(optional)') ?></span></label>
                    <textarea class="lk-input lk-textarea" id="lk-progress-comment" name="comment" rows="3" maxlength="2000" placeholder="<?= $lkA('Share progress, risks, or where you need help…') ?>"></textarea>
                </div>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-progress-submit" class="lk-btn lk-btn--primary" aria-label="<?= $lkA('Save progress') ?>" title="<?= $lkA('Save progress') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-progress-submit-label"><?= t('Save progress') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <?php /* ── 添加评论 ──────────────────────────────────────────────────── */ ?>
    <dialog id="lk-comment-dialog" class="lk-dialog" aria-labelledby="lk-comment-dialog-title">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-comment-o" aria-hidden="true"></i> <?= t('Card comment') ?></p>
                    <div class="lk-title-row">
                        <h2 class="lk-dialog-title" id="lk-comment-dialog-title"><?= t('Add comment') ?></h2>
                        <?= $lkTip([
                            t('Comments are added to the task native comment section and also appear on the task details page.'),
                            t('1–2000 characters; comments show the author and time.'),
                            t('You can add more comments on the task details page after posting.'),
                        ]) ?>
                    </div>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-comment-form" class="lk-form" data-form-kind="comment" method="post" action="<?= $lkE($lkUrl('add_comment')) ?>" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <input type="hidden" name="task_id" value="">
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-context-card">
                    <span class="lk-context-icon" aria-hidden="true"><i class="fa fa-comment-o"></i></span>
                    <div class="lk-context-body">
                        <p class="lk-context-label"><?= t('Comment on card') ?></p>
                        <p class="lk-context-value" id="lk-comment-task-title">—</p>
                    </div>
                    <span class="lk-context-side"><?= t('Existing') ?> <strong id="lk-comment-count">0</strong> <?= t('comments') ?></span>
                </div>
                <div class="lk-field">
                    <label class="lk-label" for="lk-comment-text"><?= t('Comment content') ?> <span class="lk-required" aria-hidden="true">*</span></label>
                    <textarea class="lk-input lk-textarea" id="lk-comment-text" name="comment" rows="4" maxlength="2000" required placeholder="<?= $lkA('Share progress, risks, or where you need help…') ?>" autofocus></textarea>
                </div>
                <p class="lk-comment-help-row">
                    <a class="lk-comment-detail-link" id="lk-comment-detail-link" href="#" target="_blank" rel="noopener" title="<?= $lkA('View task details in a new tab') ?>" aria-label="<?= $lkA('View task details in a new tab') ?>"><?= t('View task details') ?> <i class="fa fa-external-link" aria-hidden="true"></i></a>
                </p>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-comment-submit" class="lk-btn lk-btn--primary" aria-label="<?= $lkA('Post comment') ?>" title="<?= $lkA('Post comment') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-comment-submit-label"><?= t('Post comment') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <?php /* ── 通用确认（删除大任务 / 解除父子关系 / 大任务归档 / 卡片归档） ── */ ?>
    <dialog id="lk-confirm-dialog" class="lk-dialog lk-dialog--confirm" aria-labelledby="lk-confirm-title" aria-describedby="lk-confirm-message">
        <div class="lk-dialog-card">
            <header class="lk-dialog-head">
                <div class="lk-dialog-heading">
                    <p class="lk-dialog-kicker"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> <?= t('Please confirm') ?></p>
                    <h2 class="lk-dialog-title" id="lk-confirm-title"><?= t('Confirm action') ?></h2>
                </div>
                <button type="button" class="lk-icon-btn lk-dialog-close" data-action="close-dialog" aria-label="<?= $lkA('Close dialog') ?>" title="<?= $lkA('Close dialog') ?>">
                    <i class="fa fa-times" aria-hidden="true"></i>
                </button>
            </header>
            <form id="lk-confirm-form" class="lk-form" data-form-kind="confirm" method="post" action="" novalidate autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $lkE($lkCsrf) ?>">
                <span id="lk-confirm-fields" hidden></span>
                <div class="lk-form-error" role="alert" hidden>
                    <i class="fa fa-exclamation-triangle" aria-hidden="true"></i><span class="lk-form-error-text"></span>
                </div>
                <div class="lk-confirm-body">
                    <span class="lk-confirm-icon" id="lk-confirm-icon" aria-hidden="true"><i class="fa fa-trash-o"></i></span>
                    <p class="lk-confirm-message" id="lk-confirm-message"></p>
                </div>
                <p class="lk-confirm-note" id="lk-confirm-note" hidden></p>
                <footer class="lk-dialog-foot">
                    <button type="button" class="lk-btn lk-btn--ghost" data-action="close-dialog" autofocus aria-label="<?= $lkA('Cancel') ?>" title="<?= $lkA('Cancel') ?>"><?= t('Cancel') ?></button>
                    <button type="submit" id="lk-confirm-submit" class="lk-btn lk-btn--danger" aria-label="<?= $lkA('Confirm') ?>" title="<?= $lkA('Confirm') ?>">
                        <i class="fa fa-check" aria-hidden="true"></i><span class="lk-btn-label" id="lk-confirm-submit-label"><?= t('Confirm') ?></span>
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <div id="lk-toasts" class="lk-toasts" role="region" aria-label="<?= $lkA('Operation notifications') ?>" aria-live="polite" aria-atomic="false"></div>
    <div id="lk-live" class="lk-sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
</div>
