<?php

namespace Kanboard\Plugin\LeanKanban\Schema;

use PDO;

/**
 * v1.2.0 data migration: copy the legacy plugin-owned parent/child links to
 * the native internal-link table (`task_has_links`).
 *
 * Each legacy relation becomes two native rows:
 *   parent --"is a parent of"--> child
 *   child  --"is a child of" --> parent
 *
 * The migration is idempotent: rows that already exist are skipped and the
 * legacy `lean_kanban_links` table is kept untouched as a backup. Other native
 * internal links (relates to, blocks, custom links, ...) are never touched.
 */
function migrate_lean_kanban_links_to_native(PDO $pdo): void
{
    $parentOfId = 0;
    $childOfId = 0;

    $linkTypes = $pdo->query('SELECT id, label, opposite_id FROM links')->fetchAll(PDO::FETCH_ASSOC);

    foreach ($linkTypes as $linkType) {
        $label = strtolower(trim((string) ($linkType['label'] ?? '')));

        if ($label === 'is a parent of') {
            $parentOfId = (int) $linkType['id'];
            if ($childOfId === 0 && ! empty($linkType['opposite_id'])) {
                $childOfId = (int) $linkType['opposite_id'];
            }
        } elseif ($label === 'is a child of') {
            $childOfId = (int) $linkType['id'];
            if ($parentOfId === 0 && ! empty($linkType['opposite_id'])) {
                $parentOfId = (int) $linkType['opposite_id'];
            }
        }
    }

    if ($parentOfId <= 0 || $childOfId <= 0) {
        // The built-in link types are missing (customised database): there is
        // no safe target to map the legacy links to.
        return;
    }

    // Only migrate relations where both tasks still exist in the same project.
    // (Legacy rows with a stale project_id are still migrated when both tasks
    // agree on their project.)
    $legacyLinks = $pdo->query('
        SELECT p.project_id AS project_id, l.parent_task_id AS parent_task_id, l.child_task_id AS child_task_id
        FROM lean_kanban_links l
        INNER JOIN tasks p ON p.id = l.parent_task_id
        INNER JOIN tasks c ON c.id = l.child_task_id AND c.project_id = p.project_id
        WHERE l.parent_task_id <> l.child_task_id
        ORDER BY l.id ASC
    ')->fetchAll(PDO::FETCH_ASSOC);

    $exists = $pdo->prepare('SELECT 1 FROM task_has_links WHERE link_id = ? AND task_id = ? AND opposite_task_id = ? LIMIT 1');
    $insert = $pdo->prepare('INSERT INTO task_has_links (link_id, task_id, opposite_task_id) VALUES (?, ?, ?)');

    foreach ($legacyLinks as $legacyLink) {
        $parentId = (int) $legacyLink['parent_task_id'];
        $childId = (int) $legacyLink['child_task_id'];

        if ($parentId <= 0 || $childId <= 0 || $parentId === $childId) {
            continue;
        }

        // parent -> child
        $exists->execute([$parentOfId, $parentId, $childId]);
        $hasParentRow = $exists->fetchColumn() !== false;
        $exists->closeCursor();

        if (! $hasParentRow) {
            $insert->execute([$parentOfId, $parentId, $childId]);
        }

        // child -> parent
        $exists->execute([$childOfId, $childId, $parentId]);
        $hasChildRow = $exists->fetchColumn() !== false;
        $exists->closeCursor();

        if (! $hasChildRow) {
            $insert->execute([$childOfId, $childId, $parentId]);
        }
    }
}
