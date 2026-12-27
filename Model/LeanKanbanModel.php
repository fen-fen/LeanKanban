<?php

namespace Kanboard\Plugin\LeanKanban\Model;

use Kanboard\Core\Base;
use Kanboard\Model\CommentModel;
use Kanboard\Model\SwimlaneModel;
use Kanboard\Model\TaskLinkModel;
use Kanboard\Model\TaskModel;

/**
 * Read model for the LeanKanban board.
 *
 * Parent/child relations live in the native internal-link table (`task_has_links`)
 * using the built-in "is a parent of" / "is a child of" link types. The legacy
 * `lean_kanban_links` table is only kept as a migration backup and is never read
 * or written anymore.
 *
 * A relation always connects a top-level parent card (a real Kanboard task
 * without a parent link) to a child card. Only one level of nesting is
 * supported: swimlane -> parent card -> child card.
 */
class LeanKanbanModel extends Base
{
    /**
     * Legacy link table (kept as backup, no longer read/written).
     *
     * @var string
     */
    const TABLE = 'lean_kanban_links';

    /**
     * Manual progress overrides.
     *
     * @var string
     */
    const PROGRESS_TABLE = 'lean_kanban_task_progress';

    /**
     * Archived-lane metadata (native swimlanes.is_active is the source of truth).
     *
     * @var string
     */
    const ARCHIVE_TABLE = 'lean_kanban_lane_archives';

    /**
     * Archived-card metadata (native tasks.is_active is the source of truth).
     *
     * @var string
     */
    const CARD_ARCHIVE_TABLE = 'lean_kanban_card_archives';

    /**
     * Built-in Kanboard internal-link labels used as parent/child relation.
     *
     * @var string
     */
    const RELATION_LABEL_PARENT = 'is a parent of';
    const RELATION_LABEL_CHILD = 'is a child of';

    /**
     * Number of lane accent colors (kept in sync with the frontend CSS).
     *
     * @var int
     */
    const ACCENT_COUNT = 6;

    /**
     * Cached native link ids: ['parent_of' => int, 'child_of' => int].
     *
     * @var array|null
     */
    private $relationLinkIds = null;

