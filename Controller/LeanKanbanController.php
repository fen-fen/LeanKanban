<?php

namespace Kanboard\Plugin\LeanKanban\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;
use Kanboard\Model\SwimlaneModel;
use Kanboard\Model\TaskModel;

/**
 * LeanKanban controller.
 *
 * Read actions: show (full page), board (HTML partial) and archive (full page).
 * Write actions (POST + AJAX + reusable CSRF token): createLane, updateLane,
 * moveLane, deleteLane, createParent, createChild, updateCard, moveCard,
 * unlinkChild, updateProgress, addComment, archiveLane, archiveCard.
 * restoreLane and restoreCard are
 * regular form POSTs (+ reusable CSRF) with flash + redirect.
 *
 * Every URL generated for this controller carries project_id and plugin in the
 * query string: ProjectAuthorizationMiddleware only reads project_id from GET.
 */
class LeanKanbanController extends BaseController
{
    /**
     * Plugin name used in route parameters and template references.
     *
     * @var string
     */
    const PLUGIN = 'LeanKanban';

    /**
     * Full LeanKanban page.
     */
    public function show(): void
    {
        $project = $this->getProject();
        $board = $this->leanKanbanModel->getBoardData((int) $project['id']);

        $this->response->html($this->helper->layout->app(
            'LeanKanban:board/show',
            $this->buildViewVariables($project, $board)
        ));
    }

    /**
     * Board HTML partial (no layout) used by the JS to refresh #lk-board-region.
     */
    public function board(): void
    {
        $project = $this->getProject();
        $board = $this->leanKanbanModel->getBoardData((int) $project['id']);

        $this->response->html(
            $this->template->render('LeanKanban:board/_board', $this->buildViewVariables($project, $board))
        );
    }

    /**
     * One card's HTML, used after ordinary card edits/creates.
     *
     * This is deliberately card-only: board, lane and column aggregates are
     * not recalculated here and may stay stale until the next full board
     * refresh. On an unknown/inactive card, respond 404 so the client falls
     * back to the full board read.
     */
    public function card(): void
    {
        $project = $this->getProject();
        $projectId = (int) $project['id'];
        $taskId = $this->request->getIntegerParam('task_id');

        $card = $taskId > 0
            ? $this->leanKanbanModel->getCardRefreshData($projectId, $taskId)
            : null;

        if ($card === null) {
            $this->response->html('', 404);
            return;
        }

        $this->response->html($this->template->render('LeanKanban:board/_card', [
            'task' => $card['task'],
            'kind' => $card['kind'],
            'parentId' => $card['parent_id'],
            'parentTitle' => $card['parent_title'],
            'childrenTotal' => $card['children_total'],
            'columns' => $card['columns'],
            'colors' => $this->colorModel->getList(),
            'meta_fields' => $card['meta_fields'],
            'can_write' => $this->canWrite($projectId),
        ]));
    }

    /**
     * Archive page: every archived (inactive) lane with its cards, plus the
     * restore form. Read-only users can access it as well.
     */
    public function archive(): void
    {
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $this->response->html($this->helper->layout->app('LeanKanban:board/archive', [
            'project' => $project,
            'title' => $project['name'].' · '.t('Big task archive'),
            'archive' => $this->leanKanbanModel->getArchiveData($projectId),
            'card_archive' => $this->leanKanbanModel->getArchivedCardData($projectId),
            'can_write' => $this->canWrite($projectId),
            'can_delete' => $this->canDeleteLanes(),
            'csrf_token' => $this->token->getReusableCSRFToken(),
            'urls' => $this->buildUrls($projectId),
        ]));
    }

