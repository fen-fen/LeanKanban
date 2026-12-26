<?php

namespace Kanboard\Plugin\LeanKanban\Schema;

use PDO;

const VERSION = 3;

/**
 * Create the LeanKanban link table (MySQL / MariaDB).
 */
function version_1(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `lean_kanban_links` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `project_id` INT NOT NULL,
            `parent_task_id` INT NOT NULL,
            `child_task_id` INT NOT NULL,
            `created_at` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `lean_kanban_links_child_task_id_uq` (`child_task_id`),
            KEY `lean_kanban_links_project_parent_idx` (`project_id`, `parent_task_id`),
            CONSTRAINT `lean_kanban_links_project_fk` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
            CONSTRAINT `lean_kanban_links_parent_fk` FOREIGN KEY (`parent_task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
            CONSTRAINT `lean_kanban_links_child_fk` FOREIGN KEY (`child_task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB CHARSET=utf8
    ");
}

/**
 * v1.2.0: task progress overrides, lane archive metadata and the migration of
 * legacy links to the native internal-link table.
 */
function version_2(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `lean_kanban_task_progress` (
            `task_id` INT NOT NULL,
            `project_id` INT NOT NULL,
            `progress` INT NOT NULL DEFAULT 0,
            `updated_at` INT NOT NULL DEFAULT 0,
            `updated_by` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`task_id`),
            KEY `lean_kanban_task_progress_project_idx` (`project_id`),
            CONSTRAINT `lean_kanban_task_progress_task_fk` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
            CONSTRAINT `lean_kanban_task_progress_project_fk` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB CHARSET=utf8
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `lean_kanban_lane_archives` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `project_id` INT NOT NULL,
            `swimlane_id` INT NOT NULL,
            `archived_at` INT NOT NULL DEFAULT 0,
            `archived_by` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `lean_kanban_lane_archives_swimlane_uq` (`swimlane_id`),
            KEY `lean_kanban_lane_archives_project_idx` (`project_id`),
            CONSTRAINT `lean_kanban_lane_archives_project_fk` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
            CONSTRAINT `lean_kanban_lane_archives_swimlane_fk` FOREIGN KEY (`swimlane_id`) REFERENCES `swimlanes` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB CHARSET=utf8
    ");

    require_once __DIR__.'/Migration.php';
    migrate_lean_kanban_links_to_native($pdo);
}

/**
 * v1.2.4: per-card archive metadata (native tasks.is_active is the source of
 * truth for archived parent/child cards).
 */
function version_3(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `lean_kanban_card_archives` (
            `task_id` INT NOT NULL,
            `project_id` INT NOT NULL,
            `archived_at` INT NOT NULL DEFAULT 0,
            `archived_by` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`task_id`),
            KEY `lean_kanban_card_archives_project_idx` (`project_id`),
            CONSTRAINT `lean_kanban_card_archives_task_fk` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
            CONSTRAINT `lean_kanban_card_archives_project_fk` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB CHARSET=utf8
    ");
}
