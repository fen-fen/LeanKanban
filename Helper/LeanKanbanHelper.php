<?php

namespace Kanboard\Plugin\LeanKanban\Helper;

use Kanboard\Core\Base;
use Kanboard\Core\Translator;

/**
 * Template helper for the task-detail overrides (subtasks, analytics,
 * internal links) introduced in v1.2.0.
 *
 * It exposes the parent/child relations using the native internal links and
 * aggregates the time spent by the child cards for the parent analytics view.
 */
class LeanKanbanHelper extends Base
{
    /**
     * Relations of a task: its parent (if any) and its children (active + closed,
     * ordered by column position, task position, id).
     *
     * @param  array $task Task row (as returned by TaskFinderModel::getDetails)
     * @return array ['parent' => array|null, 'children' => array]
     */
    public function getTaskRelations(array $task): array
    {
        $projectId = (int) ($task['project_id'] ?? 0);
        $taskId = (int) ($task['id'] ?? 0);
        $result = ['parent' => null, 'children' => []];

        if ($projectId <= 0 || $taskId <= 0) {
            return $result;
        }

        try {
            $linksByChild = $this->leanKanbanModel->getValidLinksByChild($projectId);
        } catch (\Throwable $e) {
            return $result;
        }

        // Parent of this task (same project only).
        if (isset($linksByChild[$taskId])) {
            $parentId = (int) $linksByChild[$taskId]['parent_task_id'];

            try {
                $parent = $this->taskFinderModel->getDetails($parentId);
            } catch (\Throwable $e) {
                $parent = null;
            }

            if (! empty($parent) && (int) $parent['project_id'] === $projectId) {
                $progress = $this->leanKanbanModel->getProgressForTasks($projectId, [$parent]);
                $result['parent'] = [
                    'id' => $parentId,
                    'title' => (string) ($parent['title'] ?? ''),
                    'column_name' => (string) ($parent['column_title'] ?? ''),
                    'is_active' => $this->isActive($parent['is_active'] ?? false) ? 1 : 0,
                    'progress' => isset($progress[$parentId]) ? (int) $progress[$parentId]['progress'] : 0,
                ];
            }
        }

        $childData = $this->buildChildren($task, false);
        $result['children'] = $childData['children'];

        return $result;
    }

    /**
     * Aggregated analytics for a parent card ("含子卡片" scope).
     *
     * When the task has no children the values are identical to the native
     * single-task analytics (lead_time, cycle_time, time_spent_columns).
     *
     * @param  array $task Task row (as returned by TaskFinderModel::getDetails)
     * @return array
     */
    public function getAnalytics(array $task): array
    {
        $selfLead = 0;
        $selfCycle = 0;
        $selfColumns = [];

        try {
            $selfLead = (int) $this->taskAnalyticModel->getLeadTime($task);
            $selfCycle = (int) $this->taskAnalyticModel->getCycleTime($task);
            $selfColumns = $this->normalizeTimeSpentColumns($this->taskAnalyticModel->getTimeSpentByColumn($task));
        } catch (\Throwable $e) {
            // Keep safe zero values; the analytics template must not break.
        }

        $childData = $this->buildChildren($task, true);
        $children = $childData['children'];
        $rows = $childData['rows'];

        if (empty($children)) {
            return [
                'children' => [],
                'has_children' => false,
                'child_count' => 0,
                'lead_time' => $selfLead,
                'cycle_time' => $selfCycle,
                'time_spent_columns' => $selfColumns,
                'self_lead_time' => $selfLead,
                'self_cycle_time' => $selfCycle,
                'self_time_spent_columns' => $selfColumns,
                'children_lead_sum' => 0,
                'children_time_spent_total' => 0,
            ];
        }

        $now = time();
        $allRows = array_merge([$task], $rows);

        $creationStarts = [];
        $startedStarts = [];
        $ends = [];

        foreach ($allRows as $row) {
            $created = (int) ($row['date_creation'] ?? 0);
            if ($created > 0) {
                $creationStarts[] = $created;
            }

            $completed = (int) ($row['date_completed'] ?? 0);
            $ends[] = $completed > 0 ? $completed : $now;

            $started = (int) ($row['date_started'] ?? 0);
            if ($started > 0) {
                $startedStarts[] = $started;
            }
        }

        $end = ! empty($ends) ? max($ends) : $now;
        $start = ! empty($creationStarts) ? min($creationStarts) : 0;
        $leadTime = $start > 0 ? max(0, $end - $start) : 0;

        $startedStart = ! empty($startedStarts) ? min($startedStarts) : 0;
        $cycleTime = $startedStart > 0 ? max(0, $end - $startedStart) : 0;

        // Sum the per-column time spent of the parent and every child.
        $aggregatedColumns = $selfColumns;
        $indexById = [];
        foreach ($aggregatedColumns as $index => $column) {
            $indexById[(int) $column['id']] = $index;
        }

        foreach ($rows as $row) {
            try {
                $childColumns = $this->normalizeTimeSpentColumns($this->taskAnalyticModel->getTimeSpentByColumn($row));
            } catch (\Throwable $e) {
                $childColumns = [];
            }

            foreach ($childColumns as $column) {
                $columnId = (int) $column['id'];

                if (isset($indexById[$columnId])) {
                    $aggregatedColumns[$indexById[$columnId]]['time_spent'] += $column['time_spent'];
                } else {
                    $indexById[$columnId] = count($aggregatedColumns);
                    $aggregatedColumns[] = $column;
                }
            }
        }

        $childrenLeadSum = 0;
        $childrenTimeSpentTotal = 0;
        foreach ($children as $child) {
            $childrenLeadSum += (int) $child['lead_time'];
            $childrenTimeSpentTotal += (int) $child['column_time_total'];
        }

        return [
            'children' => $children,
            'has_children' => true,
            'child_count' => count($children),
            'lead_time' => $leadTime,
            'cycle_time' => $cycleTime,
            'time_spent_columns' => $aggregatedColumns,
            'self_lead_time' => $selfLead,
            'self_cycle_time' => $selfCycle,
            'self_time_spent_columns' => $selfColumns,
            'children_lead_sum' => $childrenLeadSum,
            'children_time_spent_total' => $childrenTimeSpentTotal,
        ];
    }

