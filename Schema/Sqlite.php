<?php

namespace Kanboard\Plugin\LeanKanban\Schema;

use PDO;

const VERSION = 3;

/**
 * Create the LeanKanban link table.
 *
 * The three foreign keys cascade on delete so that removing a task or a project
 * never leaves an orphan link behind. The model still validates and cleans
 * invalid links defensively.
 */
function version_1(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS "lean_kanban_links" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "project_id" INTEGER NOT NULL,
            "parent_task_id" INTEGER NOT NULL,
            "child_task_id" INTEGER NOT NULL,
            "created_at" INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY ("project_id") REFERENCES "projects" ("id") ON DELETE CASCADE,
            FOREIGN KEY ("parent_task_id") REFERENCES "tasks" ("id") ON DELETE CASCADE,
            FOREIGN KEY ("child_task_id") REFERENCES "tasks" ("id") ON DELETE CASCADE
        )
    ');

    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS "lean_kanban_links_child_task_id_uq" ON "lean_kanban_links" ("child_task_id")');
    $pdo->exec('CREATE INDEX IF NOT EXISTS "lean_kanban_links_project_parent_idx" ON "lean_kanban_links" ("project_id", "parent_task_id")');
}

/**
 * v1.2.0: task progress overrides, lane archive metadata and the migration of
 * legacy links to the native internal-link table.
 */
function version_2(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS "lean_kanban_task_progress" (
            "task_id" INTEGER PRIMARY KEY,
            "project_id" INTEGER NOT NULL,
            "progress" INTEGER NOT NULL DEFAULT 0,
            "updated_at" INTEGER NOT NULL DEFAULT 0,
            "updated_by" INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY ("task_id") REFERENCES "tasks" ("id") ON DELETE CASCADE,
            FOREIGN KEY ("project_id") REFERENCES "projects" ("id") ON DELETE CASCADE
        )
    ');

    $pdo->exec('CREATE INDEX IF NOT EXISTS "lean_kanban_task_progress_project_idx" ON "lean_kanban_task_progress" ("project_id")');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS "lean_kanban_lane_archives" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "project_id" INTEGER NOT NULL,
            "swimlane_id" INTEGER NOT NULL,
            "archived_at" INTEGER NOT NULL DEFAULT 0,
            "archived_by" INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY ("project_id") REFERENCES "projects" ("id") ON DELETE CASCADE,
            FOREIGN KEY ("swimlane_id") REFERENCES "swimlanes" ("id") ON DELETE CASCADE
        )
    ');

    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS "lean_kanban_lane_archives_swimlane_uq" ON "lean_kanban_lane_archives" ("swimlane_id")');
    $pdo->exec('CREATE INDEX IF NOT EXISTS "lean_kanban_lane_archives_project_idx" ON "lean_kanban_lane_archives" ("project_id")');

    require_once __DIR__.'/Migration.php';
    migrate_lean_kanban_links_to_native($pdo);
}

/**
 * v1.2.4: per-card archive metadata.
 *
 * The native `tasks.is_active` flag stays the source of truth for whether a
 * parent/child card is archived (0 = archived). This table only stores who
 * archived the card and when, mirroring lean_kanban_lane_archives. Rows are
 * deleted again when the card is restored, and cascade with the task/project.
 */
function version_3(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS "lean_kanban_card_archives" (
            "task_id" INTEGER PRIMARY KEY,
            "project_id" INTEGER NOT NULL,
            "archived_at" INTEGER NOT NULL DEFAULT 0,
            "archived_by" INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY ("task_id") REFERENCES "tasks" ("id") ON DELETE CASCADE,
            FOREIGN KEY ("project_id") REFERENCES "projects" ("id") ON DELETE CASCADE
        )
    ');

    $pdo->exec('CREATE INDEX IF NOT EXISTS "lean_kanban_card_archives_project_idx" ON "lean_kanban_card_archives" ("project_id")');
}
