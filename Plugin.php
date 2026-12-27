<?php

namespace Kanboard\Plugin\LeanKanban;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Translator;

/**
 * LeanKanban plugin.
 *
 * Adds a project-level "精益看板" view where swimlanes are big tasks, parent
 * cards are ordinary Kanboard tasks and child cards are linked through the
 * native internal links ("is a parent of" / "is a child of").
 */
class Plugin extends Base
{
    /**
     * Read actions open to project viewers. Everything else is denied to
     * viewers through the wildcard rule below, so a future action cannot
     * accidentally inherit the default PROJECT_VIEWER role.
     *
     * @var string[]
     */
    private const READ_ACTIONS = ['show', 'board', 'card', 'archive'];

    /**
     * Initialize the plugin.
     */
    public function initialize()
    {
        $this->projectAccessMap->add('LeanKanbanController', self::READ_ACTIONS, Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('LeanKanbanController', '*', Role::PROJECT_MEMBER);

        $this->hook->on('template:layout:css', [
            'template' => 'plugins/LeanKanban/Assets/css/lean-kanban.css',
        ]);

        $this->hook->on('template:layout:js', [
            'template' => 'plugins/LeanKanban/Assets/js/lean-kanban.js',
        ]);

        $this->template->hook->attach(
            'template:project-header:view-switcher-before-task-list',
            'LeanKanban:project_header/lean_tab'
        );

        // Task-detail template overrides (subtasks section, analytics and
        // internal links) provided by the plugin.
        $this->template->setTemplateOverride('subtask/show', 'LeanKanban:task/subtask_show');
        $this->template->setTemplateOverride('task/analytics', 'LeanKanban:task/analytics');
        $this->template->setTemplateOverride('task_internal_link/show', 'LeanKanban:task/internal_links');
    }

    /**
     * Load the LeanKanban translations after Kanboard has loaded its core
     * catalogue. English is always loaded as the fallback so unsupported
     * locales still get English copy; the current user's catalogue then
     * overlays it (for example Simplified Chinese).
     */
    public function onStartup()
    {
        Translator::load('en_US', __DIR__ . '/Locale');
        Translator::load($this->languageModel->getCurrentLanguage(), __DIR__ . '/Locale');
    }

    /**
     * Register the plugin model in the DI container as $container['leanKanbanModel'].
     *
     * @return array
     */
    public function getClasses()
    {
        return [
            'Plugin\LeanKanban\Model' => ['LeanKanbanModel'],
        ];
    }

    /**
     * Register the template helper as $container['helper']->getHelper('LeanKanbanHelper').
     *
     * @return array
     */
    public function getHelpers()
    {
        return [
            'Plugin\LeanKanban\Helper' => ['LeanKanbanHelper'],
        ];
    }

    /**
     * @return string
     */
    public function getPluginName()
    {
        return 'LeanKanban';
    }

    /**
     * @return string
     */
    public function getPluginDescription()
    {
        return t('Lean Kanban: horizontal swimlanes (big tasks) → parent cards → child cards; supports independent left/right movement, progress and comments, archive/restore (collapse/expand archived results per big task), archiving completed parent and child cards to the archive, administrator big-task deletion with cascading card removal, and time analytics that include child cards.');
    }

    /**
     * @return string
     */
    public function getPluginAuthor()
    {
        return 'LeanKanban';
    }

    /**
     * @return string
     */
    public function getPluginVersion()
    {
        return '1.3.3';
    }

    /**
     * @return string
     */
    public function getCompatibleVersion()
    {
        return '>=1.2.60';
    }

    /**
     * @return string
     */
    public function getPluginHomepage()
    {
        return 'https://github.com/fen-fen/LeanKanban';
    }

    /**
     * @return string
     */
    public function getPluginLicense()
    {
        return 'MIT';
    }
}