    /**
     * Per-request cache of MetaMagik custom field definitions by project id.
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    private $metaFieldCache = [];

    /**
     * Create a parent -> child relation using the native internal links.
     *
     * TaskLinkModel::create() writes both directions atomically
     * (parent "is a parent of" child + child "is a child of" parent).
     * Returns the new parent-side link id or false when the relation could not
     * be created. The caller is responsible for rolling back a freshly created
     * child task when this method returns false.
     *
     * @param  int $projectId
     * @param  int $parentTaskId
     * @param  int $childTaskId
     * @return int|false
     */
    public function createLink(int $projectId, int $parentTaskId, int $childTaskId)
    {
        $ids = $this->getRelationLinkIds();

        if ($ids['parent_of'] <= 0 || $ids['child_of'] <= 0) {
            $this->logger->error('LeanKanban: native parent/child link types are missing');
            return false;
        }

        if ($parentTaskId <= 0 || $childTaskId <= 0 || $parentTaskId === $childTaskId) {
            return false;
        }

        try {
            // Keep the "one parent per child" invariant of the legacy schema.
            $hasParent = $this->db->table(TaskLinkModel::TABLE)
                ->eq('link_id', $ids['parent_of'])
                ->eq('opposite_task_id', $childTaskId)
                ->exists();

            if ($hasParent) {
                return false;
            }

            $linkId = $this->taskLinkModel->create($parentTaskId, $childTaskId, $ids['parent_of']);

            if ($linkId === false || $linkId === null) {
                return false;
            }

            return (int) $linkId;
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to create native relation: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Fetch the relation where the given task is the child.
     *
     * Returns a legacy-compatible array shape:
     * id (native parent-side link id), project_id, parent_task_id,
     * child_task_id, created_at.
     *
     * @param  int $childTaskId
     * @return array|null
     */
    public function getLinkByChildId(int $childTaskId)
    {
        $ids = $this->getRelationLinkIds();

        if ($ids['parent_of'] <= 0) {
            return null;
        }

        try {
            $row = $this->db->table(TaskLinkModel::TABLE)
                ->columns(
                    TaskLinkModel::TABLE.'.id',
                    TaskLinkModel::TABLE.'.task_id AS parent_task_id',
                    TaskLinkModel::TABLE.'.opposite_task_id AS child_task_id'
                )
                ->eq(TaskLinkModel::TABLE.'.link_id', $ids['parent_of'])
                ->eq(TaskLinkModel::TABLE.'.opposite_task_id', $childTaskId)
                ->asc(TaskLinkModel::TABLE.'.id')
                ->findOne();
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to read native relation: '.$e->getMessage());
            return null;
        }

        if (empty($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'project_id' => (int) $this->taskFinderModel->getProjectId($childTaskId),
            'parent_task_id' => (int) $row['parent_task_id'],
            'child_task_id' => (int) $row['child_task_id'],
            'created_at' => 0,
        ];
    }

    /**
     * Return true when the given task is currently linked as a child card.
     *
     * @param  int $taskId
     * @return bool
     */
    public function isChild(int $taskId): bool
    {
        $ids = $this->getRelationLinkIds();

        if ($ids['parent_of'] <= 0) {
            return false;
        }

        try {
            return (bool) $this->db->table(TaskLinkModel::TABLE)
                ->eq('link_id', $ids['parent_of'])
                ->eq('opposite_task_id', $taskId)
                ->exists();
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to check child relation: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Remove the relation where the given task is the child.
     *
     * Both native rows (parent -> child and child -> parent) are removed through
     * TaskLinkModel::remove(). The task itself is never touched: after removing
     * the relation it becomes a top-level parent card in the same column.
     *
     * @param  int $childTaskId
     * @return bool True when at least one parent relation was removed
     */
    public function deleteLinkByChildId(int $childTaskId): bool
    {
        $ids = $this->getRelationLinkIds();

        if ($ids['parent_of'] <= 0) {
            return false;
        }

        try {
            $rows = $this->db->table(TaskLinkModel::TABLE)
                ->columns(
                    TaskLinkModel::TABLE.'.id',
                    TaskLinkModel::TABLE.'.task_id AS parent_task_id'
                )
                ->eq('link_id', $ids['parent_of'])
                ->eq('opposite_task_id', $childTaskId)
                ->asc('id')
                ->findAll();

            if (empty($rows)) {
                return false;
            }

            $removed = false;

            foreach ($rows as $row) {
                $rowId = (int) $row['id'];
                $parentId = (int) $row['parent_task_id'];
                $ok = false;

                try {
                    $ok = (bool) $this->taskLinkModel->remove($rowId);
                } catch (\Throwable $e) {
                    $this->logger->error('LeanKanban: native relation remove failed: '.$e->getMessage());
                }

                if ($ok) {
                    $removed = true;
                    continue;
                }

                // Fallback for a half-broken pair (one direction already gone):
                // remove both direction rows directly so unlink still succeeds.
                try {
                    $this->db->table(TaskLinkModel::TABLE)->eq('id', $rowId)->remove();

                    if ($ids['child_of'] > 0) {
                        $this->db->table(TaskLinkModel::TABLE)
                            ->eq('link_id', $ids['child_of'])
                            ->eq('task_id', $childTaskId)
                            ->eq('opposite_task_id', $parentId)
                            ->remove();
                    }

                    $removed = true;
                } catch (\Throwable $e) {
                    $this->logger->error('LeanKanban: native relation fallback remove failed: '.$e->getMessage());
                }
            }

            return $removed;
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to remove native relation: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Validated parent links for a project (child id => link), after cleaning
     * invalid native relation rows.
     *
     * @param  int $projectId
     * @return array
     */
    public function getValidLinksByChild(int $projectId): array
    {
        $taskIndex = [];

        try {
            $rows = $this->db->table(TaskModel::TABLE)
                ->columns('id', 'project_id')
                ->eq('project_id', $projectId)
                ->findAll();

            foreach ($rows as $row) {
                $taskIndex[(int) $row['id']] = $row;
            }
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to load project task index: '.$e->getMessage());
            return [];
        }

        return $this->loadValidLinks($projectId, $taskIndex);
    }

    /**
     * Build the complete board payload (pure read, may clean invalid links).
     *
     * @param  int $projectId
     * @return array
     */
    public function getBoardData(int $projectId): array
    {
        $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
        $activeLanes = $this->sortByPositionThenId(
            $this->swimlaneModel->getAllByStatus($projectId, SwimlaneModel::ACTIVE)
        );
        $allLanes = $this->swimlaneModel->getAll($projectId);

        $columnsById = [];
        foreach ($columns as $column) {
            $columnsById[(int) $column['id']] = $column;
        }

        $activeLanesById = [];
        foreach ($activeLanes as $lane) {
            $activeLanesById[(int) $lane['id']] = $lane;
        }

        $allLanesById = [];
        foreach ($allLanes as $lane) {
            $allLanesById[(int) $lane['id']] = $lane;
        }

        $allTaskRows = $this->getAllProjectTasks($projectId);
        $allTasksById = [];
        foreach ($allTaskRows as $row) {
            $allTasksById[(int) $row['id']] = $row;
        }

        // Parent/child relations come from the native task_has_links table.
        // Invalid native relation rows are cleaned best-effort.
        $linksByChild = $this->loadValidLinks($projectId, $allTasksById);

        // Board tasks = active tasks in an active lane and an existing project column.
        $boardRows = [];
        foreach ($allTaskRows as $row) {
            if (! $this->toBool($row['is_active'] ?? false)) {
                continue;
            }

            if (! isset($activeLanesById[(int) $row['swimlane_id']])
                || ! isset($columnsById[(int) $row['column_id']])) {
                continue;
            }

            $boardRows[] = $row;
        }

        $taskIds = [];
        foreach ($boardRows as $row) {
            $taskIds[] = (int) $row['id'];
        }

        $tagsByTask = $this->loadTags($taskIds);
        $progressByTask = $this->getProgressForTasks($projectId, $boardRows);
        $commentsByTask = $this->getCommentCounts($taskIds);
        $metaFields = $this->getCardMetaFields($projectId);
        $metaValuesByTask = $this->getCardMetaValues($taskIds);

        $boardTasks = [];
        foreach ($boardRows as $row) {
            $taskId = (int) $row['id'];
            $boardTasks[] = $this->normalizeTask(
                $row,
                isset($tagsByTask[$taskId]) ? $tagsByTask[$taskId] : [],
                isset($progressByTask[$taskId]) ? $progressByTask[$taskId] : [],
                isset($commentsByTask[$taskId]) ? (int) $commentsByTask[$taskId] : 0,
                isset($metaValuesByTask[$taskId]) ? $metaValuesByTask[$taskId] : [],
                $metaFields
            );
        }
        $boardTasks = $this->sortByPositionThenId($boardTasks);

        // The "done" column set is made of every column sharing the highest position.
        $doneColumnIds = $this->getDoneColumnIds($columns);

        // Archive eligibility and cascade-delete warnings are based on every
        // task of the lane (including closed tasks): a big task can only be
        // archived once all of its active cards have reached a done column,
        // and deleting the lane deletes both active and closed cards.
        $laneArchivePending = [];
        $laneArchiveTotal = [];
        $laneArchiveClosed = [];
        foreach ($allTaskRows as $archiveRow) {
            $archiveLaneId = (int) ($archiveRow['swimlane_id'] ?? 0);

            if (! isset($activeLanesById[$archiveLaneId])) {
                continue;
            }

            $laneArchiveTotal[$archiveLaneId] = ($laneArchiveTotal[$archiveLaneId] ?? 0) + 1;
            $archiveRowActive = $this->toBool($archiveRow['is_active'] ?? false);
            $archiveRowDone = isset($doneColumnIds[(int) ($archiveRow['column_id'] ?? 0)]);

            if (! $archiveRowActive) {
                $laneArchiveClosed[$archiveLaneId] = ($laneArchiveClosed[$archiveLaneId] ?? 0) + 1;
            }

            if ($archiveRowActive && ! $archiveRowDone) {
                $laneArchivePending[$archiveLaneId] = ($laneArchivePending[$archiveLaneId] ?? 0) + 1;
            }
        }

        $tasksByLaneColumn = [];
        $childrenTotalByLaneParent = [];
        $laneTotals = [];

        foreach ($boardTasks as $task) {
            $laneId = (int) $task['swimlane_id'];
            $columnId = (int) $task['column_id'];

            $tasksByLaneColumn[$laneId][$columnId][] = $task;

            if (! isset($laneTotals[$laneId])) {
                $laneTotals[$laneId] = ['parents' => 0, 'children' => 0, 'cards' => 0, 'done' => 0];
            }

            $laneTotals[$laneId]['cards']++;

            $link = isset($linksByChild[(int) $task['id']]) ? $linksByChild[(int) $task['id']] : null;

            if ($link !== null) {
                $laneTotals[$laneId]['children']++;
                $parentId = (int) $link['parent_task_id'];
                if (! isset($childrenTotalByLaneParent[$laneId][$parentId])) {
                    $childrenTotalByLaneParent[$laneId][$parentId] = 0;
                }
                $childrenTotalByLaneParent[$laneId][$parentId]++;
            } else {
                $laneTotals[$laneId]['parents']++;
            }

            if (isset($doneColumnIds[$columnId])) {
                $laneTotals[$laneId]['done']++;
            }
        }

        $lanes = [];
        $summary = [
            'lanes' => count($activeLanes),
            'parents' => 0,
            'children' => 0,
            'cards' => 0,
            'done' => 0,
            'percent' => 0,
        ];

        foreach ($activeLanes as $laneIndex => $laneRow) {
            $laneId = (int) $laneRow['id'];
            $laneChildrenTotal = isset($childrenTotalByLaneParent[$laneId])
                ? $childrenTotalByLaneParent[$laneId]
                : [];

            $laneColumns = [];

            foreach ($columns as $column) {
                $columnId = (int) $column['id'];
                $tasks = isset($tasksByLaneColumn[$laneId][$columnId])
                    ? $tasksByLaneColumn[$laneId][$columnId]
                    : [];

                $units = $this->buildUnits(
                    $tasks,
                    $laneRow,
                    $column,
                    $allTasksById,
                    $linksByChild,
                    $columnsById,
                    $allLanesById,
                    $laneChildrenTotal
                );

                $laneColumns[] = [
                    'id' => $columnId,
                    'title' => (string) $column['title'],
                    'position' => (int) $column['position'],
                    'card_count' => count($tasks),
                    'units' => $units,
                ];
            }

            $totals = isset($laneTotals[$laneId])
                ? $laneTotals[$laneId]
                : ['parents' => 0, 'children' => 0, 'cards' => 0, 'done' => 0];

            $percent = $totals['cards'] > 0
                ? (int) round($totals['done'] * 100 / $totals['cards'])
                : 0;

            $lanes[] = [
                'id' => $laneId,
                'name' => (string) $laneRow['name'],
                'description' => (string) ($laneRow['description'] ?? ''),
                'position' => (int) $laneRow['position'],
                'accent' => $laneIndex % self::ACCENT_COUNT,
                'pending_cards' => (int) ($laneArchivePending[$laneId] ?? 0),
                'all_cards' => (int) ($laneArchiveTotal[$laneId] ?? $totals['cards']),
                'closed_cards' => (int) ($laneArchiveClosed[$laneId] ?? 0),
                'archive_eligible' => (
                    ($laneArchiveTotal[$laneId] ?? 0) > 0
                    && (int) ($laneArchivePending[$laneId] ?? 0) === 0
                ),
                'stats' => [
                    'parent_cards' => (int) $totals['parents'],
                    'child_cards' => (int) $totals['children'],
                    'total_cards' => (int) $totals['cards'],
                    'done_cards' => (int) $totals['done'],
                    'percent' => $percent,
                ],
                'columns' => $laneColumns,
            ];

            $summary['parents'] += (int) $totals['parents'];
            $summary['children'] += (int) $totals['children'];
            $summary['cards'] += (int) $totals['cards'];
            $summary['done'] += (int) $totals['done'];
        }

        $summary['percent'] = $summary['cards'] > 0
            ? (int) round($summary['done'] * 100 / $summary['cards'])
            : 0;

        $flatColumns = [];
        foreach ($columns as $column) {
            $flatColumns[] = [
                'id' => (int) $column['id'],
                'title' => (string) $column['title'],
                'position' => (int) $column['position'],
            ];
        }

        return [
            'project_id' => $projectId,
            'columns' => $flatColumns,
            'lanes' => $lanes,
            'summary' => $summary,
            'archive_count' => $this->getArchivedLaneCount($projectId),
            'card_archive_count' => (int) array_sum($laneArchiveClosed),
            'meta_fields' => $metaFields,
        ];
    }

    /**
     * Lightweight render context for the single-card refresh endpoint.
     *
     * Ordinary card edits/creates may refresh only the affected card fragment.
     * Board, lane and column aggregates intentionally stay untouched until the
     * next full board read; this method therefore loads only the target task
     * and the immediate context the card partial needs.
     *
     * @param  int $projectId
     * @param  int $taskId
     * @return array{task:array,kind:string,parent_id:int,parent_title:string,children_total:int,columns:array,meta_fields:array}|null
     */
    public function getCardRefreshData(int $projectId, int $taskId): ?array
    {
        if ($projectId <= 0 || $taskId <= 0) {
            return null;
        }

        try {
            $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
            $columnsById = [];
            $columnIds = [];
            foreach ($columns as $column) {
                $columnId = (int) ($column['id'] ?? 0);
                if ($columnId > 0) {
                    $columnsById[$columnId] = true;
                    $columnIds[] = $columnId;
                }
            }

            $row = $this->taskFinderModel->getExtendedQuery()
                ->eq(TaskModel::TABLE.'.project_id', $projectId)
                ->eq(TaskModel::TABLE.'.id', $taskId)
                ->findOne();
            if (empty($row) || ! $this->toBool($row['is_active'] ?? false)) {
                return null;
            }

            $columnId = (int) ($row['column_id'] ?? 0);
            $laneId = (int) ($row['swimlane_id'] ?? 0);
            if (! isset($columnsById[$columnId]) || $laneId <= 0) {
                return null;
            }

            $lane = $this->swimlaneModel->getById($laneId);
            if (empty($lane)
                || (int) ($lane['project_id'] ?? 0) !== $projectId
                || ! $this->toBool($lane['is_active'] ?? false)
            ) {
                return null;
            }

            $kind = 'parent';
            $parentId = $taskId;
            $parentTitle = (string) ($row['title'] ?? '');
            $childrenTotal = 0;

            $link = $this->getLinkByChildId($taskId);
            if (! empty($link) && (int) ($link['project_id'] ?? 0) === $projectId) {
                $parentId = (int) ($link['parent_task_id'] ?? 0);
                $parent = $parentId > 0 ? $this->taskFinderModel->getById($parentId) : null;
                if (empty($parent)
                    || (int) ($parent['project_id'] ?? 0) !== $projectId
                    || $this->isChild($parentId)
                ) {
                    // The full board would clean/reclassify an invalid relation.
                    // Fall back to that authoritative path instead of guessing.
                    return null;
                }
                $kind = 'child';
                $parentTitle = (string) ($parent['title'] ?? '');
            } elseif ($this->isChild($taskId)) {
                return null;
            } else {
                $childrenTotal = $this->countActiveBoardChildren(
                    $projectId,
                    $taskId,
                    $laneId,
                    $columnIds
                );
            }

            $taskIds = [$taskId];
            $tagsByTask = $this->loadTags($taskIds);
            $progressByTask = $this->getProgressForTasks($projectId, [$row]);
            $commentsByTask = $this->getCommentCounts($taskIds);
            $metaFields = $this->getCardMetaFields($projectId);
            $metaValuesByTask = $this->getCardMetaValues($taskIds);

            $task = $this->normalizeTask(
                $row,
                isset($tagsByTask[$taskId]) ? $tagsByTask[$taskId] : [],
                isset($progressByTask[$taskId]) ? $progressByTask[$taskId] : [],
                isset($commentsByTask[$taskId]) ? (int) $commentsByTask[$taskId] : 0,
                isset($metaValuesByTask[$taskId]) ? $metaValuesByTask[$taskId] : [],
                $metaFields
            );

            $flatColumns = [];
            foreach ($columns as $column) {
                $flatColumns[] = [
                    'id' => (int) ($column['id'] ?? 0),
                    'title' => (string) ($column['title'] ?? ''),
                    'position' => (int) ($column['position'] ?? 0),
                ];
            }

            return [
                'task' => $task,
                'kind' => $kind,
                'parent_id' => $parentId,
                'parent_title' => $parentTitle,
                'children_total' => $childrenTotal,
                'columns' => $flatColumns,
                'meta_fields' => $metaFields,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to load card refresh data: '.$e->getMessage());
            return null;
        }
    }

    /**
     * Count active board child cards of a parent in one swimlane.
     *
     * This mirrors the "Child cards: N" chip on the full board (same swimlane,
     * active task, existing project column). Rare invalid native-link rows are
     * handled by the full board's link cleanup; an ordinary successful create
     * always produces a valid relation.
     *
     * @param  int   $projectId
     * @param  int   $parentId
     * @param  int   $laneId
     * @param  int[] $columnIds
     * @return int
     */
    private function countActiveBoardChildren(int $projectId, int $parentId, int $laneId, array $columnIds): int
    {
        if ($parentId <= 0 || $laneId <= 0 || $columnIds === []) {
            return 0;
        }

        $ids = $this->getRelationLinkIds();
        if ($ids['parent_of'] <= 0) {
            return 0;
        }

        $links = $this->db->table(TaskLinkModel::TABLE)
            ->columns('opposite_task_id')
            ->eq('link_id', $ids['parent_of'])
            ->eq('task_id', $parentId)
            ->findAll();

        $childIds = [];
        foreach ((array) $links as $link) {
            $childId = (int) ($link['opposite_task_id'] ?? 0);
            if ($childId > 0) {
                $childIds[$childId] = $childId;
            }
        }
        if ($childIds === []) {
            return 0;
        }

        $rows = $this->db->table(TaskModel::TABLE)
            ->columns('id')
            ->eq('project_id', $projectId)
            ->eq('swimlane_id', $laneId)
            ->eq('is_active', 1)
            ->in('id', array_values($childIds))
            ->in('column_id', array_values($columnIds))
            ->findAll();

        $counted = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $counted[$id] = true;
            }
        }

        return count($counted);
    }

    /**
     * MetaMagik custom field definitions available to this project's cards.
     *
     * The MetaMagik plugin owns the `metadata_types` table. It is optional:
     * when the plugin is not installed (or the table is unavailable) the board
     * simply renders no custom fields. Definitions from MetaMagik's "Global"
     * scope (attached_to = 0) and the current project are included, matching
     * the plugin's own getAllInScope() selection.
     *
     * @param  int $projectId
     * @return array<int, array<string, mixed>>
     */
    public function getCardMetaFields(int $projectId): array
    {
        $projectId = max(0, $projectId);
        if (array_key_exists($projectId, $this->metaFieldCache)) {
            return $this->metaFieldCache[$projectId];
        }

        $this->metaFieldCache[$projectId] = [];

        try {
            $rows = $this->db->table('metadata_types')
                ->beginOr()
                ->eq('attached_to', 0)
                ->eq('attached_to', $projectId)
                ->closeOr()
                ->asc('column_number')
                ->asc('position')
                ->asc('id')
                ->findAll();
        } catch (\Throwable $e) {
            // MetaMagik is optional; no table means no custom fields.
            $this->logger->debug('LeanKanban: MetaMagik custom fields unavailable: '.$e->getMessage());
            return [];
        }

        if (! is_array($rows)) {
            return [];
        }

        $allowedTypes = [
            'text', 'textarea', 'number', 'date', 'list', 'radio',
            'check', 'users', 'table', 'columneqcriteria',
        ];
        $fields = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $key = trim((string) ($row['human_name'] ?? ''));
            if ($key === '') {
                continue;
            }

            $type = strtolower(trim((string) ($row['data_type'] ?? '')));
            if (! in_array($type, $allowedTypes, true)) {
                $type = 'text';
            }

            $label = trim((string) ($row['beauty_name'] ?? ''));
            if ($label === '') {
                $label = trim((string) (preg_replace('/_/', ' ', $key) ?? $key));
            }
            if ($label === '') {
                $label = $key;
            }

            $options = (string) ($row['options'] ?? '');
            $fields[] = [
                'key' => $key,
                'label' => $label,
                'data_type' => $type,
                'is_required' => ! empty($row['is_required']),
                'options' => $options,
                'choices' => $this->buildCardMetaChoices($type, $options),
            ];
        }

        $this->metaFieldCache[$projectId] = $fields;

        return $fields;
    }

    /**
     * MetaMagik values for a set of tasks, grouped by task id.
     *
     * Only the values whose metadata name matches one of the configured field
     * keys are used by normalizeTask(); extra metadata added from the native
     * task sidebar does not leak onto the card.
     *
     * @param  int[] $taskIds
     * @return array<int, array<string, string>>
     */
    public function getCardMetaValues(array $taskIds): array
    {
        $ids = [];
        foreach ($taskIds as $taskId) {
            $taskId = (int) $taskId;
            if ($taskId > 0) {
                $ids[$taskId] = $taskId;
            }
        }

        if ($ids === []) {
            return [];
        }

        try {
            $rows = $this->db->table('task_has_metadata')
                ->in('task_id', array_values($ids))
                ->findAll();
        } catch (\Throwable $e) {
            $this->logger->debug('LeanKanban: task metadata unavailable: '.$e->getMessage());
            return [];
        }

        $values = [];
        foreach ((array) $rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $taskId = (int) ($row['task_id'] ?? 0);
            $name = (string) ($row['name'] ?? '');
            if ($taskId > 0 && $name !== '') {
                $values[$taskId][$name] = (string) ($row['value'] ?? '');
            }
        }

        return $values;
    }

    /**
     * Persist MetaMagik custom field values for one task via the core task
     * metadata model (the same table and format the plugin uses).
     *
     * @param  int                 $taskId
     * @param  array<string,string> $values Field key => value
     * @return bool
     */
    public function saveCardMetaValues(int $taskId, array $values): bool
    {
        if ($taskId <= 0 || $values === []) {
            return $taskId > 0;
        }

        try {
            return (bool) $this->taskMetadataModel->save($taskId, $values);
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to save card custom fields: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Resolve the selectable choices of one MetaMagik field.
     *
     * Choice arrays are ordered lists of ['value' => string, 'label' => string]
     * so numeric-looking values never become PHP array keys with type surprises.
     *
     * @param  string $dataType
     * @param  string $options
     * @return array<int, array{value:string,label:string}>
     */
    private function buildCardMetaChoices(string $dataType, string $options): array
    {
        $map = [];
        $add = static function ($value, $label = null) use (&$map): void {
            $value = trim((string) $value);
            if ($value === '') {
                return;
            }
            $label = $label === null ? $value : trim((string) $label);
            if ($label === '') {
                $label = $value;
            }
            if (! array_key_exists($value, $map)) {
                $map[$value] = $label;
            }
        };

        try {
            if (in_array($dataType, ['list', 'radio', 'check'], true)) {
                foreach (explode(',', $options) as $option) {
                    $add($option);
                }
            } elseif ($dataType === 'users') {
                $users = $this->userModel->getActiveUsersList(false);
                foreach ((array) $users as $userName) {
                    $add((string) $userName);
                }
            } elseif ($dataType === 'table') {
                $parts = array_map('trim', explode(',', $options));
                if (count($parts) >= 3
                    && $this->isSafeMetaIdentifier($parts[0])
                    && $this->isSafeMetaIdentifier($parts[1])
                    && $this->isSafeMetaIdentifier($parts[2])
                ) {
                    // MetaMagik's kvlist stores the value column in the task
                    // metadata (its form maps value-column => key-column).
                    // Keep that stored-value convention so existing values
                    // remain editable here and on the native task page.
                    $rows = $this->db->table($parts[0])
                        ->columns($parts[1], $parts[2])
                        ->findAll();
                    foreach ((array) $rows as $row) {
                        $add((string) ($row[$parts[2]] ?? ''));
                    }
                }
            } elseif ($dataType === 'columneqcriteria') {
                $parts = array_map('trim', explode(',', $options));
                if (count($parts) >= 4
                    && $this->isSafeMetaIdentifier($parts[0])
                    && $this->isSafeMetaIdentifier($parts[1])
                    && $this->isSafeMetaIdentifier($parts[3])
                ) {
                    $rows = $this->db->table($parts[0])
                        ->eq($parts[1], $parts[2])
                        ->findAllByColumn($parts[3]);
                    foreach ((array) $rows as $rowValue) {
                        $add((string) $rowValue);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->debug('LeanKanban: unable to load MetaMagik field choices: '.$e->getMessage());
            $map = [];
        }

        $choices = [];
        foreach ($map as $value => $label) {
            $choices[] = ['value' => (string) $value, 'label' => (string) $label];
        }

        return $choices;
    }

    /**
     * MetaMagik field options may point at arbitrary DB tables/columns. Only
     * simple identifiers are accepted before they are used in a query builder.
     *
     * @param  string $identifier
     * @return bool
     */
    private function isSafeMetaIdentifier(string $identifier): bool
    {
        return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier);
    }

    /**
     * Number of archived (inactive) lanes of the project.
     *
     * @param  int $projectId
     * @return int
     */
    public function getArchivedLaneCount(int $projectId): int
    {
        try {
            $lanes = $this->swimlaneModel->getAllByStatus($projectId, SwimlaneModel::INACTIVE);
            return is_array($lanes) ? count($lanes) : 0;
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to count archived lanes: '.$e->getMessage());
            return 0;
        }
    }

    /**
     * Whether a lane is ready to be archived.
     *
     * An archived big task means "all completed": every active card must be in
     * a done column. Closed cards count as completed. Empty lanes are not
     * archivable (they should be deleted instead).
     *
     * @param  int $projectId
     * @param  int $swimlaneId
     * @return array ['total_cards','done_cards','closed_cards','pending_cards','eligible']
     */
    public function getLaneArchiveEligibility(int $projectId, int $swimlaneId): array
    {
        $result = [
            'total_cards' => 0,
            'done_cards' => 0,
            'closed_cards' => 0,
            'pending_cards' => 0,
            'eligible' => false,
        ];

        try {
            $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
            $doneColumnIds = $this->getDoneColumnIds($columns);

            $rows = $this->db->table(TaskModel::TABLE)
                ->columns('id', 'column_id', 'is_active')
                ->eq('project_id', $projectId)
                ->eq('swimlane_id', $swimlaneId)
                ->findAll();

            foreach ($rows as $row) {
                $result['total_cards']++;
                $isActive = $this->toBool($row['is_active'] ?? false);
                $isDone = isset($doneColumnIds[(int) ($row['column_id'] ?? 0)]);

                if (! $isActive) {
                    $result['closed_cards']++;
                } elseif ($isDone) {
                    $result['done_cards']++;
                } else {
                    $result['pending_cards']++;
                }
            }

            $result['eligible'] = $result['total_cards'] > 0 && $result['pending_cards'] === 0;
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to check archive eligibility: '.$e->getMessage());
        }

        return $result;
    }

    /**
     * Whether an active parent/child card is ready to be archived.
     *
     * A card can be archived only while it is still active, its big task
     * (swimlane) is active, and it currently sits in a done column (the same
     * "done" set as the big-task archive eligibility: every column sharing the
     * highest position). Both parent cards and child cards are eligible.
     * Archiving a parent card never archives its active child cards.
     *
     * @param  int $projectId
     * @param  int $taskId
     * @return array ['exists','eligible','reason','is_active','lane_active',
     *                'column_id','column_title','card_kind']
     */
    public function getCardArchiveEligibility(int $projectId, int $taskId): array
    {
        $result = [
            'exists' => false,
            'eligible' => false,
            'reason' => 'not_found',
            'is_active' => false,
            'lane_active' => false,
            'column_id' => 0,
            'column_title' => '',
            'card_kind' => '',
        ];

        try {
            $task = $this->db->table(TaskModel::TABLE)
                ->columns('id', 'swimlane_id', 'column_id', 'is_active')
                ->eq('id', $taskId)
                ->eq('project_id', $projectId)
                ->findOne();

            if (empty($task)) {
                return $result;
            }

            $result['exists'] = true;
            $result['is_active'] = $this->toBool($task['is_active'] ?? false);
            $result['column_id'] = (int) ($task['column_id'] ?? 0);

            if (! $result['is_active']) {
                $result['reason'] = 'archived';
                return $result;
            }

            $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
            $columnsById = [];
            foreach ($columns as $column) {
                $columnsById[(int) $column['id']] = $column;
            }

            if (isset($columnsById[$result['column_id']])) {
                $result['column_title'] = (string) $columnsById[$result['column_id']]['title'];
            }

            $lane = $this->swimlaneModel->getById((int) ($task['swimlane_id'] ?? 0));
            $result['lane_active'] = ! empty($lane)
                && (int) ($lane['project_id'] ?? 0) === $projectId
                && $this->toBool($lane['is_active'] ?? false);

            if (! $result['lane_active']) {
                $result['reason'] = 'lane_archived';
                return $result;
            }

            $doneColumnIds = $this->getDoneColumnIds($columns);
            if (! isset($doneColumnIds[$result['column_id']])) {
                $result['reason'] = 'not_done';
                return $result;
            }

            $result['card_kind'] = $this->isChild($taskId) ? 'child' : 'parent';
            $result['eligible'] = true;
            $result['reason'] = '';
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to check card archive eligibility: '.$e->getMessage());
        }

        return $result;
    }

    /**
     * Archive one completed parent/child card.
     *
     * Native task status (tasks.is_active=0, date_completed=now) stays the
     * source of truth; the task row, its column/position, links, progress and
     * comments are untouched. A plugin metadata row records who archived it
     * and when (mirroring the big-task archive metadata). Returns false when
     * the card is not eligible or the transaction fails.
     *
     * @param  int $projectId
     * @param  int $taskId
     * @param  int $userId
     * @return bool
     */
    public function archiveCard(int $projectId, int $taskId, int $userId = 0): bool
    {
        $eligibility = $this->getCardArchiveEligibility($projectId, $taskId);

        if (empty($eligibility['eligible'])) {
            return false;
        }

        try {
            $this->db->startTransaction();

            if (! $this->taskStatusModel->close($taskId)) {
                $this->db->cancelTransaction();
                return false;
            }

            $now = time();
            $existing = $this->db->table(self::CARD_ARCHIVE_TABLE)->eq('task_id', $taskId)->findOne();

            if (! empty($existing)) {
                $saved = $this->db->table(self::CARD_ARCHIVE_TABLE)
                    ->eq('task_id', $taskId)
                    ->update([
                        'project_id' => $projectId,
                        'archived_at' => $now,
                        'archived_by' => $userId,
                    ]);
            } else {
                $saved = $this->db->table(self::CARD_ARCHIVE_TABLE)->persist([
                    'task_id' => $taskId,
                    'project_id' => $projectId,
                    'archived_at' => $now,
                    'archived_by' => $userId,
                ]);
            }

            if ($saved === false) {
                $this->db->cancelTransaction();
                return false;
            }

            $this->db->closeTransaction();
            return true;
        } catch (\Throwable $e) {
            try {
                $this->db->cancelTransaction();
            } catch (\Throwable $ignored) {
            }
            $this->logger->error('LeanKanban: unable to archive card: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Restore an archived parent/child card.
     *
     * The card returns to the column/position it had when it was archived
     * (native open + metadata removed). A card of an archived big task cannot
     * be restored individually: restore the big task first. Calling it for an
     * already active card is a no-op that also clears stale metadata.
     *
     * @param  int $projectId
     * @param  int $taskId
     * @return bool
     */
    public function restoreCard(int $projectId, int $taskId): bool
    {
        try {
            $task = $this->db->table(TaskModel::TABLE)
                ->columns('id', 'project_id', 'swimlane_id', 'is_active')
                ->eq('id', $taskId)
                ->eq('project_id', $projectId)
                ->findOne();

            if (empty($task)) {
                return false;
            }

            if ($this->toBool($task['is_active'] ?? false)) {
                try {
                    $this->db->table(self::CARD_ARCHIVE_TABLE)->eq('task_id', $taskId)->remove();
                } catch (\Throwable $ignored) {
                }
                return true;
            }

            $lane = $this->swimlaneModel->getById((int) ($task['swimlane_id'] ?? 0));
            if (empty($lane)
                || (int) ($lane['project_id'] ?? 0) !== $projectId
                || ! $this->toBool($lane['is_active'] ?? false)
            ) {
                return false;
            }

            $this->db->startTransaction();

            if (! $this->taskStatusModel->open($taskId)) {
                $this->db->cancelTransaction();
                return false;
            }

            $this->db->table(self::CARD_ARCHIVE_TABLE)->eq('task_id', $taskId)->remove();
            $this->db->closeTransaction();

            return true;
        } catch (\Throwable $e) {
            try {
                $this->db->cancelTransaction();
            } catch (\Throwable $ignored) {
            }
            $this->logger->error('LeanKanban: unable to restore card: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Cards archived from active big tasks, grouped by big task.
     *
     * Only cards of ACTIVE lanes are listed here: cards of an archived big task
     * are already part of that big task's deliverables on the archive page.
     * Both natively closed cards (is_active=0) and cards archived through
     * archiveCard() are included; the plugin metadata only supplies the
     * operator/time when it is present (otherwise date_completed is used).
     *
     * @param  int $projectId
     * @return array ['lanes'=>[...], 'totals'=>['cards','parents','children']]
     */
    public function getArchivedCardData(int $projectId): array
    {
        $result = [
            'lanes' => [],
            'totals' => ['cards' => 0, 'parents' => 0, 'children' => 0],
        ];

        try {
            $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
            $activeLanes = $this->sortByPositionThenId(
                $this->swimlaneModel->getAllByStatus($projectId, SwimlaneModel::ACTIVE)
            );
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to load archived cards: '.$e->getMessage());
            return $result;
        }

        if (empty($activeLanes)) {
            return $result;
        }

        $columnsById = [];
        foreach ($columns as $column) {
            $columnsById[(int) $column['id']] = $column;
        }

        $activeLanesById = [];
        foreach ($activeLanes as $lane) {
            $activeLanesById[(int) $lane['id']] = $lane;
        }

        $allTaskRows = $this->getAllProjectTasks($projectId);
        $allTasksById = [];
        foreach ($allTaskRows as $row) {
            $allTasksById[(int) $row['id']] = $row;
        }

        $linksByChild = $this->loadValidLinks($projectId, $allTasksById);
        $archivedRows = [];

        foreach ($allTaskRows as $row) {
            if ($this->toBool($row['is_active'] ?? false)) {
                continue;
            }

            if (! isset($activeLanesById[(int) ($row['swimlane_id'] ?? 0)])) {
                continue;
            }

            $archivedRows[] = $row;
        }

        if (empty($archivedRows)) {
            return $result;
        }

        $taskIds = [];
        foreach ($archivedRows as $row) {
            $taskIds[] = (int) $row['id'];
        }

        $progressByTask = $this->getProgressForTasks($projectId, $archivedRows);
        $commentCounts = $this->getCommentCounts($taskIds);
        $archiveMeta = $this->loadCardArchiveMeta($taskIds);

        $rowsByLane = [];
        foreach ($archivedRows as $row) {
            $rowsByLane[(int) $row['swimlane_id']][] = $row;
        }

        foreach ($activeLanes as $laneIndex => $laneRow) {
            $laneId = (int) $laneRow['id'];
            if (empty($rowsByLane[$laneId])) {
                continue;
            }

            $laneRows = $rowsByLane[$laneId];
            usort($laneRows, static function (array $a, array $b): int {
                $time = ((int) ($b['date_completed'] ?? 0)) <=> ((int) ($a['date_completed'] ?? 0));

                if ($time !== 0) {
                    return $time;
                }

                return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
            });

            $cards = [];
            $parents = 0;
            $children = 0;

            foreach ($laneRows as $row) {
                $taskId = (int) $row['id'];
                $columnId = (int) ($row['column_id'] ?? 0);
                $link = isset($linksByChild[$taskId]) ? $linksByChild[$taskId] : null;
                $parentId = $link !== null ? (int) $link['parent_task_id'] : null;
                $parentTitle = '';

                if ($parentId !== null && isset($allTasksById[$parentId])) {
                    $parentTitle = (string) ($allTasksById[$parentId]['title'] ?? '');
                }

                $meta = isset($archiveMeta[$taskId]) ? $archiveMeta[$taskId] : null;
                $archivedAt = $meta !== null ? (int) ($meta['archived_at'] ?? 0) : 0;
                if ($archivedAt <= 0) {
                    $archivedAt = (int) ($row['date_completed'] ?? 0);
                }
                $archivedBy = $meta !== null ? (int) ($meta['archived_by'] ?? 0) : 0;

                $cards[] = [
                    'id' => $taskId,
                    'title' => (string) ($row['title'] ?? ''),
                    'description' => (string) ($row['description'] ?? ''),
                    'kind' => $parentId !== null ? 'child' : 'parent',
                    'parent_id' => $parentId,
                    'parent_title' => $parentTitle,
                    'column_id' => $columnId,
                    'column_name' => isset($columnsById[$columnId])
                        ? (string) $columnsById[$columnId]['title']
                        : (string) ($row['column_name'] ?? ''),
                    'archived_at' => $archivedAt,
                    'archived_by_name' => $this->getUserDisplayName($archivedBy),
                    'progress' => isset($progressByTask[$taskId]) ? (int) $progressByTask[$taskId]['progress'] : 0,
                    'nb_comments' => isset($commentCounts[$taskId]) ? (int) $commentCounts[$taskId] : 0,
                    'assignee_name' => $this->displayAssigneeName($row),
                    'time_spent' => (float) ($row['time_spent'] ?? 0),
                    'time_estimated' => (float) ($row['time_estimated'] ?? 0),
                    'date_completed' => (int) ($row['date_completed'] ?? 0),
                ];

                if ($parentId !== null) {
                    $children++;
                } else {
                    $parents++;
                }
            }

            $result['lanes'][] = [
                'id' => $laneId,
                'name' => (string) ($laneRow['name'] ?? ''),
                'description' => (string) ($laneRow['description'] ?? ''),
                'position' => (int) ($laneRow['position'] ?? 0),
                'accent' => $laneIndex % self::ACCENT_COUNT,
                'cards' => $cards,
                'card_count' => count($cards),
                'parent_cards' => $parents,
                'child_cards' => $children,
            ];

            $result['totals']['cards'] += count($cards);
            $result['totals']['parents'] += $parents;
            $result['totals']['children'] += $children;
        }

        return $result;
    }

    /**
     * Data for the archive page: every archived (inactive) lane with all of its
     * cards (active + closed).
     *
     * @param  int $projectId
     * @return array
     */
    public function getArchiveData(int $projectId): array
    {
        $totals = [
            'lanes' => 0,
            'cards' => 0,
            'done' => 0,
            'closed' => 0,
            'pending' => 0,
            'all_complete' => 0,
            'percent' => 0,
        ];

        try {
            $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
            $archivedLanes = $this->swimlaneModel->getAllByStatus($projectId, SwimlaneModel::INACTIVE);
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to load archive lanes: '.$e->getMessage());
            return ['lanes' => [], 'totals' => $totals];
        }

        if (empty($archivedLanes)) {
            return ['lanes' => [], 'totals' => $totals];
        }

        $columnsById = [];
        $columnOrder = [];
        foreach ($columns as $index => $column) {
            $columnsById[(int) $column['id']] = $column;
            $columnOrder[(int) $column['id']] = $index;
        }

        $doneColumnIds = $this->getDoneColumnIds($columns);
        $archivedLanesById = [];
        foreach ($archivedLanes as $lane) {
            $archivedLanesById[(int) $lane['id']] = $lane;
        }

        $allTaskRows = $this->getAllProjectTasks($projectId);
        $allTasksById = [];
        $archivedRows = [];
        foreach ($allTaskRows as $row) {
            $allTasksById[(int) $row['id']] = $row;

            if (isset($archivedLanesById[(int) $row['swimlane_id']])) {
                $archivedRows[] = $row;
            }
        }

        // Native relation map for the whole project (parent may live in another lane).
        $linksByChild = $this->loadValidLinks($projectId, $allTasksById);

        $archivedTaskIds = [];
        foreach ($archivedRows as $row) {
            $archivedTaskIds[] = (int) $row['id'];
        }

        $progressByTask = $this->getProgressForTasks($projectId, $archivedRows);
        $commentCounts = $this->getCommentCounts($archivedTaskIds);
        $archiveMeta = $this->loadLaneArchiveMeta($projectId);

        $rowsByLane = [];
        foreach ($archivedRows as $row) {
            $rowsByLane[(int) $row['swimlane_id']][] = $row;
        }

        $lanes = [];

        foreach ($archivedLanes as $laneIndex => $laneRow) {
            $laneId = (int) $laneRow['id'];
            $laneRows = isset($rowsByLane[$laneId]) ? $rowsByLane[$laneId] : [];

            usort($laneRows, static function (array $a, array $b) use ($columnOrder): int {
                $ca = $columnOrder[(int) ($a['column_id'] ?? 0)] ?? PHP_INT_MAX;
                $cb = $columnOrder[(int) ($b['column_id'] ?? 0)] ?? PHP_INT_MAX;

                if ($ca !== $cb) {
                    return $ca <=> $cb;
                }

                $position = ((int) ($a['position'] ?? 0)) <=> ((int) ($b['position'] ?? 0));

                if ($position !== 0) {
                    return $position;
                }

                return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
            });

            $cards = [];
            $cardsByColumn = [];
            $parentCards = 0;
            $childCards = 0;
            $doneCards = 0;
            $closedCards = 0;
            $pendingCards = 0;

            foreach ($laneRows as $row) {
                $taskId = (int) $row['id'];
                $columnId = (int) ($row['column_id'] ?? 0);
                $link = isset($linksByChild[$taskId]) ? $linksByChild[$taskId] : null;
                $parentId = $link !== null ? (int) $link['parent_task_id'] : null;
                $parentTitle = '';

                if ($parentId !== null && isset($allTasksById[$parentId])) {
                    $parentTitle = (string) ($allTasksById[$parentId]['title'] ?? '');
                }

                $isActive = $this->toBool($row['is_active'] ?? false);
                $isDoneColumn = isset($doneColumnIds[$columnId]);
                $isComplete = $isDoneColumn || ! $isActive;

                $card = [
                    'id' => $taskId,
                    'title' => (string) ($row['title'] ?? ''),
                    'description' => (string) ($row['description'] ?? ''),
                    'position' => (int) ($row['position'] ?? 0),
                    'column_id' => $columnId,
                    'column_name' => (string) ($row['column_name'] ?? (isset($columnsById[$columnId]) ? $columnsById[$columnId]['title'] : '')),
                    'is_active' => $isActive ? 1 : 0,
                    'is_done' => $isDoneColumn ? 1 : 0,
                    'is_complete' => $isComplete ? 1 : 0,
                    'kind' => $parentId !== null ? 'child' : 'parent',
                    'parent_id' => $parentId,
                    'parent_title' => $parentTitle,
                    'progress' => isset($progressByTask[$taskId]) ? (int) $progressByTask[$taskId]['progress'] : 0,
                    'nb_comments' => isset($commentCounts[$taskId]) ? (int) $commentCounts[$taskId] : 0,
                    'assignee_name' => $this->displayAssigneeName($row),
                    'time_spent' => (float) ($row['time_spent'] ?? 0),
                    'time_estimated' => (float) ($row['time_estimated'] ?? 0),
                ];

                $cards[] = $card;
                $cardsByColumn[$columnId][] = $card;

                if ($parentId !== null) {
                    $childCards++;
                } else {
                    $parentCards++;
                }

                if ($isDoneColumn) {
                    $doneCards++;
                }

                if (! $isActive) {
                    $closedCards++;
                }

                if ($isActive && ! $isDoneColumn) {
                    $pendingCards++;
                }
            }

            $laneColumns = [];
            foreach ($columns as $column) {
                $columnId = (int) $column['id'];
                $laneColumns[] = [
                    'id' => $columnId,
                    'title' => (string) $column['title'],
                    'position' => (int) $column['position'],
                    'cards' => isset($cardsByColumn[$columnId]) ? $cardsByColumn[$columnId] : [],
                ];
            }

            $totalCards = count($cards);
            $allComplete = $totalCards > 0 && $pendingCards === 0;
            $percent = $totalCards > 0
                ? (int) round(($totalCards - $pendingCards) * 100 / $totalCards)
                : 0;

            $meta = isset($archiveMeta[$laneId]) ? $archiveMeta[$laneId] : null;
            $archivedBy = $meta !== null ? (int) ($meta['archived_by'] ?? 0) : 0;

            $lanes[] = [
                'id' => $laneId,
                'name' => (string) ($laneRow['name'] ?? ''),
                'description' => (string) ($laneRow['description'] ?? ''),
                'archived_at' => $meta !== null ? (int) ($meta['archived_at'] ?? 0) : 0,
                'archived_by_name' => $this->getUserDisplayName($archivedBy),
                'accent' => $laneIndex % self::ACCENT_COUNT,
                'stats' => [
                    'parent_cards' => $parentCards,
                    'child_cards' => $childCards,
                    'total_cards' => $totalCards,
                    'done_cards' => $doneCards,
                    'closed_cards' => $closedCards,
                    'pending_cards' => $pendingCards,
                    'all_complete' => $allComplete ? 1 : 0,
                    'percent' => $percent,
                ],
                'columns' => $laneColumns,
                'cards' => $cards,
            ];

            $totals['lanes']++;
            $totals['cards'] += $totalCards;
            $totals['done'] += $doneCards;
            $totals['closed'] += $closedCards;
            $totals['pending'] += $pendingCards;
        }

        $totals['all_complete'] = ($totals['cards'] > 0 && $totals['pending'] === 0) ? 1 : 0;
        $totals['percent'] = $totals['cards'] > 0
            ? (int) round(($totals['cards'] - $totals['pending']) * 100 / $totals['cards'])
            : 0;

        return ['lanes' => $lanes, 'totals' => $totals];
    }

    /**
     * Progress data for a set of task rows.
     *
     * Progress belongs to the user: a saved value from
     * lean_kanban_task_progress always wins. Without a saved value, cards in a
     * "done" column (every column sharing the highest position) read 100 and
     * every other card reads 0. Moving a card between the other stages never
     * recalculates it — only entering a done column writes 100 (see
     * syncProgressAfterMove()).
     *
     * @param  int   $projectId
     * @param  array $taskRows Rows with at least id, column_id
     * @return array [task_id => ['progress' => int, 'progress_custom' => bool]]
     */
    public function getProgressForTasks(int $projectId, array $taskRows): array
    {
        $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
        $doneColumnIds = $this->getDoneColumnIds($columns);

        $taskIds = [];
        foreach ($taskRows as $row) {
            if (isset($row['id'])) {
                $taskIds[] = (int) $row['id'];
            }
        }

        $custom = $this->loadProgressRows($taskIds);
        $result = [];

        foreach ($taskRows as $row) {
            $taskId = (int) ($row['id'] ?? 0);
            if ($taskId <= 0) {
                continue;
            }

            if (isset($custom[$taskId])) {
                $progress = max(0, min(100, (int) $custom[$taskId]));
                $isCustom = true;
            } else {
                $isCustom = false;
                $columnId = (int) ($row['column_id'] ?? 0);
                $progress = isset($doneColumnIds[$columnId]) ? 100 : 0;
            }

            $result[$taskId] = [
                'progress' => $progress,
                'progress_custom' => $isCustom,
            ];
        }

        return $result;
    }

    /**
     * Store an explicit progress override (0..100).
     *
     * @param  int $projectId
     * @param  int $taskId
     * @param  int $progress
     * @param  int $userId
     * @return bool
     */
    public function setTaskProgress(int $projectId, int $taskId, int $progress, int $userId = 0): bool
    {
        $progress = max(0, min(100, $progress));
        $now = time();

        try {
            $existing = $this->db->table(self::PROGRESS_TABLE)->eq('task_id', $taskId)->findOne();

            if (! empty($existing)) {
                $updated = $this->db->table(self::PROGRESS_TABLE)
                    ->eq('task_id', $taskId)
                    ->update([
                        'project_id' => $projectId,
                        'progress' => $progress,
                        'updated_at' => $now,
                        'updated_by' => $userId,
                    ]);

                // MySQL reports 0 affected rows when the new values equal the
                // stored ones. The row is still present and correct; an UPDATE
                // error is the only failure case (false, not 0).
                return $updated !== false;
            }

            $inserted = $this->db->table(self::PROGRESS_TABLE)->persist([
                'task_id' => $taskId,
                'project_id' => $projectId,
                'progress' => $progress,
                'updated_at' => $now,
                'updated_by' => $userId,
            ]);

            if ($inserted !== false) {
                return true;
            }

            // Very unlikely race on the primary key: fall back to an update.
            $updated = $this->db->table(self::PROGRESS_TABLE)
                ->eq('task_id', $taskId)
                ->update([
                    'project_id' => $projectId,
                    'progress' => $progress,
                    'updated_at' => $now,
                    'updated_by' => $userId,
                ]);

            return $updated !== false;
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to save progress: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Apply the progress rules after a successful moveCard:
     *  - entering a done column (highest position) sets an explicit 100;
     *  - moving to any other column leaves the saved progress untouched. Cards
     *    that still rely on the done-column default (no stored row) get that
     *    default persisted as 100 before they leave, so the displayed value
     *    does not change when a card is dragged out of the done column.
     *
     * Never throws; a progress write failure must not fail the move response.
     *
     * @param  int $projectId
     * @param  int $taskId
     * @param  int $fromColumnId
     * @param  int $toColumnId
     * @param  int $userId
     * @return void
     */
    public function syncProgressAfterMove(
        int $projectId,
        int $taskId,
        int $fromColumnId,
        int $toColumnId,
        int $userId = 0
    ): void {
        if ($fromColumnId === $toColumnId) {
            return;
        }

        try {
            $columns = $this->sortByPositionThenId($this->columnModel->getAll($projectId));
            $doneColumnIds = $this->getDoneColumnIds($columns);

            if (empty($doneColumnIds)) {
                return;
            }

            if (isset($doneColumnIds[$toColumnId])) {
                $this->setTaskProgress($projectId, $taskId, 100, $userId);
                return;
            }

            if (! isset($doneColumnIds[$fromColumnId])) {
                return;
            }

            $existing = $this->db->table(self::PROGRESS_TABLE)->eq('task_id', $taskId)->findOne();

            if (empty($existing)) {
                $this->setTaskProgress($projectId, $taskId, 100, $userId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to sync progress after move: '.$e->getMessage());
        }
    }

    /**
     * Comment counts grouped by task id.
     *
     * @param  int[] $taskIds
     * @return array [task_id => int]
     */
    public function getCommentCounts(array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        try {
            $ids = array_values(array_unique(array_map('intval', $taskIds)));

            $rows = $this->db->table(CommentModel::TABLE)
                ->columns('task_id', 'COUNT(*) AS nb_comments')
                ->in('task_id', $ids)
                ->groupBy('task_id')
                ->findAll();

            $counts = [];
            foreach ($rows as $row) {
                $counts[(int) $row['task_id']] = (int) $row['nb_comments'];
            }

            return $counts;
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to count comments: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Convenience delegate to the template helper (the helper is the
     * template-facing API; this keeps model-level callers working too).
     *
     * @param  array $task
     * @return array ['parent' => array|null, 'children' => array]
     */
    public function getTaskRelations(array $task): array
    {
        try {
            return $this->helper->getHelper('LeanKanbanHelper')->getTaskRelations($task);
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to build task relations: '.$e->getMessage());
            return ['parent' => null, 'children' => []];
        }
    }

    /**
     * Convenience delegate for the aggregated parent analytics.
     *
     * @param  array $task
     * @return array
     */
    public function getAnalytics(array $task): array
    {
        try {
            return $this->helper->getHelper('LeanKanbanHelper')->getAnalytics($task);
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to build analytics: '.$e->getMessage());
            return [
                'children' => [],
                'has_children' => false,
                'child_count' => 0,
                'lead_time' => 0,
                'cycle_time' => 0,
                'time_spent_columns' => [],
                'self_lead_time' => 0,
                'self_cycle_time' => 0,
                'self_time_spent_columns' => [],
                'children_lead_sum' => 0,
                'children_time_spent_total' => 0,
            ];
        }
    }

    /**
     * Delete a big task ("大任务") and every card that belongs to it.
     *
     * Only an administrator may call the controller action; this method owns
     * the data operation. All tasks of the lane are removed first — active and
     * closed, parent and child — using the native TaskModel::remove() so
     * native relations, comments, subtasks, files and task metadata cascade
     * with the task row. Plugin progress rows and archive metadata are removed
     * explicitly, then the swimlane itself. Everything runs in one transaction
     * so a failure cannot leave a half-deleted big task behind.
     *
     * The last active lane is allowed to be deleted: the board renders its
     * normal "还没有大任务" empty state and the administrator can recreate one.
     *
     * @param  int $projectId
     * @param  int $swimlaneId
     * @return array ['ok' => bool, 'deleted_cards' => int, 'closed_cards' => int]
     */
    public function deleteLaneCascade(int $projectId, int $swimlaneId): array
    {
        $result = ['ok' => false, 'deleted_cards' => 0, 'closed_cards' => 0];

        try {
            $lane = $this->swimlaneModel->getById($swimlaneId);
            if (empty($lane) || (int) ($lane['project_id'] ?? 0) !== $projectId) {
                return $result;
            }

            $taskRows = $this->db->table(TaskModel::TABLE)
                ->columns('id', 'is_active')
                ->eq('project_id', $projectId)
                ->eq('swimlane_id', $swimlaneId)
                ->findAll();

            $taskIds = [];
            foreach ($taskRows as $taskRow) {
                $taskIds[] = (int) $taskRow['id'];
                if (! $this->toBool($taskRow['is_active'] ?? false)) {
                    $result['closed_cards']++;
                }
            }

            $this->db->startTransaction();

            foreach ($taskIds as $taskId) {
                if (! $this->taskModel->remove($taskId)) {
                    throw new \RuntimeException('unable to remove task #'.$taskId);
                }
                $result['deleted_cards']++;
            }

            if ($taskIds !== []) {
                // Explicit cleanup; the FK also cascades on SQLite/MySQL/Postgres.
                $this->db->table(self::PROGRESS_TABLE)->in('task_id', $taskIds)->remove();
                $this->db->table(self::CARD_ARCHIVE_TABLE)->in('task_id', $taskIds)->remove();
                // Legacy backup table is only present for migrated projects;
                // its FKs cascade as well. Remove any leftover backup rows
                // defensively without making the main path depend on it.
                try {
                    $this->db->table(self::TABLE)
                        ->in('parent_task_id', $taskIds)
                        ->remove();
                    $this->db->table(self::TABLE)
                        ->in('child_task_id', $taskIds)
                        ->remove();
                } catch (\Throwable $ignoredLegacy) {
                    // The legacy table is optional and never read by v1.2+.
                }
            }

            $this->db->table(self::ARCHIVE_TABLE)->eq('swimlane_id', $swimlaneId)->remove();

            $removed = $this->db->table(SwimlaneModel::TABLE)
                ->eq('id', $swimlaneId)
                ->eq('project_id', $projectId)
                ->remove();

            if (! $removed) {
                throw new \RuntimeException('unable to remove swimlane #'.$swimlaneId);
            }

            // Re-number remaining active lanes; false is fine when none remain.
            $this->swimlaneModel->updatePositions($projectId);
            $this->db->closeTransaction();
            $result['ok'] = true;
        } catch (\Throwable $e) {
            try {
                $this->db->cancelTransaction();
            } catch (\Throwable $ignored) {
            }
            $this->logger->error('LeanKanban: unable to delete lane and its cards: '.$e->getMessage());
            $result['ok'] = false;
            $result['deleted_cards'] = 0;
        }

        return $result;
    }

    /**
     * Move an active big task (swimlane) to a new 1-based position among the
     * active lanes of its project.
     *
     * The native `swimlanes.position` column is the single source of truth for
     * lane order (both the LeanKanban matrix and the native Kanboard swimlane
     * selector read it). Every active lane is renumbered 1..N inside one
     * transaction, so a drag never leaves gaps or duplicate positions behind.
     * Archived (inactive) lanes are never reordered and keep their own rows.
     *
     * @param  int $projectId
     * @param  int $swimlaneId
     * @param  int $position  1-based target position (1..number of active lanes)
     * @return array{ok:bool,code:string,changed:bool,position:int,order:int[],previous_position:int}
     *         code is one of ok|not_found|inactive|invalid_position|error
     */
    public function moveLane(int $projectId, int $swimlaneId, int $position): array
    {
        $result = [
            'ok' => false,
            'code' => 'error',
            'changed' => false,
            'position' => 0,
            'order' => [],
            'previous_position' => 0,
        ];

        try {
            $lane = $this->swimlaneModel->getById($swimlaneId);
            if (empty($lane) || (int) ($lane['project_id'] ?? 0) !== $projectId) {
                $result['code'] = 'not_found';
                return $result;
            }

            if (! $this->toBool($lane['is_active'] ?? false)) {
                $result['code'] = 'inactive';
                return $result;
            }

            $this->db->startTransaction();

            $activeLaneIds = $this->db->table(SwimlaneModel::TABLE)
                ->eq('project_id', $projectId)
                ->eq('is_active', 1)
                ->asc('position')
                ->asc('id')
                ->findAllByColumn('id');

            $ids = [];
            foreach ($activeLaneIds as $activeLaneId) {
                $ids[] = (int) $activeLaneId;
            }

            $currentIndex = array_search($swimlaneId, $ids, true);
            if ($currentIndex === false) {
                $this->db->cancelTransaction();
                $result['code'] = 'not_found';
                return $result;
            }

            $count = count($ids);
            if ($position < 1 || $position > $count) {
                $this->db->cancelTransaction();
                $result['code'] = 'invalid_position';
                return $result;
            }

            $result['previous_position'] = (int) $currentIndex + 1;

            $newOrder = [];
            foreach ($ids as $id) {
                if ($id !== $swimlaneId) {
                    $newOrder[] = $id;
                }
            }
            array_splice($newOrder, $position - 1, 0, [$swimlaneId]);

            $changed = $newOrder !== $ids;

            if ($changed) {
                foreach ($newOrder as $index => $id) {
                    $saved = $this->db->table(SwimlaneModel::TABLE)
                        ->eq('id', $id)
                        ->eq('project_id', $projectId)
                        ->update(['position' => $index + 1]);

                    if ($saved === false) {
                        throw new \RuntimeException('unable to reorder swimlane #'.$id);
                    }
                }
            }

            $this->db->closeTransaction();

            $result['ok'] = true;
            $result['code'] = 'ok';
            $result['changed'] = $changed;
            $result['position'] = $position;
            $result['order'] = $newOrder;
        } catch (\Throwable $e) {
            try {
                $this->db->cancelTransaction();
            } catch (\Throwable $ignored) {
            }
            $this->logger->error('LeanKanban: unable to reorder big tasks: '.$e->getMessage());
            $result['code'] = 'error';
        }

        return $result;
    }

    /**
     * Archive a lane: native disable + archive metadata. The last active lane
     * may be archived too (the board shows its empty state), but only when
     * every active card is in a done column (archived = all completed).
     *
     * @param  int $projectId
     * @param  int $swimlaneId
     * @param  int $userId
     * @return bool
     */
    public function archiveLane(int $projectId, int $swimlaneId, int $userId = 0): bool
    {
        $eligibility = $this->getLaneArchiveEligibility($projectId, $swimlaneId);

        if (empty($eligibility['eligible'])) {
            return false;
        }

        try {
            $this->db->startTransaction();

            if (! $this->swimlaneModel->disable($projectId, $swimlaneId)) {
                $this->db->cancelTransaction();
                return false;
            }

            $now = time();
            $existing = $this->db->table(self::ARCHIVE_TABLE)->eq('swimlane_id', $swimlaneId)->findOne();

            if (! empty($existing)) {
                $saved = $this->db->table(self::ARCHIVE_TABLE)
                    ->eq('id', (int) $existing['id'])
                    ->update([
                        'project_id' => $projectId,
                        'archived_at' => $now,
                        'archived_by' => $userId,
                    ]);
            } else {
                $saved = $this->db->table(self::ARCHIVE_TABLE)->persist([
                    'project_id' => $projectId,
                    'swimlane_id' => $swimlaneId,
                    'archived_at' => $now,
                    'archived_by' => $userId,
                ]);
            }

            if ($saved === false) {
                $this->db->cancelTransaction();
                return false;
            }

            $this->db->closeTransaction();
            return true;
        } catch (\Throwable $e) {
            try {
                $this->db->cancelTransaction();
            } catch (\Throwable $ignored) {
            }
            $this->logger->error('LeanKanban: unable to archive lane: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Restore an archived lane: native enable (appended at the end) + remove the
     * archive metadata. Calling it for an already active lane is a no-op.
     *
     * @param  int $projectId
     * @param  int $swimlaneId
     * @return bool
     */
    public function restoreLane(int $projectId, int $swimlaneId): bool
    {
        try {
            $lane = $this->swimlaneModel->getById($swimlaneId);

            if (empty($lane) || (int) $lane['project_id'] !== $projectId) {
                return false;
            }

            if ($this->toBool($lane['is_active'] ?? false)) {
                // Already active: only make sure no stale archive metadata remains.
                try {
                    $this->db->table(self::ARCHIVE_TABLE)->eq('swimlane_id', $swimlaneId)->remove();
                } catch (\Throwable $ignored) {
                }
                return true;
            }

            $this->db->startTransaction();

            if (! $this->swimlaneModel->enable($projectId, $swimlaneId)) {
                $this->db->cancelTransaction();
                return false;
            }

            $this->db->table(self::ARCHIVE_TABLE)->eq('swimlane_id', $swimlaneId)->remove();
            $this->db->closeTransaction();

            return true;
        } catch (\Throwable $e) {
            try {
                $this->db->cancelTransaction();
            } catch (\Throwable $ignored) {
            }
            $this->logger->error('LeanKanban: unable to restore lane: '.$e->getMessage());
            return false;
        }
    }

    /**
     * Build the units (parent card + children, or cross-column parent bar) of a
     * single lane/column cell.
     *
     * @param  array $tasks              Active board tasks of this lane/column, sorted by position, id
     * @param  array $laneRow
     * @param  array $column
     * @param  array $allTasksById
     * @param  array $linksByChild
     * @param  array $columnsById
     * @param  array $allLanesById
     * @param  array $childrenTotal      [parent_id => active children in this lane]
     * @return array
     */
    private function buildUnits(
        array $tasks,
        array $laneRow,
        array $column,
        array $allTasksById,
        array $linksByChild,
        array $columnsById,
        array $allLanesById,
        array $childrenTotal
    ): array {
        $units = [];
        $unitIndexByParent = [];
        $nestedChildren = [];

        // First pass: build unit anchors in scan order. Children that will be
        // nested under an in-column parent are deferred to the second pass.
        foreach ($tasks as $task) {
            $taskId = (int) $task['id'];

            if (! isset($linksByChild[$taskId])) {
                $unitIndexByParent[$taskId] = count($units);
                $units[] = $this->buildParentUnit(
                    $task,
                    $laneRow,
                    $column,
                    isset($childrenTotal[$taskId]) ? (int) $childrenTotal[$taskId] : 0
                );
                continue;
            }

            $link = $linksByChild[$taskId];
            $parentId = (int) $link['parent_task_id'];
            $parentRow = isset($allTasksById[$parentId]) ? $allTasksById[$parentId] : null;
            $parentIsTopLevel = ! isset($linksByChild[$parentId]);

            if ($parentRow !== null
                && $parentIsTopLevel
                && $this->toBool($parentRow['is_active'] ?? false)
                && (int) $parentRow['swimlane_id'] === (int) $task['swimlane_id']
                && (int) $parentRow['column_id'] === (int) $task['column_id']
            ) {
                // The parent card is rendered in this very column: nest here.
                $nestedChildren[] = $task;
                continue;
            }

            // Cross-column proxy (or archived/inactive parent): one parent bar per
            // parent, anchored at the first child encountered in this column.
            if (! isset($unitIndexByParent[$parentId])) {
                $unitIndexByParent[$parentId] = count($units);
                $units[] = $this->buildProxyUnit(
                    $parentId,
                    $parentRow,
                    $columnsById,
                    $allLanesById,
                    isset($childrenTotal[$parentId]) ? (int) $childrenTotal[$parentId] : 0
                );
            }

            $units[$unitIndexByParent[$parentId]]['children'][] = $task;
        }

        // Second pass: attach same-column children below their parent's unit.
        foreach ($nestedChildren as $task) {
            $parentId = (int) $linksByChild[(int) $task['id']]['parent_task_id'];

            if (isset($unitIndexByParent[$parentId]) && ! empty($units[$unitIndexByParent[$parentId]]['parent_in_column'])) {
                $units[$unitIndexByParent[$parentId]]['children'][] = $task;
                continue;
            }

            // Defensive fallback: the parent unit could not be built (e.g. the
            // parent task disappeared between queries). Never drop the child.
            if (! isset($unitIndexByParent[$parentId])) {
                $unitIndexByParent[$parentId] = count($units);
                $units[] = $this->buildProxyUnit(
                    $parentId,
                    isset($allTasksById[$parentId]) ? $allTasksById[$parentId] : null,
                    $columnsById,
                    $allLanesById,
                    isset($childrenTotal[$parentId]) ? (int) $childrenTotal[$parentId] : 0
                );
            }

            $units[$unitIndexByParent[$parentId]]['children'][] = $task;
        }

        foreach ($units as &$unit) {
            $unit['children'] = $this->sortByPositionThenId($unit['children']);

            if ($unit['children_total'] < count($unit['children'])) {
                $unit['children_total'] = count($unit['children']);
            }
        }
        unset($unit);

        return $units;
    }

    /**
     * Unit for a parent card rendered in this lane/column.
     *
     * @param  array $task
     * @param  array $laneRow
     * @param  array $column
     * @param  int   $childrenTotal
     * @return array
     */
    private function buildParentUnit(array $task, array $laneRow, array $column, int $childrenTotal): array
    {
        return [
            'key' => 'p:'.$task['id'],
            'parent_id' => (int) $task['id'],
            'parent_in_column' => true,
            'parent_inactive' => false,
            'parent_missing' => false,
            'parent_title' => (string) $task['title'],
            'parent_column_id' => (int) $column['id'],
            'parent_column_title' => (string) $column['title'],
            'parent_lane_id' => (int) $laneRow['id'],
            'parent_lane_name' => (string) $laneRow['name'],
            'parent' => $task,
            'children' => [],
            'children_total' => $childrenTotal,
        ];
    }

    /**
     * Unit for an out-of-column parent bar (parent in another column or closed).
     *
     * @param  int        $parentId
     * @param  array|null $parentRow
     * @param  array      $columnsById
     * @param  array      $allLanesById
     * @param  int        $childrenTotal
     * @return array
     */
    private function buildProxyUnit(
        int $parentId,
        $parentRow,
        array $columnsById,
        array $allLanesById,
        int $childrenTotal
    ): array {
        $parentTitle = '';
        $parentInactive = false;
        $parentColumnId = null;
        $parentColumnTitle = '';
        $parentLaneId = null;
        $parentLaneName = '';

        if (is_array($parentRow)) {
            $parentTitle = (string) ($parentRow['title'] ?? '');
            $parentInactive = ! $this->toBool($parentRow['is_active'] ?? false);

            $candidateColumnId = (int) ($parentRow['column_id'] ?? 0);
            if (isset($columnsById[$candidateColumnId])) {
                $parentColumnId = $candidateColumnId;
                $parentColumnTitle = (string) $columnsById[$candidateColumnId]['title'];
            }

            $candidateLaneId = (int) ($parentRow['swimlane_id'] ?? 0);
            if (isset($allLanesById[$candidateLaneId])) {
                $parentLaneId = $candidateLaneId;
                $parentLaneName = (string) $allLanesById[$candidateLaneId]['name'];
            }
        }

        return [
            'key' => 'p:'.$parentId,
            'parent_id' => $parentId,
            'parent_in_column' => false,
            'parent_inactive' => $parentInactive,
            'parent_missing' => false,
            'parent_title' => $parentTitle,
            'parent_column_id' => $parentColumnId,
            'parent_column_title' => $parentColumnTitle,
            'parent_lane_id' => $parentLaneId,
            'parent_lane_name' => $parentLaneName,
            'parent' => null,
            'children' => [],
            'children_total' => $childrenTotal,
        ];
    }

    /**
     * Normalize a task row for the board payload.
     *
     * @param  array $row          Row returned by TaskFinderModel::getExtendedQuery()
     * @param  array $tags         Tags of this task
     * @param  array $progressInfo ['progress' => int, 'progress_custom' => bool]
     * @param  int   $nbComments
     * @return array
     */
    private function normalizeTask(
        array $row,
        array $tags,
        array $progressInfo = [],
        int $nbComments = 0,
        array $metaValues = [],
        array $metaFields = []
    ): array
    {
        $normalizedTags = [];
        foreach ($tags as $tag) {
            $normalizedTags[] = [
                'name' => (string) ($tag['name'] ?? ''),
                'color_id' => $tag['color_id'] ?? null,
            ];
        }

        $assigneeName = (string) ($row['assignee_name'] ?? '');
        $assigneeUsername = (string) ($row['assignee_username'] ?? '');

        $cardMetaValues = [];
        foreach ($metaFields as $metaField) {
            $metaKey = (string) ($metaField['key'] ?? '');
            if ($metaKey !== '') {
                $cardMetaValues[$metaKey] = (string) ($metaValues[$metaKey] ?? '');
            }
        }

        return [
            'id' => (int) $row['id'],
            'project_id' => (int) ($row['project_id'] ?? 0),
            'reference' => (string) ($row['reference'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'color_id' => (string) ($row['color_id'] ?? ''),
            'priority' => (int) ($row['priority'] ?? 0),
            'owner_id' => (int) ($row['owner_id'] ?? 0),
            'assignee_name' => $assigneeName,
            'assignee_username' => $assigneeUsername,
            'date_creation' => (int) ($row['date_creation'] ?? 0),
            'date_modification' => (int) ($row['date_modification'] ?? 0),
            'date_due' => (int) ($row['date_due'] ?? 0),
            'date_completed' => (int) ($row['date_completed'] ?? 0),
            'date_started' => (int) ($row['date_started'] ?? 0),
            'nb_subtasks' => (int) ($row['nb_subtasks'] ?? 0),
            'nb_completed_subtasks' => (int) ($row['nb_completed_subtasks'] ?? 0),
            'nb_comments' => $nbComments,
            'time_spent' => (float) ($row['time_spent'] ?? 0),
            'progress' => (int) ($progressInfo['progress'] ?? 0),
            'progress_custom' => ! empty($progressInfo['progress_custom']),
            'column_id' => (int) ($row['column_id'] ?? 0),
            'column_name' => (string) ($row['column_name'] ?? ''),
            'swimlane_id' => (int) ($row['swimlane_id'] ?? 0),
            'position' => (int) ($row['position'] ?? 0),
            'tags' => $normalizedTags,
            'meta_values' => $cardMetaValues,
        ];
    }

    /**
     * Get the native link ids for the two built-in relation labels.
     *
     * @return array ['parent_of' => int, 'child_of' => int]
     */
    private function getRelationLinkIds(): array
    {
        if ($this->relationLinkIds !== null) {
            return $this->relationLinkIds;
        }

        $parentOfId = 0;
        $childOfId = 0;

        try {
            $parentLink = $this->linkModel->getByLabel(self::RELATION_LABEL_PARENT);
            $childLink = $this->linkModel->getByLabel(self::RELATION_LABEL_CHILD);

            if (! empty($parentLink)) {
                $parentOfId = (int) $parentLink['id'];
                if ($childOfId === 0 && ! empty($parentLink['opposite_id'])) {
                    $childOfId = (int) $parentLink['opposite_id'];
                }
            }

            if (! empty($childLink)) {
                $childOfId = (int) $childLink['id'];
                if ($parentOfId === 0 && ! empty($childLink['opposite_id'])) {
                    $parentOfId = (int) $childLink['opposite_id'];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to resolve relation link types: '.$e->getMessage());
        }

        if ($parentOfId <= 0 || $childOfId <= 0) {
            $this->logger->debug('LeanKanban: built-in parent/child link types were not found');
        }

        return $this->relationLinkIds = ['parent_of' => $parentOfId, 'child_of' => $childOfId];
    }

    /**
     * Load native parent-side relation rows that touch this project.
     *
     * A LEFT JOIN is used so rows with a missing task can also be spotted and
     * cleaned defensively. Only "is a parent of" rows are loaded; the opposite
     * "is a child of" row is maintained atomically by TaskLinkModel.
     *
     * @param  int $projectId
     * @return array
     */
    private function loadLinks(int $projectId): array
    {
        $ids = $this->getRelationLinkIds();

        if ($ids['parent_of'] <= 0) {
            return [];
        }

        $sql = 'SELECT tl.id AS id, tl.task_id AS parent_task_id, tl.opposite_task_id AS child_task_id,
                       pt.project_id AS parent_project_id, ct.project_id AS child_project_id
                FROM task_has_links tl
                LEFT JOIN tasks pt ON pt.id = tl.task_id
                LEFT JOIN tasks ct ON ct.id = tl.opposite_task_id
                WHERE tl.link_id = ?
                  AND (pt.project_id = ? OR ct.project_id = ? OR pt.id IS NULL OR ct.id IS NULL)
                ORDER BY tl.id ASC';

        try {
            $statement = $this->db->execute($sql, [$ids['parent_of'], $projectId, $projectId]);
            $rows = $statement ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];

            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to load native relations: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Load + classify + clean invalid native relations.
     *
     * @param  int   $projectId
     * @param  array $allTasksById
     * @return array linksByChild
     */
    private function loadValidLinks(int $projectId, array $allTasksById): array
    {
        $links = $this->loadLinks($projectId);
        list($linksByChild, $invalidRows) = $this->classifyLinks($projectId, $links, $allTasksById);
        $this->cleanupLinks($invalidRows);

        return $linksByChild;
    }

    /**
     * Classify native "is a parent of" rows as valid or invalid.
     *
     * Invalid: missing/other-project endpoints, self relation, a second parent
     * for the same child, and a parent that is itself a child (three levels).
     *
     * @param  int   $projectId
     * @param  array $links        Rows from loadLinks()
     * @param  array $allTasksById
     * @return array [linksByChild, invalidRows]
     */
    private function classifyLinks(int $projectId, array $links, array $allTasksById): array
    {
        $linksByChild = [];
        $invalidRows = [];

        foreach ($links as $row) {
            $linkRowId = (int) ($row['id'] ?? 0);
            $parentId = (int) ($row['parent_task_id'] ?? 0);
            $childId = (int) ($row['child_task_id'] ?? 0);
            $parentProject = isset($row['parent_project_id']) && $row['parent_project_id'] !== null
                ? (int) $row['parent_project_id']
                : null;
            $childProject = isset($row['child_project_id']) && $row['child_project_id'] !== null
                ? (int) $row['child_project_id']
                : null;

            $valid = $linkRowId > 0
                && $parentId > 0
                && $childId > 0
                && $parentId !== $childId
                && $parentProject === $projectId
                && $childProject === $projectId
                && isset($allTasksById[$parentId])
                && isset($allTasksById[$childId])
                && ! isset($linksByChild[$childId]);

            if (! $valid) {
                $invalidRows[] = [
                    'id' => $linkRowId,
                    'parent_task_id' => $parentId,
                    'child_task_id' => $childId,
                ];
                continue;
            }

            $linksByChild[$childId] = [
                'id' => $linkRowId,
                'project_id' => $projectId,
                'parent_task_id' => $parentId,
                'child_task_id' => $childId,
                'created_at' => 0,
            ];
        }

        // Only three levels are supported: swimlane -> parent card -> child card.
        // A child card can never be the parent of another card. Drop links whose
        // parent is itself a child and repeat so a deeper chain collapses into a
        // valid two-level structure; the affected children become top-level cards.
        do {
            $childIds = [];
            foreach ($linksByChild as $childId => $link) {
                $childIds[(int) $link['child_task_id']] = true;
            }

            $nestedParentChildIds = [];
            foreach ($linksByChild as $childId => $link) {
                if (isset($childIds[(int) $link['parent_task_id']])) {
                    $nestedParentChildIds[] = (int) $childId;
                }
            }

            foreach ($nestedParentChildIds as $childId) {
                $link = $linksByChild[$childId];
                $invalidRows[] = [
                    'id' => (int) $link['id'],
                    'parent_task_id' => (int) $link['parent_task_id'],
                    'child_task_id' => (int) $link['child_task_id'],
                ];
                unset($linksByChild[$childId]);
            }
        } while (! empty($nestedParentChildIds));

        return [$linksByChild, $invalidRows];
    }

    /**
     * Best-effort removal of invalid native relation rows (both directions).
     * Never throws.
     *
     * @param  array $invalidRows
     * @return void
     */
    private function cleanupLinks(array $invalidRows): void
    {
        if (empty($invalidRows)) {
            return;
        }

        $ids = $this->getRelationLinkIds();

        try {
            $parentRowIds = [];
            foreach ($invalidRows as $row) {
                $rowId = (int) ($row['id'] ?? 0);
                if ($rowId > 0) {
                    $parentRowIds[] = $rowId;
                }
            }

            if (! empty($parentRowIds)) {
                $this->db->table(TaskLinkModel::TABLE)
                    ->in('id', array_values(array_unique($parentRowIds)))
                    ->remove();
            }

            if ($ids['child_of'] > 0) {
                foreach ($invalidRows as $row) {
                    $parentId = (int) ($row['parent_task_id'] ?? 0);
                    $childId = (int) ($row['child_task_id'] ?? 0);

                    if ($parentId > 0 && $childId > 0) {
                        $this->db->table(TaskLinkModel::TABLE)
                            ->eq('link_id', $ids['child_of'])
                            ->eq('task_id', $childId)
                            ->eq('opposite_task_id', $parentId)
                            ->remove();
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to clean invalid native relations: '.$e->getMessage());
        }
    }

    /**
     * Load manual progress rows for the given task ids (degrades to none when
     * the progress table is missing/broken).
     *
     * @param  int[] $taskIds
     * @return array [task_id => int]
     */
    private function loadProgressRows(array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        try {
            $rows = $this->db->table(self::PROGRESS_TABLE)
                ->columns('task_id', 'progress')
                ->in('task_id', array_values(array_unique(array_map('intval', $taskIds))))
                ->findAll();

            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row['task_id']] = (int) $row['progress'];
            }

            return $map;
        } catch (\Throwable $e) {
            $this->logger->debug('LeanKanban: progress table unavailable: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Archive metadata rows grouped by swimlane id (degrades to none when the
     * archive table is missing/broken).
     *
     * @param  int $projectId
     * @return array
     */
    private function loadLaneArchiveMeta(int $projectId): array
    {
        try {
            $rows = $this->db->table(self::ARCHIVE_TABLE)->eq('project_id', $projectId)->findAll();

            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row['swimlane_id']] = $row;
            }

            return $map;
        } catch (\Throwable $e) {
            $this->logger->debug('LeanKanban: archive metadata table unavailable: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Archived-card metadata rows keyed by task id (degrades to none when the
     * archive table is missing/broken).
     *
     * @param  int[] $taskIds
     * @return array
     */
    private function loadCardArchiveMeta(array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        try {
            $rows = $this->db->table(self::CARD_ARCHIVE_TABLE)
                ->columns('task_id', 'archived_at', 'archived_by')
                ->in('task_id', array_values(array_unique(array_map('intval', $taskIds))))
                ->findAll();

            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row['task_id']] = $row;
            }

            return $map;
        } catch (\Throwable $e) {
            $this->logger->debug('LeanKanban: card archive metadata table unavailable: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Display name for a user id ('' when unknown / system).
     *
     * @param  int $userId
     * @return string
     */
    private function getUserDisplayName(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            $user = $this->userModel->getById($userId);

            if (empty($user)) {
                return '';
            }

            $name = trim((string) ($user['name'] ?? ''));

            return $name !== '' ? $name : (string) ($user['username'] ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Assignee name for single-field listings: name, falling back to username.
     *
     * @param  array $row
     * @return string
     */
    private function displayAssigneeName(array $row): string
    {
        $name = trim((string) ($row['assignee_name'] ?? ''));

        if ($name !== '') {
            return $name;
        }

        return (string) ($row['assignee_username'] ?? '');
    }

    /**
     * Get all rows of the project (active and closed) from the extended query.
     *
     * @param  int $projectId
     * @return array
     */
    private function getAllProjectTasks(int $projectId): array
    {
        $rows = $this->taskFinderModel->getExtendedQuery()
            ->eq(TaskModel::TABLE.'.project_id', $projectId)
            ->findAll();

        return is_array($rows) ? $rows : [];
    }

    /**
     * Get tags grouped by task id.
     *
     * @param  int[] $taskIds
     * @return array
     */
    private function loadTags(array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        try {
            $tags = $this->taskTagModel->getTagsByTaskIds($taskIds);
            return is_array($tags) ? $tags : [];
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: unable to load tags: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Column ids making up the "done" set: every column sharing the highest position.
     *
     * @param  array $columns Sorted project columns
     * @return array [column_id => true]
     */
    private function getDoneColumnIds(array $columns): array
    {
        $doneColumnIds = [];

        if (empty($columns)) {
            return $doneColumnIds;
        }

        $lastPosition = null;
        foreach ($columns as $column) {
            $position = (int) $column['position'];
            if ($lastPosition === null || $position > $lastPosition) {
                $lastPosition = $position;
            }
        }

        foreach ($columns as $column) {
            if ((int) $column['position'] === $lastPosition) {
                $doneColumnIds[(int) $column['id']] = true;
            }
        }

        return $doneColumnIds;
    }

    /**
     * Sort rows by position asc, id asc (stable and deterministic order).
     *
     * @param  array $items
     * @return array
     */
    private function sortByPositionThenId(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $position = ((int) ($a['position'] ?? 0)) <=> ((int) ($b['position'] ?? 0));

            if ($position !== 0) {
                return $position;
            }

            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        return array_values($items);
    }

    /**
     * Cross-driver truthiness for boolean-ish columns (SQLite/MySQL 0|1,
     * PostgreSQL t|f|bool).
     *
     * @param  mixed $value
     * @return bool
     */
    private function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return ! in_array(strtolower(trim($value)), ['', '0', 'f', 'false', 'n', 'no', 'off'], true);
        }

        return ! empty($value);
    }
}
