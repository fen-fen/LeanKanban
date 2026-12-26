<?php
/**
 * LeanKanban project view switcher tab.
 *
 * Hooked on template:project-header:view-switcher-before-task-list.
 * The markup is a plain <li><a> pair so both core Kanboard and Harbor's
 * ProjectTabs/MenuItems parser can read it (Harbor re-renders the item,
 * keeping the "active" class and the Font Awesome icon).
 */
// Highlight for every LeanKanban view (board show + archive history).
$lkTabActive = $this->app->checkMenuSelection('LeanKanbanController', '', 'LeanKanban');
?>
<li <?= $lkTabActive ?>>
    <?= $this->url->icon(
        'sitemap',
        t('Lean Kanban'),
        'LeanKanbanController',
        'show',
        ['project_id' => (int) $project['id'], 'plugin' => 'LeanKanban'],
        false,
        'lk-tab-link',
        t('Lean Kanban board')
    ) ?>
</li>
