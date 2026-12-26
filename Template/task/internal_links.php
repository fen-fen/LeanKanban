<?php
/**
 * LeanKanban override of `task_internal_link/show` (v1.2.0).
 *
 * 父子关系现在落在平台原生内部关联（is a parent of / is a child of）上；
 * 看板已有专门的父名条与子任务区，这里隐藏这两组重复行，其它自定义
 * 内部关联组仍按核心模板渲染。仅当原本只有这两组时才整块隐藏。
 */
$lkAllLinks = is_array($links ?? null) ? $links : [];
$lkHiddenKeys = ['is a parent of', 'is a child of'];
try {
    $lkHiddenKeys[] = (string) t('is a parent of');
    $lkHiddenKeys[] = (string) t('is a child of');
} catch (\Throwable $lkTranslateError) {
    // Fall back to raw labels only.
}
$lkHiddenKeys = array_values(array_unique($lkHiddenKeys));
$lkFilteredLinks = [];
foreach ($lkAllLinks as $lkLabel => $lkGroupedLinks) {
    $lkLabelString = (string) $lkLabel;
    if (in_array(strtolower(trim($lkLabelString)), $lkHiddenKeys, true) || in_array($lkLabelString, $lkHiddenKeys, true)) {
        continue;
    }
    $lkFilteredLinks[$lkLabel] = $lkGroupedLinks;
}

// Only parent/child rows → hide this duplicate section completely.
if ($lkAllLinks !== [] && $lkFilteredLinks === []) {
    return;
}
?>
<details class="accordion-section" <?= empty($lkFilteredLinks) ? '' : 'open' ?>>
    <summary class="accordion-title"><?= t('Internal links') ?></summary>
    <div class="accordion-content">
        <?= $this->render('task_internal_link/table', [
            'links' => $lkFilteredLinks,
            'task' => $task,
            'project' => $project,
            'editable' => $editable,
            'is_public' => $is_public ?? false,
        ]) ?>
    </div>
</details>