    /**
     * Create a swimlane ("大任务").
     */
    public function createLane(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $name = $this->trimText($this->getString('name'));
        $description = $this->getString('description');

        $errors = $this->validateLaneInput($name, $description);
        if (! empty($errors)) {
            $this->failValidation($errors);
            return;
        }

        try {
            $existing = $this->swimlaneModel->getByName($projectId, $name);
        } catch (\Throwable $e) {
            $this->logFailure('createLane', $e);
            $this->fail(t('Failed to create big task. Please try again later.'), 500);
            return;
        }

        if (! empty($existing)) {
            $this->fail(t('A big task with this name already exists. Choose another name.'), 409);
            return;
        }

        try {
            $laneId = (int) $this->swimlaneModel->create($projectId, $name, $description);
        } catch (\Throwable $e) {
            $this->logFailure('createLane', $e);
            $this->fail(t('Failed to create big task. Please try again later.'), 500);
            return;
        }

        if ($laneId <= 0) {
            // A concurrent request may have inserted the same name.
            try {
                if (! empty($this->swimlaneModel->getByName($projectId, $name))) {
                    $this->fail(t('A big task with this name already exists. Choose another name.'), 409);
                    return;
                }
            } catch (\Throwable $e) {
                $this->logFailure('createLane', $e);
            }

            $this->fail(t('Failed to create big task. Please try again later.'), 500);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'lane_id' => $laneId,
            'message' => e('Created big task "%s"', $name),
        ]);
    }

    /**
     * Update a swimlane ("大任务").
     */
    public function updateLane(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $swimlaneId = $this->getInt('swimlane_id');
        $name = $this->trimText($this->getString('name'));
        $description = $this->getString('description');

        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($swimlane) || (int) $swimlane['project_id'] !== $projectId) {
            $this->fail(t('Big task not found in the current project.'), 404);
            return;
        }

        $errors = $this->validateLaneInput($name, $description);
        if (! empty($errors)) {
            $this->failValidation($errors);
            return;
        }

        try {
            $existing = $this->swimlaneModel->getByName($projectId, $name);
        } catch (\Throwable $e) {
            $this->logFailure('updateLane', $e);
            $this->fail(t('Failed to update big task. Please try again later.'), 500);
            return;
        }

        if (! empty($existing) && (int) $existing['id'] !== $swimlaneId) {
            $this->fail(t('A big task with this name already exists. Choose another name.'), 409);
            return;
        }

        try {
            $updated = $this->swimlaneModel->update($swimlaneId, [
                'name' => $name,
                'description' => $description,
            ]);
        } catch (\Throwable $e) {
            $this->logFailure('updateLane', $e);
            $this->fail(t('Failed to update big task. Please try again later.'), 500);
            return;
        }

        if (! $updated) {
            $this->fail(t('Failed to update big task. Please try again later.'), 500);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'lane_id' => $swimlaneId,
            'message' => t('Big task updated'),
        ]);
    }

    /**
     * Delete a big task ("大任务") and all of its cards.
     *
     * Administrator-only: project managers/members/viewers have no delete
     * permission (UI controls are not rendered for them, and this endpoint
     * returns 403 even for direct requests). Active and archived lanes are
     * both supported; every task in the lane — active or closed, parent or
     * child — is removed together with the lane and its archive metadata.
     * Deleting the last active lane is allowed; the board shows its normal
     * empty state afterwards.
     */
    public function deleteLane(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        if (! $this->canDeleteLanes()) {
            $this->fail(t('Only administrators can delete big tasks.'), 403);
            return;
        }

        $swimlaneId = $this->getInt('swimlane_id');
        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($swimlane) || (int) $swimlane['project_id'] !== $projectId) {
            $this->fail(t('Big task not found in the current project.'), 404);
            return;
        }

        try {
            $deleted = $this->leanKanbanModel->deleteLaneCascade($projectId, $swimlaneId);
        } catch (\Throwable $e) {
            $this->logFailure('deleteLane', $e);
            $deleted = ['ok' => false, 'deleted_cards' => 0, 'closed_cards' => 0];
        }

        if (empty($deleted['ok'])) {
            $this->fail(t('Failed to delete big task. Please try again later.'), 500);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'lane_id' => $swimlaneId,
            'lane_name' => (string) $swimlane['name'],
            'deleted_cards' => (int) ($deleted['deleted_cards'] ?? 0),
            'closed_cards' => (int) ($deleted['closed_cards'] ?? 0),
            'message' => t('Big task deleted'),
        ]);
    }

    /**
     * Reorder a big task (swimlane) among the active lanes of the project.
     *
     * POST + AJAX + reusable CSRF. Fields: swimlane_id, position (1-based
     * target index among the active lanes). The native swimlanes.position
     * column is rewritten in one transaction by LeanKanbanModel::moveLane().
     */
    public function moveLane(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $swimlaneId = $this->getInt('swimlane_id');
        $position = $this->getInt('position');

        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($swimlane) || (int) $swimlane['project_id'] !== $projectId) {
            $this->fail(t('Big task not found in the current project.'), 404);
            return;
        }

        if (! $this->isActiveValue($swimlane['is_active'] ?? false)) {
            $this->fail(t('Archived big tasks cannot be reordered. Restore the big task first.'), 409);
            return;
        }

        if ($position < 1) {
            $this->fail(t('Invalid target position for the big task.'), 400);
            return;
        }

        try {
            $result = $this->leanKanbanModel->moveLane($projectId, $swimlaneId, $position);
        } catch (\Throwable $e) {
            $this->logFailure('moveLane', $e);
            $result = ['ok' => false, 'code' => 'error'];
        }

        if (empty($result['ok'])) {
            $code = (string) ($result['code'] ?? 'error');

            if ($code === 'not_found') {
                $this->fail(t('Big task not found in the current project.'), 404);
            } elseif ($code === 'inactive') {
                $this->fail(t('Archived big tasks cannot be reordered. Restore the big task first.'), 409);
            } elseif ($code === 'invalid_position') {
                $this->fail(t('Invalid target position for the big task.'), 400);
            } else {
                $this->fail(t('Failed to reorder big tasks. Refresh the board and try again.'), 500);
            }
            return;
        }

        $changed = ! empty($result['changed']);
        $newPosition = (int) $result['position'];

        $this->respondJson([
            'ok' => true,
            'changed' => $changed,
            'lane_id' => $swimlaneId,
            'position' => $newPosition,
            'order' => array_values(array_map('intval', (array) ($result['order'] ?? []))),
            'message' => $changed
                ? e('Moved big task "%s" to position %d', (string) $swimlane['name'], $newPosition)
                : t('The big task is already at this position.'),
        ]);
    }

    /**
     * Create a top-level parent card ("父卡片") in a lane/column.
     */
    public function createParent(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $swimlaneId = $this->getInt('swimlane_id');
        $columnId = $this->getInt('column_id');
        $title = $this->trimText($this->getString('title'));
        $description = $this->getString('description');
        $colorId = $this->resolveColorId();

        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($swimlane) || (int) $swimlane['project_id'] !== $projectId) {
            $this->fail(t('The selected big task does not exist or does not belong to the current project.'), 400);
            return;
        }

        $column = $columnId > 0 ? $this->columnModel->getById($columnId) : null;
        if (empty($column) || (int) $column['project_id'] !== $projectId) {
            $this->fail(t('The selected stage column does not exist or does not belong to the current project.'), 400);
            return;
        }

        $errors = $this->validateCardInput('parent', $title, $description);
        if (! empty($errors)) {
            $this->failValidation($errors);
            return;
        }

        $tagResult = $this->readCardTags($project);
        if (! empty($tagResult['errors'])) {
            $this->failValidation($tagResult['errors']);
            return;
        }
        $tagNames = $tagResult['names'];

        $dateResult = $this->readCardDates();
        $metaResult = $this->readCardMetaValues($projectId, 'create');
        $cardErrors = array_merge($dateResult['errors'], $metaResult['errors']);
        if (! empty($cardErrors)) {
            $this->failValidation($cardErrors);
            return;
        }

        try {
            $allowed = $this->helper->projectRole->canCreateTaskInColumn($projectId, $columnId);
        } catch (\Throwable $e) {
            $this->logFailure('createParent', $e);
            $allowed = false;
        }

        if (! $allowed) {
            $this->fail(t('You do not have permission to create cards in this column.'), 403);
            return;
        }

        try {
            $taskId = (int) $this->taskCreationModel->create([
                'project_id' => $projectId,
                'swimlane_id' => $swimlaneId,
                'column_id' => $columnId,
                'title' => $title,
                'description' => $description,
                'color_id' => $colorId,
                'tags' => $tagNames,
                'date_started' => $dateResult['date_started'],
                'date_due' => $dateResult['date_due'],
            ]);
        } catch (\Throwable $e) {
            $this->logFailure('createParent', $e);
            $this->fail(t('Failed to create parent card. Please try again later.'), 500);
            return;
        }

        if ($taskId <= 0) {
            $this->fail(t('Failed to create parent card. Please try again later.'), 500);
            return;
        }

        if (! $this->leanKanbanModel->saveCardMetaValues($taskId, $metaResult['values'])) {
            $this->rollbackFreshTask($taskId);
            $this->fail(t('Failed to save card custom fields. Please try again.'), 500);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'task_id' => $taskId,
            'swimlane_id' => $swimlaneId,
            'column_id' => $columnId,
            'tags' => $tagNames,
            'date_started' => $dateResult['date_started'],
            'date_due' => $dateResult['date_due'],
            'message' => t('Parent card created'),
        ]);
    }

    /**
     * Create a child card ("子卡片") linked to an active top-level parent card.
     *
     * The child inherits the parent's current swimlane/column. If the link row
     * cannot be inserted, the freshly created task is removed again.
     */
    public function createChild(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $parentTaskId = $this->getInt('parent_task_id');
        $title = $this->trimText($this->getString('title'));
        $description = $this->getString('description');
        $colorId = $this->resolveColorId();

        $parent = $parentTaskId > 0 ? $this->taskFinderModel->getById($parentTaskId) : null;
        if (empty($parent) || (int) $parent['project_id'] !== $projectId) {
            $this->fail(t('Parent card not found or was deleted. Refresh and try again.'), 404);
            return;
        }

        if (! $this->isActiveValue($parent['is_active'] ?? false)) {
            $this->fail(t('The parent card is archived; child cards cannot be added.'), 409);
            return;
        }

        try {
            $parentIsChild = $this->leanKanbanModel->isChild($parentTaskId);
        } catch (\Throwable $e) {
            $this->logFailure('createChild', $e);
            $this->fail(t('Failed to create child card. Please try again later.'), 500);
            return;
        }

        if ($parentIsChild) {
            $this->fail(t('Child cards can only be added to parent cards.'), 409);
            return;
        }

        $errors = $this->validateCardInput('child', $title, $description);
        if (! empty($errors)) {
            $this->failValidation($errors);
            return;
        }

        $tagResult = $this->readCardTags($project);
        if (! empty($tagResult['errors'])) {
            $this->failValidation($tagResult['errors']);
            return;
        }
        $tagNames = $tagResult['names'];

        $dateResult = $this->readCardDates();
        $metaResult = $this->readCardMetaValues($projectId, 'create');
        $cardErrors = array_merge($dateResult['errors'], $metaResult['errors']);
        if (! empty($cardErrors)) {
            $this->failValidation($cardErrors);
            return;
        }

        // The child inherits the parent's current lane and column.
        $columnId = (int) $parent['column_id'];
        $swimlaneId = (int) $parent['swimlane_id'];

        $column = $columnId > 0 ? $this->columnModel->getById($columnId) : null;
        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($column)
            || (int) $column['project_id'] !== $projectId
            || empty($swimlane)
            || (int) $swimlane['project_id'] !== $projectId
        ) {
            $this->fail(t('The parent card lane or stage column is invalid; the child card cannot be created.'), 400);
            return;
        }

        try {
            $allowed = $this->helper->projectRole->canCreateTaskInColumn($projectId, $columnId);
        } catch (\Throwable $e) {
            $this->logFailure('createChild', $e);
            $allowed = false;
        }

        if (! $allowed) {
            $this->fail(t('You do not have permission to create cards in this column.'), 403);
            return;
        }

        try {
            $childId = (int) $this->taskCreationModel->create([
                'project_id' => $projectId,
                'swimlane_id' => $swimlaneId,
                'column_id' => $columnId,
                'title' => $title,
                'description' => $description,
                'color_id' => $colorId,
                'tags' => $tagNames,
                'date_started' => $dateResult['date_started'],
                'date_due' => $dateResult['date_due'],
            ]);
        } catch (\Throwable $e) {
            $this->logFailure('createChild', $e);
            $this->fail(t('Failed to create child card. Please try again later.'), 500);
            return;
        }

        if ($childId <= 0) {
            $this->fail(t('Failed to create child card. Please try again later.'), 500);
            return;
        }

        if (! $this->leanKanbanModel->saveCardMetaValues($childId, $metaResult['values'])) {
            $this->rollbackFreshTask($childId);
            $this->fail(t('Failed to save card custom fields. Please try again.'), 500);
            return;
        }

        // Link insertion failure must roll back the child task (no orphan task).
        $linkId = $this->leanKanbanModel->createLink($projectId, $parentTaskId, $childId);
        if ($linkId === false) {
            $this->rollbackFreshTask($childId);
            $this->fail(t('Failed to link the child card. Creation was rolled back; please try again.'), 500);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'task_id' => $childId,
            'parent_task_id' => $parentTaskId,
            'tags' => $tagNames,
            'date_started' => $dateResult['date_started'],
            'date_due' => $dateResult['date_due'],
            'message' => t('Child card created'),
        ]);
    }

    /**
     * Update a parent/child card's content from the board: title, description,
     * color and tags. Column, swimlane, position, parent-child links, progress
     * and comments are intentionally untouched.
     *
     * POST + AJAX + reusable CSRF. Fields: task_id, title, description,
     * color_id and tags[] (names of existing assignable project tags).
     */
    public function updateCard(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $taskId = $this->getInt('task_id');
        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->fail(t('Card not found in the current project.'), 404);
            return;
        }

        if (! $this->isActiveValue($task['is_active'] ?? false)) {
            $this->fail(t('Closed or archived cards cannot be edited.'), 409);
            return;
        }

        $laneId = (int) ($task['swimlane_id'] ?? 0);
        $lane = $laneId > 0 ? $this->swimlaneModel->getById($laneId) : null;
        if (empty($lane)
            || (int) $lane['project_id'] !== $projectId
            || ! $this->isActiveValue($lane['is_active'] ?? false)
        ) {
            $this->fail(t('Archived big tasks cannot be edited. Restore the big task first.'), 409);
            return;
        }

        $title = $this->trimText($this->getString('title'));
        $description = $this->getString('description');
        $colorId = $this->resolveColorId();

        $kind = $this->leanKanbanModel->isChild($taskId) ? 'child' : 'parent';
        $errors = $this->validateCardInput($kind, $title, $description);
        if (! empty($errors)) {
            $this->failValidation($errors);
            return;
        }

        $tagResult = $this->readCardTags($project);
        if (! empty($tagResult['errors'])) {
            $this->failValidation($tagResult['errors']);
            return;
        }
        $tagNames = $tagResult['names'];

        $dateResult = $this->readCardDates();
        $metaResult = $this->readCardMetaValues($projectId, 'update');
        $cardErrors = array_merge($dateResult['errors'], $metaResult['errors']);
        if (! empty($cardErrors)) {
            $this->failValidation($cardErrors);
            return;
        }

        try {
            $allowed = $this->helper->projectRole->canUpdateTask($task);
        } catch (\Throwable $e) {
            $this->logFailure('updateCard', $e);
            $allowed = false;
        }

        if (! $allowed) {
            $this->fail(t('You do not have permission to edit this card.'), 403);
            return;
        }

        try {
            $cardUpdate = [
                'id' => $taskId,
                'project_id' => $projectId,
                'title' => $title,
                'description' => $description,
                'color_id' => $colorId,
                'tags' => $tagNames,
            ];
            if ($dateResult['provided_started']) {
                $cardUpdate['date_started'] = $dateResult['date_started'];
            }
            if ($dateResult['provided_due']) {
                $cardUpdate['date_due'] = $dateResult['date_due'];
            }
            $updated = $this->taskModificationModel->update($cardUpdate);
        } catch (\Throwable $e) {
            $this->logFailure('updateCard', $e);
            $updated = false;
        }

        if (! $updated) {
            $this->fail(t('Failed to update the card. Refresh the board and try again.'), 500);
            return;
        }

        if (! $this->leanKanbanModel->saveCardMetaValues($taskId, $metaResult['values'])) {
            $this->fail(t('Failed to save card custom fields. Please try again.'), 500);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'task_id' => $taskId,
            'card_kind' => $kind,
            'tags' => $tagNames,
            'date_started' => $dateResult['provided_started'] ? $dateResult['date_started'] : (int) ($task['date_started'] ?? 0),
            'date_due' => $dateResult['provided_due'] ? $dateResult['date_due'] : (int) ($task['date_due'] ?? 0),
            'message' => e('Updated card "%s"', $title),
        ]);
    }

    /**
     * Move a single card horizontally (same swimlane only).
     *
     * Uses TaskPositionModel::moveBottom for exactly this one task: children
     * and parents are never moved or linked/unlinked by this action.
     */
    public function moveCard(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $taskId = $this->getInt('task_id');
        $targetColumnId = $this->getInt('column_id');

        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->fail(t('Card not found in the current project.'), 404);
            return;
        }

        if (! $this->isActiveValue($task['is_active'] ?? false)) {
            $this->fail(t('Closed or archived cards cannot be moved.'), 409);
            return;
        }

        $targetColumn = $targetColumnId > 0 ? $this->columnModel->getById($targetColumnId) : null;
        if (empty($targetColumn) || (int) $targetColumn['project_id'] !== $projectId) {
            $this->fail(t('The target stage column does not exist or does not belong to the current project.'), 400);
            return;
        }

        $taskSwimlaneId = (int) $task['swimlane_id'];
        $requestedSwimlaneId = $this->getOptionalInt('swimlane_id');
        if ($requestedSwimlaneId !== null && $requestedSwimlaneId !== $taskSwimlaneId) {
            $this->fail(t('Cards can only be moved left or right within the same swimlane; moving across lanes is not allowed.'), 400);
            return;
        }

        $fromColumnId = (int) $task['column_id'];
        if ($fromColumnId === $targetColumnId) {
            $this->respondJson([
                'ok' => true,
                'changed' => false,
                'task_id' => $taskId,
                'from_column_id' => $fromColumnId,
                'to_column_id' => $targetColumnId,
                'message' => t('The card is already in this column.'),
            ]);
            return;
        }

        try {
            $canMove = $this->helper->projectRole->canMoveTask(
                $projectId,
                $fromColumnId,
                $targetColumnId,
                $task['owner_id']
            );
        } catch (\Throwable $e) {
            $this->logFailure('moveCard', $e);
            $canMove = false;
        }

        if (! $canMove) {
            $this->fail(t('You do not have permission to move this card.'), 403);
            return;
        }

        $fromColumnTitle = '';
        try {
            $fromColumn = $this->columnModel->getById($fromColumnId);
            if (! empty($fromColumn)) {
                $fromColumnTitle = (string) $fromColumn['title'];
            }
        } catch (\Throwable $e) {
            $this->logFailure('moveCard', $e);
        }

        $toColumnTitle = (string) $targetColumn['title'];

        try {
            $moved = $this->taskPositionModel->moveBottom(
                $projectId,
                $taskId,
                $taskSwimlaneId,
                $targetColumnId
            );
        } catch (\Throwable $e) {
            $this->logFailure('moveCard', $e);
            $this->fail(t('Failed to move the card. Refresh the board and try again.'), 500);
            return;
        }

        if (! $moved) {
            $this->fail(t('Failed to move the card. Refresh the board and try again.'), 500);
            return;
        }

        // Entering the done column => progress 100. Moving to any other column
        // never recalculates progress. Never let a progress write fail the move.
        try {
            $this->leanKanbanModel->syncProgressAfterMove(
                $projectId,
                $taskId,
                $fromColumnId,
                $targetColumnId,
                (int) $this->userSession->getId()
            );
        } catch (\Throwable $e) {
            $this->logFailure('moveCard', $e);
        }

        $this->respondJson([
            'ok' => true,
            'changed' => true,
            'task_id' => $taskId,
            'from_column_id' => $fromColumnId,
            'to_column_id' => $targetColumnId,
            'from_column_title' => $fromColumnTitle,
            'to_column_title' => $toColumnTitle,
            'message' => e('Moved #%d to "%s"', $taskId, $toColumnTitle),
        ]);
    }

    /**
     * Remove the parent/child relation. The task stays where it is and becomes
     * a top-level parent card again.
     */
    public function unlinkChild(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $taskId = $this->getInt('task_id');
        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->fail(t('The parent-child link no longer exists. It may have been removed; refresh and try again.'), 404);
            return;
        }

        try {
            $link = $this->leanKanbanModel->getLinkByChildId($taskId);
            if (empty($link) || (int) $link['project_id'] !== $projectId) {
                $this->fail(t('The parent-child link no longer exists. It may have been removed; refresh and try again.'), 404);
                return;
            }

            $removed = $this->leanKanbanModel->deleteLinkByChildId($taskId);
        } catch (\Throwable $e) {
            $this->logFailure('unlinkChild', $e);
            $this->fail(t('Failed to unlink the parent-child relation. Please try again later.'), 500);
            return;
        }

        if (! $removed) {
            $this->fail(t('The parent-child link no longer exists. It may have been removed; refresh and try again.'), 404);
            return;
        }

        $this->respondJson([
            'ok' => true,
            'task_id' => $taskId,
            'message' => t('Parent-child relation removed'),
        ]);
    }

    /**
     * Set the manual progress (0..100) of a parent or child card.
     */
    public function updateProgress(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $taskId = $this->getInt('task_id');
        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->fail(t('Card not found in the current project.'), 404);
            return;
        }

        $progress = $this->getStrictProgress();
        if ($progress === null) {
            $errors = ['progress' => [t('Progress must be an integer between 0 and 100.')]];
            $this->fail(t('Progress must be an integer between 0 and 100.'), 400, $errors);
            return;
        }

        $comment = $this->trimText($this->getString('comment'));
        if ($comment !== '' && $this->stringLength($comment) > 2000) {
            $this->failValidation(['comment' => [t('Comments cannot exceed 2000 characters.')]]);
            return;
        }

        $timeSpentRaw = $this->request->getRawValue('time_spent');
        $hasTimeSpent = $timeSpentRaw !== null;
        $timeSpent = 0.0;
        if ($hasTimeSpent) {
            $timeSpent = $this->parseTimeSpentValue($timeSpentRaw);
            if ($timeSpent === null) {
                $this->failValidation(['time_spent' => [t('Time spent must be between 0 and 999999.99 hours, with up to 2 decimals.')]]);
                return;
            }
        }

        $commentId = 0;
        $commentCount = 0;
        $inTransaction = false;

        try {
            // Progress and the optional comment are one user action: either
            // both are written or neither is.
            $this->db->startTransaction();
            $inTransaction = true;

            $saved = $this->leanKanbanModel->setTaskProgress(
                $projectId,
                $taskId,
                $progress,
                (int) $this->userSession->getId()
            );

            if (! $saved) {
                throw new \RuntimeException('unable to save progress');
            }

            if ($hasTimeSpent && abs($timeSpent - round((float) ($task['time_spent'] ?? 0), 2)) > 0.00001) {
                $taskUpdated = $this->taskModificationModel->update([
                    'id' => $taskId,
                    'project_id' => $projectId,
                    'time_spent' => $timeSpent,
                ]);

                if (! $taskUpdated) {
                    throw new \RuntimeException('unable to save time spent');
                }
            }

            if ($comment !== '') {
                $commentId = (int) $this->commentModel->create([
                    'task_id' => $taskId,
                    'user_id' => (int) $this->userSession->getId(),
                    'comment' => $comment,
                    'visibility' => Role::APP_USER,
                ]);

                if ($commentId <= 0) {
                    throw new \RuntimeException('unable to create comment');
                }
            }

            $this->db->closeTransaction();
            $inTransaction = false;
        } catch (\Throwable $e) {
            if ($inTransaction) {
                try {
                    $this->db->cancelTransaction();
                } catch (\Throwable $ignored) {
                    // Keep the original write failure as the reported error.
                }
            }

            $this->logFailure('updateProgress', $e);
            $message = $comment !== ''
                ? t('Failed to update progress and comment. Please try again later.')
                : t('Failed to update progress. Please try again later.');
            $this->fail($message, 500);
            return;
        }

        if ($commentId > 0) {
            try {
                $commentCount = (int) $this->commentModel->count($taskId);
            } catch (\Throwable $e) {
                $this->logFailure('updateProgress', $e);
            }
        }

        $payload = [
            'ok' => true,
            'task_id' => $taskId,
            'progress' => $progress,
            'message' => $comment !== '' ? t('Progress updated and comment posted') : t('Progress updated'),
        ];

        if ($comment !== '') {
            $payload['comment_id'] = $commentId;
            $payload['comment_count'] = $commentCount;
            $payload['comment_added'] = true;
        }

        if ($hasTimeSpent) {
            $payload['time_spent'] = $timeSpent;
        }

        $this->respondJson($payload);
    }

    /**
     * Add a comment to a parent or child card (native comments table).
     */
    public function addComment(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $taskId = $this->getInt('task_id');
        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->fail(t('Card not found in the current project.'), 404);
            return;
        }

        $comment = $this->trimText($this->getString('comment'));
        $errors = [];

        if ($comment === '') {
            $errors['comment'] = [t('Please enter a comment')];
        } elseif ($this->stringLength($comment) > 2000) {
            $errors['comment'] = [t('Comments cannot exceed 2000 characters.')];
        }

        if (! empty($errors)) {
            $this->failValidation($errors);
            return;
        }

        try {
            $commentId = (int) $this->commentModel->create([
                'task_id' => $taskId,
                'user_id' => (int) $this->userSession->getId(),
                'comment' => $comment,
                'visibility' => Role::APP_USER,
            ]);
        } catch (\Throwable $e) {
            $this->logFailure('addComment', $e);
            $commentId = 0;
        }

        if ($commentId <= 0) {
            $this->fail(t('Failed to post the comment. Please try again later.'), 500);
            return;
        }

        $commentCount = 0;
        try {
            $commentCount = (int) $this->commentModel->count($taskId);
        } catch (\Throwable $e) {
            $this->logFailure('addComment', $e);
        }

        $this->respondJson([
            'ok' => true,
            'task_id' => $taskId,
            'comment_id' => $commentId,
            'comment_count' => $commentCount,
            'message' => t('Comment posted'),
        ]);
    }

    /**
     * Archive a lane ("完成归档"): native disable + archive metadata.
     * Archiving the last active lane is allowed (the board shows its empty
     * state), but only when the big task is all completed: every active card
     * must be in a done column (closed cards count as completed).
     */
    public function archiveLane(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $swimlaneId = $this->getInt('swimlane_id');
        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($swimlane) || (int) $swimlane['project_id'] !== $projectId) {
            $this->fail(t('Big task not found in the current project.'), 404);
            return;
        }

        if (! $this->isActiveValue($swimlane['is_active'] ?? false)) {
            $this->fail(t('This big task is already archived. Refresh the board and try again.'), 409);
            return;
        }

        try {
            $eligibility = $this->leanKanbanModel->getLaneArchiveEligibility($projectId, $swimlaneId);
        } catch (\Throwable $e) {
            $this->logFailure('archiveLane', $e);
            $eligibility = ['eligible' => false, 'total_cards' => 0, 'pending_cards' => 0];
        }

        if (empty($eligibility['eligible'])) {
            $pending = (int) ($eligibility['pending_cards'] ?? 0);
            $total = (int) ($eligibility['total_cards'] ?? 0);

            if ($total === 0) {
                $this->fail(t('The empty swimlane has no tasks to archive. Delete the empty swimlane instead.'), 409);
                return;
            }

            $message = e('There are still %d unfinished cards. Move them all to the "Done" column before archiving.', $pending);
            $this->fail($message, 409, ['pending_cards' => [$message]]);
            return;
        }

        try {
            $archived = $this->leanKanbanModel->archiveLane(
                $projectId,
                $swimlaneId,
                (int) $this->userSession->getId()
            );
        } catch (\Throwable $e) {
            $this->logFailure('archiveLane', $e);
            $archived = false;
        }

        if (! $archived) {
            $this->fail(t('Failed to archive big task. Please try again later.'), 500);
            return;
        }

        $archiveCount = 0;
        try {
            $archiveCount = $this->leanKanbanModel->getArchivedLaneCount($projectId);
        } catch (\Throwable $e) {
            $this->logFailure('archiveLane', $e);
        }

        $laneName = (string) $swimlane['name'];

        $this->respondJson([
            'ok' => true,
            'swimlane_id' => $swimlaneId,
            'lane_name' => $laneName,
            'archive_count' => $archiveCount,
            'message' => e('Archived big task "%s"', $laneName),
        ]);
    }

    /**
     * Archive one completed parent/child card ("卡片归档").
     *
     * Both parent cards and child cards are supported; a card is eligible only
     * while it is active, its big task is active and it sits in a done column.
     * Native task status is used (is_active=0 + archive metadata), so progress,
     * links and comments stay untouched. Archiving a parent card does not
     * archive its active child cards (they keep the "archived parent" bar).
     */
    public function archiveCard(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $taskId = $this->getInt('task_id');
        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->fail(t('Card not found in the current project.'), 404);
            return;
        }

        try {
            $allowed = $this->helper->projectRole->canChangeTaskStatusInColumn(
                $projectId,
                (int) $task['column_id']
            );
        } catch (\Throwable $e) {
            $this->logFailure('archiveCard', $e);
            $allowed = false;
        }

        if (! $allowed) {
            $this->fail(t('You do not have permission to archive this card.'), 403);
            return;
        }

        try {
            $eligibility = $this->leanKanbanModel->getCardArchiveEligibility($projectId, $taskId);
        } catch (\Throwable $e) {
            $this->logFailure('archiveCard', $e);
            $eligibility = ['eligible' => false, 'reason' => 'not_done', 'card_kind' => ''];
        }

        if (empty($eligibility['eligible'])) {
            $reason = (string) ($eligibility['reason'] ?? '');

            if ($reason === 'archived') {
                $this->fail(t('This card is already archived. Refresh the board and try again.'), 409);
                return;
            }

            if ($reason === 'lane_archived') {
                $this->fail(t('This big task is archived; restore the big task before archiving its cards.'), 409);
                return;
            }

            $this->fail(e('Only cards in the "Done" column can be archived. Move the card to the "Done" column first.'), 409);
            return;
        }

        try {
            $archived = $this->leanKanbanModel->archiveCard(
                $projectId,
                $taskId,
                (int) $this->userSession->getId()
            );
        } catch (\Throwable $e) {
            $this->logFailure('archiveCard', $e);
            $archived = false;
        }

        if (! $archived) {
            $this->fail(t('Failed to archive the card. Please try again later.'), 500);
            return;
        }

        $cardArchiveCount = 0;
        try {
            $cardData = $this->leanKanbanModel->getArchivedCardData($projectId);
            $cardArchiveCount = (int) ($cardData['totals']['cards'] ?? 0);
        } catch (\Throwable $e) {
            $this->logFailure('archiveCard', $e);
        }

        $this->respondJson([
            'ok' => true,
            'task_id' => $taskId,
            'card_kind' => (string) ($eligibility['card_kind'] ?? ''),
            'card_archive_count' => $cardArchiveCount,
            'message' => e('Archived card "%s"', (string) $task['title']),
        ]);
    }

    /**
     * Restore an archived parent/child card from the archive page.
     *
     * Regular form POST (not AJAX): reusable CSRF from the POST body, flash
     * message and 302 redirect to the board on success. The card returns to the
     * column/position it had when archived. Cards of an archived big task
     * cannot be restored individually: restore the big task first.
     */
    public function restoreCard(): void
    {
        $this->checkReusableCSRFParam();

        if (! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }

        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $archiveUrl = $this->helper->url->to('LeanKanbanController', 'archive', [
            'project_id' => $projectId,
            'plugin' => self::PLUGIN,
        ]);
        $showUrl = $this->helper->url->to('LeanKanbanController', 'show', [
            'project_id' => $projectId,
            'plugin' => self::PLUGIN,
        ]);

        $taskId = $this->getInt('task_id');
        $task = $taskId > 0 ? $this->taskFinderModel->getById($taskId) : null;
        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            $this->response->html($this->helper->layout->app('app/notfound', [
                'title' => t('Page not found'),
                'no_layout' => false,
            ]), 404);
            return;
        }

        try {
            $allowed = $this->helper->projectRole->canChangeTaskStatusInColumn(
                $projectId,
                (int) $task['column_id']
            );
        } catch (\Throwable $e) {
            $this->logFailure('restoreCard', $e);
            $allowed = false;
        }

        if (! $allowed) {
            throw new AccessForbiddenException();
        }

        try {
            $restored = $this->leanKanbanModel->restoreCard($projectId, $taskId);
        } catch (\Throwable $e) {
            $this->logFailure('restoreCard', $e);
            $restored = false;
        }

        if (! $restored) {
            $this->flash->failure(t('Failed to restore the card. If its big task is archived, restore the big task first.'));
            $this->response->redirect($archiveUrl);
            return;
        }

        $this->flash->success(e('Restored card "%s"', (string) $task['title']));
        $this->response->redirect($showUrl);
    }

    /**
     * Restore an archived lane from the archive page.
     *
     * Regular form POST (not AJAX): reusable CSRF from the POST body, flash
     * message and 302 redirect to the board on success.
     */
    public function restoreLane(): void
    {
        $this->checkReusableCSRFParam();

        if (! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }

        $project = $this->getProject();
        $projectId = (int) $project['id'];

        $archiveUrl = $this->helper->url->to('LeanKanbanController', 'archive', [
            'project_id' => $projectId,
            'plugin' => self::PLUGIN,
        ]);

        $swimlaneId = $this->getInt('swimlane_id');
        $swimlane = $swimlaneId > 0 ? $this->swimlaneModel->getById($swimlaneId) : null;
        if (empty($swimlane) || (int) $swimlane['project_id'] !== $projectId) {
            // Ordinary form action: render a 404 error page for a missing or
            // foreign lane (CSRF failures still go through AccessForbidden).
            $this->response->html($this->helper->layout->app('app/notfound', [
                'title' => t('Page not found'),
                'no_layout' => false,
            ]), 404);
            return;
        }

        try {
            $restored = $this->leanKanbanModel->restoreLane($projectId, $swimlaneId);
        } catch (\Throwable $e) {
            $this->logFailure('restoreLane', $e);
            $restored = false;
        }

        if (! $restored) {
            $this->flash->failure(t('Failed to restore big task. Please try again later.'));
            $this->response->redirect($archiveUrl);
            return;
        }

        $showUrl = $this->helper->url->to('LeanKanbanController', 'show', [
            'project_id' => $projectId,
            'plugin' => self::PLUGIN,
        ]);

        $this->flash->success(e('Restored big task "%s"', (string) $swimlane['name']));
        $this->response->redirect($showUrl);
    }

    /**
     * Reject anything that is not an authenticated POST + AJAX + reusable CSRF
     * request. checkReusableCSRFParam() reads the POST body (not the query).
     *
     * @throws AccessForbiddenException
     */
    private function checkWriteRequest(): void
    {
        $this->checkReusableCSRFParam();

        if (! $this->request->isPost() || ! $this->request->isAjax()) {
            throw new AccessForbiddenException();
        }
    }

    /**
     * Shared view variables for show() and board().
     *
     * @param  array $project
     * @param  array $board
     * @return array
     */
    private function buildViewVariables(array $project, array $board): array
    {
        $projectId = (int) $project['id'];

        return [
            'project' => $project,
            'title' => $project['name'].' · '.t('Lean Kanban'),
            'board' => $board,
            'columns' => $board['columns'],
            'colors' => $this->colorModel->getList(),
            'default_color' => $this->colorModel->getDefaultColor(),
            'can_write' => $this->canWrite($projectId),
            'can_delete' => $this->canDeleteLanes(),
            'csrf_token' => $this->token->getReusableCSRFToken(),
            'urls' => $this->buildUrls($projectId),
            'project_tags' => $this->getProjectTagNames($project),
            'meta_fields' => $this->leanKanbanModel->getCardMetaFields($projectId),
        ];
    }

    /**
     * Tag names assignable to cards of the project (project tags plus optional
     * global tags, matching Kanboard's native tag field). De-duplicated.
     *
     * @param  array $project
     * @return string[]
     */
    private function getProjectTagNames(array $project): array
    {
        $projectId = (int) ($project['id'] ?? 0);
        $includeGlobal = ! array_key_exists('enable_global_tags', $project)
            || $this->isActiveValue($project['enable_global_tags']);

        try {
            $tags = $this->tagModel->getAssignableList($projectId, $includeGlobal);
        } catch (\Throwable $e) {
            $this->logFailure('projectTags', $e);
            return [];
        }

        $names = [];
        $seen = [];
        foreach ((array) $tags as $name) {
            $name = $this->trimText((string) $name);
            if ($name === '') {
                continue;
            }
            $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names[] = $name;
        }

        return $names;
    }

    /**
     * Read the tags posted for a card (`tags[]` checkbox names).
     *
     * Only tags that already exist for the project (project tags plus the
     * enabled global tags, i.e. the options offered by getProjectTagNames())
     * are accepted. Names are trimmed, matched case-insensitively and
     * de-duplicated. Unknown names are rejected instead of creating new tags:
     * new tags are added from Kanboard's native task details page only.
     *
     * @param  array $project
     * @return array{names:string[],errors:array<string,string[]>}
     */
    private function readCardTags(array $project): array
    {
        $selected = $this->request->getRawValue('tags');
        $names = [];

        if (is_array($selected)) {
            foreach ($selected as $value) {
                if (is_string($value)) {
                    $names[] = $value;
                }
            }
        } elseif (is_string($selected) && $selected !== '') {
            $names[] = $selected;
        }

        $assignable = [];
        foreach ($this->getProjectTagNames($project) as $existingName) {
            $assignable[$this->tagKey($existingName)] = $existingName;
        }

        $errors = [];
        $clean = [];
        $seen = [];

        foreach ($names as $name) {
            $name = $this->trimText((string) $name);
            if ($name === '') {
                continue;
            }

            $key = $this->tagKey($name);
            if (! isset($assignable[$key])) {
                $errors['tags'] = [t('Choose only existing project tags. Add tags on the task details page first.')];
                break;
            }

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = $assignable[$key];
        }

        return ['names' => $errors === [] ? $clean : [], 'errors' => $errors];
    }

    /**
     * Read and validate the optional start/end date-time posted for a card.
     *
     * Empty values clear the date. Both Kanboard's configured date formats and
     * the browser's datetime-local value (YYYY-MM-DDTHH:mm) are accepted; the
     * stored task columns stay native unix timestamps (date_started/date_due).
     *
     * `provided_*` records whether the request carried the field. This lets
     * updateCard() leave omitted dates untouched for older clients/API calls,
     * while an explicitly posted empty value still clears the date.
     *
     * @return array{date_started:int,date_due:int,provided_started:bool,provided_due:bool,errors:array<string,string[]>}
     */
    private function readCardDates(): array
    {
        $result = [
            'date_started' => 0,
            'date_due' => 0,
            'provided_started' => false,
            'provided_due' => false,
            'errors' => [],
        ];

        if ($this->request->getRawValue('date_started') !== null) {
            $result['provided_started'] = true;
            $dateStarted = trim($this->getString('date_started'));
            if ($dateStarted !== '') {
                $timestamp = $this->parseCardDateTime($dateStarted);
                if ($timestamp === null) {
                    $result['errors']['date_started'] = [t('Start time is invalid.')];
                } else {
                    $result['date_started'] = $timestamp;
                }
            }
        }

        if ($this->request->getRawValue('date_due') !== null) {
            $result['provided_due'] = true;
            $dateDue = trim($this->getString('date_due'));
            if ($dateDue !== '') {
                $timestamp = $this->parseCardDateTime($dateDue);
                if ($timestamp === null) {
                    $result['errors']['date_due'] = [t('End time is invalid.')];
                } else {
                    $result['date_due'] = $timestamp;
                }
            }
        }

        if ($result['errors'] === []
            && $result['date_started'] > 0
            && $result['date_due'] > 0
            && $result['date_due'] < $result['date_started']
        ) {
            $result['errors']['date_due'] = [t('End time cannot be earlier than start time.')];
        }

        return $result;
    }

    /**
     * Read and validate MetaMagik custom fields posted for a card.
     *
     * Field names follow MetaMagik's own convention (metamagikkey_<name>, and
     * metamagikkey_<name>[] for checkbox groups). Values are saved only for
     * configured fields of the current project; required fields are enforced.
     * On update, fields missing entirely from the request are left unchanged
     * (except checkbox groups, where no checked boxes means an empty value).
     *
     * @param  int    $projectId
     * @param  string $mode      "create" or "update"
     * @return array{values:array<string,string>,errors:array<string,string[]>}
     */
    private function readCardMetaValues(int $projectId, string $mode): array
    {
        $result = ['values' => [], 'errors' => []];
        $fields = $this->leanKanbanModel->getCardMetaFields($projectId);
        if ($fields === []) {
            return $result;
        }
        $metaSubmitted = $this->request->getRawValue('lk_meta_submitted') !== null;

        foreach ($fields as $field) {
            $key = (string) ($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $type = (string) ($field['data_type'] ?? 'text');
            $label = (string) ($field['label'] ?? $key);
            $inputName = 'metamagikkey_'.$key;
            $raw = $this->request->getRawValue($inputName);
            $isCheck = $type === 'check';

            if ($raw === null && $mode === 'update') {
                // Our dialogs carry lk_meta_submitted, so an absent checkbox
                // group means "nothing checked" (clear it). Without the marker
                // the request predates this feature: leave the field untouched.
                if (! $isCheck || ! $metaSubmitted) {
                    continue;
                }
            }
            if ($raw === null) {
                $raw = $isCheck ? [] : '';
            }

            $errorKey = $isCheck ? $inputName.'[]' : $inputName;
            $value = '';

            if ($isCheck) {
                $selected = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? [$raw] : []);
                $allowedValues = [];
                foreach ((array) ($field['choices'] ?? []) as $choice) {
                    $allowedValues[] = (string) ($choice['value'] ?? '');
                }
                $picked = [];
                $invalid = false;
                foreach ($selected as $item) {
                    if (! is_scalar($item)) {
                        $invalid = true;
                        continue;
                    }
                    $item = trim((string) $item);
                    if ($item === '') {
                        continue;
                    }
                    if (! in_array($item, $allowedValues, true)) {
                        $invalid = true;
                        continue;
                    }
                    $picked[$item] = true;
                }
                if ($invalid) {
                    $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                    continue;
                }
                $ordered = [];
                foreach ($allowedValues as $allowedValue) {
                    if (isset($picked[$allowedValue])) {
                        $ordered[$allowedValue] = true;
                    }
                }
                $value = implode(',', array_keys($ordered));
            } elseif (in_array($type, ['list', 'radio', 'users', 'table', 'columneqcriteria'], true)) {
                if (is_array($raw)) {
                    $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                    continue;
                }
                $value = trim((string) $raw);
                if ($value !== '') {
                    $allowedValues = [];
                    foreach ((array) ($field['choices'] ?? []) as $choice) {
                        $allowedValues[] = (string) ($choice['value'] ?? '');
                    }
                    if (! in_array($value, $allowedValues, true)) {
                        $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                        continue;
                    }
                }
            } elseif ($type === 'number') {
                if (is_array($raw)) {
                    $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                    continue;
                }
                $value = trim((string) $raw);
                if ($value !== '' && ! is_numeric($value)) {
                    $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                    continue;
                }
            } elseif ($type === 'date') {
                if (is_array($raw)) {
                    $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                    continue;
                }
                $value = trim((string) $raw);
                if ($value !== '') {
                    $normalized = $this->normalizeCardMetaDate($value);
                    if ($normalized === null) {
                        $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                        continue;
                    }
                    $value = $normalized;
                }
            } else {
                if (is_array($raw)) {
                    $result['errors'][$errorKey] = [t('%s has an invalid value', $label)];
                    continue;
                }
                $value = $type === 'textarea' ? (string) $raw : $this->trimText((string) $raw);
            }

            if (! empty($field['is_required']) && trim($value) === '') {
                $result['errors'][$errorKey] = [t('%s is required', $label)];
                continue;
            }

            $result['values'][$key] = $value;
        }

        return $result;
    }

    /**
     * Parse a card date-time posted by the browser or in Kanboard's configured
     * user format. Returns null for an invalid value; empty is handled by the
     * caller as "clear".
     *
     * @param  string $value
     * @return int|null
     */
    private function parseCardDateTime(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        // datetime-local uses "T" and may include seconds; Kanboard's parser
        // expects a space and its supported formats only use minute precision.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::\d{2}(?:\.\d+)?)?$/', $value, $matches)) {
            $value = $matches[1].' '.$matches[2];
        }

        try {
            $timestamp = (int) $this->dateParser->getTimestamp($value);
        } catch (\Throwable $e) {
            return null;
        }

        return $timestamp > 0 ? $timestamp : null;
    }

    /**
     * Normalize a MetaMagik "date" field value to the Y-m-d format expected by
     * its HTML date input. Returns null when the value is not a valid date.
     *
     * @param  string $value
     * @return string|null
     */
    private function normalizeCardMetaDate(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
            if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
                return null;
            }
            return sprintf('%04d-%02d-%02d', (int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        $timestamp = $this->parseCardDateTime($value);
        return $timestamp !== null ? date('Y-m-d', $timestamp) : null;
    }

    /**
     * Case-insensitive comparison key for a tag name.
     *
     * @param  string $name
     * @return string
     */
    private function tagKey(string $name): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    /**
     * Whether the current user may perform write actions in this project.
     *
     * @param  int $projectId
     * @return bool
     */
    private function canWrite(int $projectId): bool
    {
        return (bool) $this->helper->user->hasProjectAccess(
            'LeanKanbanController',
            'moveCard',
            $projectId
        );
    }

    /**
     * Whether the current user may delete a big task and all of its cards.
     *
     * Deliberately administrator-only (Kanboard application admin role, i.e.
     * `admin` in this installation). Project managers, project members and
     * viewers cannot delete big tasks, including empty ones.
     *
     * @return bool
     */
    private function canDeleteLanes(): bool
    {
        return (bool) $this->userSession->isAdmin();
    }

    /**
     * All LeanKanban URLs. Every one carries project_id (needed by
     * ProjectAuthorizationMiddleware, which reads GET only) and plugin.
     *
     * @param  int $projectId
     * @return array
     */
    private function buildUrls(int $projectId): array
    {
        $params = ['project_id' => $projectId, 'plugin' => self::PLUGIN];

        $url = function (string $action) use ($params): string {
            return $this->helper->url->to('LeanKanbanController', $action, $params);
        };

        return [
            'show' => $url('show'),
            'board' => $url('board'),
            'card' => $url('card'),
            'archive' => $url('archive'),
            'create_lane' => $url('createLane'),
            'update_lane' => $url('updateLane'),
            'move_lane' => $url('moveLane'),
            'delete_lane' => $url('deleteLane'),
            'create_parent' => $url('createParent'),
            'create_child' => $url('createChild'),
            'update_card' => $url('updateCard'),
            'move_card' => $url('moveCard'),
            'unlink_child' => $url('unlinkChild'),
            'update_progress' => $url('updateProgress'),
            'add_comment' => $url('addComment'),
            'archive_lane' => $url('archiveLane'),
            'restore_lane' => $url('restoreLane'),
            'archive_card' => $url('archiveCard'),
            'restore_card' => $url('restoreCard'),
        ];
    }

    /**
     * Validate lane name/description.
     *
     * @param  string $name
     * @param  string $description
     * @return array Field errors
     */
    private function validateLaneInput(string $name, string $description): array
    {
        $errors = [];

        if ($name === '') {
            $errors['name'] = [t('Please enter a big task name')];
        } elseif ($this->stringLength($name) > 120) {
            $errors['name'] = [t('Big task name cannot exceed 120 characters')];
        }

        if ($this->stringLength($description) > 2000) {
            $errors['description'] = [t('Description cannot exceed 2000 characters')];
        }

        return $errors;
    }

    /**
     * Validate card title/description (shared by parent and child cards).
     *
     * @param  string $title
     * @param  string $description
     * @return array Field errors
     */
    private function validateCardInput(string $kind, string $title, string $description): array
    {
        $errors = [];

        if ($title === '') {
            $errors['title'] = [$kind === 'child'
                ? t('Please enter a child card title')
                : t('Please enter a parent card title')];
        } elseif ($this->stringLength($title) > 255) {
            $errors['title'] = [$kind === 'child'
                ? t('Child card title cannot exceed 255 characters')
                : t('Parent card title cannot exceed 255 characters')];
        }

        if ($this->stringLength($description) > 5000) {
            $errors['description'] = [t('Description cannot exceed 5000 characters')];
        }

        return $errors;
    }

    /**
     * Return a valid Kanboard color key, falling back to the default color.
     *
     * @return string
     */
    private function resolveColorId(): string
    {
        $colorId = $this->trimText($this->getString('color_id'));
        $colors = $this->colorModel->getList();

        if ($colorId === '' || ! is_array($colors) || ! array_key_exists($colorId, $colors)) {
            return (string) $this->colorModel->getDefaultColor();
        }

        return $colorId;
    }

    /**
     * Read a scalar POST string value.
     *
     * @param  string $name
     * @return string
     */
    private function getString(string $name): string
    {
        $value = $this->request->getRawValue($name);
        return is_string($value) ? $value : '';
    }

    /**
     * Read a positive integer POST value (0 when missing/invalid).
     *
     * @param  string $name
     * @return int
     */
    private function getInt(string $name): int
    {
        $value = $this->request->getRawValue($name);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value !== '' && ctype_digit($value)) {
                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * Read an optional integer POST value.
     *
     * Returns null when the field is absent or empty. A non-numeric value is
     * reported as 0 so callers can treat it as "not the current swimlane".
     *
     * @param  string $name
     * @return int|null
     */
    private function getOptionalInt(string $name): ?int
    {
        $value = $this->request->getRawValue($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
            if (ctype_digit($value)) {
                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * Read the "progress" POST field strictly: an integer between 0 and 100.
     * Returns null when the value is missing, not an integer, or out of range.
     *
     * @return int|null
     */
    private function getStrictProgress(): ?int
    {
        $value = $this->request->getRawValue('progress');

        if (is_int($value)) {
            return $value >= 0 && $value <= 100 ? $value : null;
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '' || ! ctype_digit($value)) {
                return null;
            }

            $progress = (int) $value;

            return $progress >= 0 && $progress <= 100 ? $progress : null;
        }

        return null;
    }

    /**
     * Read the optional "time_spent" POST field (hours, 0..999999.99).
     *
     * Returns null for an invalid value. The caller distinguishes an omitted
     * field (keep the stored time) from an empty value (0 hours).
     *
     * @param  mixed $value
     * @return float|null
     */
    private function parseTimeSpentValue($value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return 0.0;
            }
            if (! preg_match('/^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/', $value)) {
                return null;
            }
            $number = (float) $value;
        } else {
            return null;
        }

        if (! is_finite($number) || $number < 0 || $number > 999999.99) {
            return null;
        }

        return round($number, 2);
    }

    /**
     * Trim ASCII and common Unicode (NBSP / ideographic) spaces.
     *
     * @param  string $value
     * @return string
     */
    private function trimText(string $value): string
    {
        $trimmed = preg_replace('/^[\s\x{00A0}\x{3000}]+|[\s\x{00A0}\x{3000}]+$/u', '', $value);

        if ($trimmed === null) {
            return trim($value);
        }

        return $trimmed;
    }

    /**
     * Character length (UTF-8 aware when mbstring is available).
     *
     * @param  string $value
     * @return int
     */
    private function stringLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return (int) mb_strlen($value, 'UTF-8');
        }

        return (int) strlen($value);
    }

    /**
     * Cross-driver truthiness for is_active columns.
     *
     * @param  mixed $value
     * @return bool
     */
    private function isActiveValue($value): bool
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
     * Send a JSON error payload.
     *
     * @param  string $message
     * @param  int    $status
     * @param  array  $errors
     * @return void
     */
    private function fail(string $message, int $status = 400, array $errors = []): void
    {
        $payload = ['ok' => false, 'message' => $message];

        if (! empty($errors)) {
            $payload['errors'] = $errors;
        }

        $this->response->json($payload, $status);
    }

    /**
     * Send a validation error payload (400) using the first field error as message.
     *
     * @param  array $errors
     * @return void
     */
    private function failValidation(array $errors): void
    {
        $first = reset($errors);
        $message = t('The submitted content is invalid');

        if (is_array($first) && isset($first[0])) {
            $message = (string) $first[0];
        } elseif (is_string($first) && $first !== '') {
            $message = $first;
        }

        $this->fail($message, 400, $errors);
    }

    /**
     * Send a successful JSON payload.
     *
     * @param  array $payload
     * @param  int   $status
     * @return void
     */
    private function respondJson(array $payload, int $status = 200): void
    {
        $this->response->json($payload, $status);
    }

    /**
     * Best-effort rollback of a freshly created task when a following step
     * (custom field save or child link insert) fails.
     *
     * @param  int $taskId
     * @return void
     */
    private function rollbackFreshTask(int $taskId): void
    {
        try {
            $removed = $this->taskModel->remove($taskId);
            if (! $removed) {
                $this->logger->error('LeanKanban: unable to roll back fresh task #'.$taskId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('LeanKanban: rollback of fresh task #'.$taskId.' failed: '.$e->getMessage());
        }
    }

    /**
     * Log an unexpected write failure without exposing internals to the client.
     *
     * @param  string     $action
     * @param  \Throwable $e
     * @return void
     */
    private function logFailure(string $action, \Throwable $e): void
    {
        try {
            $this->logger->error('LeanKanban '.$action.' failed: '.$e->getMessage());
        } catch (\Throwable $ignored) {
            // Never let logging break the JSON error response.
        }
    }
}