    /**
     * Build the children rows of a task (active + closed).
     *
     * @param  array $task
     * @param  bool  $withCycle Include cycle_time in each child (analytics)
     * @return array ['children' => array, 'rows' => array]
     */
    private function buildChildren(array $task, bool $withCycle): array
    {
        $projectId = (int) ($task['project_id'] ?? 0);
        $taskId = (int) ($task['id'] ?? 0);

        if ($projectId <= 0 || $taskId <= 0) {
            return ['children' => [], 'rows' => []];
        }

        try {
            $linksByChild = $this->leanKanbanModel->getValidLinksByChild($projectId);
        } catch (\Throwable $e) {
            return ['children' => [], 'rows' => []];
        }

        $childIds = [];
        foreach ($linksByChild as $childId => $link) {
            if ((int) $link['parent_task_id'] === $taskId) {
                $childIds[] = (int) $childId;
            }
        }

        if (empty($childIds)) {
            return ['children' => [], 'rows' => []];
        }

        $rows = [];
        foreach ($childIds as $childId) {
            try {
                $row = $this->taskFinderModel->getDetails($childId);
            } catch (\Throwable $e) {
                $row = null;
            }

            if (! empty($row) && (int) $row['project_id'] === $projectId) {
                $rows[] = $row;
            }
        }

        // Order: column position, task position, id.
        usort($rows, static function (array $a, array $b): int {
            $columnPosition = ((int) ($a['column_position'] ?? 0)) <=> ((int) ($b['column_position'] ?? 0));

            if ($columnPosition !== 0) {
                return $columnPosition;
            }

            $taskPosition = ((int) ($a['position'] ?? 0)) <=> ((int) ($b['position'] ?? 0));

            if ($taskPosition !== 0) {
                return $taskPosition;
            }

            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        $childTaskIds = [];
        foreach ($rows as $row) {
            $childTaskIds[] = (int) $row['id'];
        }

        try {
            $progress = $this->leanKanbanModel->getProgressForTasks($projectId, $rows);
        } catch (\Throwable $e) {
            $progress = [];
        }

        try {
            $comments = $this->leanKanbanModel->getCommentCounts($childTaskIds);
        } catch (\Throwable $e) {
            $comments = [];
        }

        $children = [];
        foreach ($rows as $row) {
            $children[] = $this->formatChildRow($row, $progress, $comments, $withCycle);
        }

        return ['children' => $children, 'rows' => $rows];
    }

    /**
     * Format one child row for the relations / analytics payload.
     *
     * @param  array $row
     * @param  array $progress
     * @param  array $comments
     * @param  bool  $withCycle
     * @return array
     */
    private function formatChildRow(array $row, array $progress, array $comments, bool $withCycle): array
    {
        $taskId = (int) $row['id'];

        $columnTimeTotal = 0;
        try {
            foreach ($this->taskAnalyticModel->getTimeSpentByColumn($row) as $column) {
                $columnTimeTotal += $column['time_spent'];
            }
        } catch (\Throwable $e) {
            $columnTimeTotal = 0;
        }

        $child = [
            'id' => $taskId,
            'title' => (string) ($row['title'] ?? ''),
            'column_name' => (string) ($row['column_title'] ?? ''),
            'column_position' => (int) ($row['column_position'] ?? 0),
            'is_active' => $this->isActive($row['is_active'] ?? false) ? 1 : 0,
            'date_completed' => (int) ($row['date_completed'] ?? 0),
            'progress' => isset($progress[$taskId]) ? (int) $progress[$taskId]['progress'] : 0,
            'nb_comments' => isset($comments[$taskId]) ? (int) $comments[$taskId] : 0,
            'assignee_name' => $this->displayAssigneeName($row),
            'time_spent' => (float) ($row['time_spent'] ?? 0),
            'time_estimated' => (float) ($row['time_estimated'] ?? 0),
            'lead_time' => (int) $this->taskAnalyticModel->getLeadTime($row),
            'column_time_total' => (int) round($columnTimeTotal),
        ];

        if ($withCycle) {
            $child['cycle_time'] = (int) $this->taskAnalyticModel->getCycleTime($row);
        }

        return $child;
    }

    /**
     * Normalize getTimeSpentByColumn() rows: int id, string title, numeric time.
     *
     * @param  array $columns
     * @return array
     */
    private function normalizeTimeSpentColumns(array $columns): array
    {
        $result = [];

        foreach ($columns as $column) {
            $result[] = [
                'id' => (int) ($column['id'] ?? 0),
                'title' => (string) ($column['title'] ?? ''),
                'time_spent' => is_numeric($column['time_spent'] ?? null) ? ($column['time_spent'] + 0) : 0,
            ];
        }

        return $result;
    }

    /**
     * Assignee display name: name, falling back to username.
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
     * Cross-driver truthiness for is_active values.
     *
     * @param  mixed $value
     * @return bool
     */
    private function isActive($value): bool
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

    /**
     * Render a small "!" trigger whose explanation is shown on hover/focus.
     *
     * The paragraph text is rendered in a hidden bubble next to the icon; the
     * browser layer (see Assets/js/lean-kanban.js) positions it without
     * affecting layout. Lines have already been translated by the caller.
     *
     * @param  string[] $lines
     * @return string
     */
    public function renderHelpTip(array $lines): string
    {
        $clean = [];

        foreach ($lines as $line) {
            $value = trim((string) $line);

            if ($value !== '') {
                $clean[] = $value;
            }
        }

        if ($clean === []) {
            return '';
        }

        $escape = static function ($value): string {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
        };

        $html = '<button type="button" class="lk-tip" aria-label="'.$escape(implode(' ', $clean)).'" aria-expanded="false">';
        $html .= '<i class="fa fa-exclamation-circle" aria-hidden="true"></i>';
        $html .= '<span class="lk-tip-bubble" role="tooltip" hidden>';

        foreach ($clean as $line) {
            $html .= '<span class="lk-tip-line">'.$escape($line).'</span>';
        }

        $html .= '</span></button>';

        return $html;
    }

    /**
     * All plugin messages for the current locale.
     *
     * Server-rendered copy uses t() directly. The browser layer receives this
     * map once through a data attribute (see getClientMessagesJson), which
     * keeps client-side messages in the same locale catalogues as PHP.
     *
     * @return array<string, string>
     */
    public function getClientMessages(): array
    {
        static $keys = null;

        if ($keys === null) {
            $catalog = require dirname(__DIR__) . '/Locale/en_US/translations.php';
            $keys = is_array($catalog) ? array_keys($catalog) : [];
        }

        $translator = Translator::getInstance();
        $messages = [];

        foreach ($keys as $key) {
            $messages[(string) $key] = (string) $translator->get((string) $key, (string) $key);
        }

        return $messages;
    }

    /**
     * JSON payload embedded in #lk-app / .lk-archive for the browser layer.
     *
     * JSON_HEX_* keeps the JSON safe inside a double-quoted HTML attribute even
     * before the attribute is escaped by the template.
     */
    public function getClientMessagesJson(): string
    {
        $json = json_encode(
            $this->getClientMessages(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return is_string($json) ? $json : '{}';
    }
}
