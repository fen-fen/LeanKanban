<?php
/**
 * LeanKanban — single card partial.
 *
 * Shared by the full board renderer and the single-card refresh endpoint so
 * both render exactly the same markup and derived card state. The caller owns
 * all board/lane/column aggregates; this partial renders only one card.
 *
 * Expected variables:
 *   $task (array), $kind ('parent'|'child'), $parentId (int), $parentTitle (string),
 *   $childrenTotal (int), $columns (array), $colors (array), $meta_fields (array),
 *   $can_write (bool)
 */
$lkE = function ($value): string {
    return $this->text->e((string) $value);
};
$lkA = static function (string $message, ...$args) use ($lkE): string {
    return $lkE(e($message, ...$args));
};
$lkNum = static function ($value): int {
    return max(0, (int) $value);
};

$lkExcerpt = static function ($value, int $limit = 140): string {
    $text = (string) $value;
    if (trim($text) === '') {
        return '';
    }
    $text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/[`*_~>#]+/u', ' ', $text) ?? $text;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') > $limit) {
            return rtrim(mb_substr($text, 0, $limit, 'UTF-8'), " \t\n\r\0\x0B,.;:，。；：、") . '…';
        }
    } elseif (strlen($text) > $limit) {
        return rtrim(substr($text, 0, $limit), " \t\n\r\0\x0B,.;:") . '…';
    }
    return $text;
};

$lkInitial = static function (string $name): string {
    $name = trim($name);
    if ($name === '') {
        return '·';
    }
    if (function_exists('mb_substr')) {
        return mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    }
    return strtoupper(substr($name, 0, 1));
};

$lkCardDateLabel = function (int $timestamp): string {
    if ($timestamp <= 0) {
        return '';
    }

    // Same convention as Kanboard's native task footer: midnight means a
    // date-only value; any other time is shown with the configured time format.
    return date('Hi', $timestamp) === '0000'
        ? (string) $this->dt->date($timestamp)
        : (string) $this->dt->datetime($timestamp);
};

$lkCardDateInput = static function (int $timestamp): string {
    return $timestamp > 0 ? date('Y-m-d\TH:i', $timestamp) : '';
};

/**
 * Human-readable value for one MetaMagik custom field, used on the card.
 * Returns the stored value when it is unknown/unmapped (never drops data).
 */
$lkFormatMetaValue = function (array $field, string $value): string {
    $type = (string) ($field['data_type'] ?? 'text');

    if ($type === 'date') {
        $timestamp = ctype_digit($value) ? (int) $value : strtotime($value);
        return $timestamp !== false && $timestamp > 0 ? (string) $this->dt->date($timestamp) : $value;
    }

    if ($type === 'number') {
        return (string) ($field['options'] ?? '').$value;
    }

    if ($type === 'check') {
        $selected = [];
        foreach (explode(',', $value) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $selected[$item] = true;
            }
        }
        $labels = [];
        foreach ((array) ($field['choices'] ?? []) as $choice) {
            $choiceValue = (string) ($choice['value'] ?? '');
            if ($choiceValue !== '' && isset($selected[$choiceValue])) {
                $labels[] = (string) ($choice['label'] ?? $choiceValue);
                unset($selected[$choiceValue]);
            }
        }
        foreach (array_keys($selected) as $rest) {
            $labels[] = (string) $rest;
        }
        return implode(', ', $labels);
    }

    if (in_array($type, ['list', 'radio', 'users', 'table', 'columneqcriteria'], true)) {
        foreach ((array) ($field['choices'] ?? []) as $choice) {
            if ((string) ($choice['value'] ?? '') === $value) {
                return (string) ($choice['label'] ?? $value);
            }
        }
    }

    return $value;
};

/**
 * Value stored in data-custom-fields for the edit dialog's native inputs.
 * MetaMagik dates are saved as Y-m-d strings (HTML date inputs need this).
 */
$lkMetaInputValue = function (array $field, string $value): string {
    if ((string) ($field['data_type'] ?? 'text') !== 'date' || $value === '') {
        return $value;
    }

    $timestamp = ctype_digit($value) ? (int) $value : strtotime($value);
    return $timestamp !== false && $timestamp > 0 ? date('Y-m-d', $timestamp) : '';
};

$lkColumns = is_array($columns ?? null) ? array_values($columns) : [];
$lkColumnCount = count($lkColumns);
$lkColumnIndex = [];
foreach ($lkColumns as $lkI => $lkColumn) {
    $lkColumnIndex[(int) ($lkColumn['id'] ?? 0)] = (int) $lkI;
}
$lkDoneColumnIds = [];
$lkLastColumnPosition = null;
foreach ($lkColumns as $lkDoneProbe) {
    $lkDonePos = (int) ($lkDoneProbe['position'] ?? 0);
    if ($lkLastColumnPosition === null || $lkDonePos > $lkLastColumnPosition) {
        $lkLastColumnPosition = $lkDonePos;
    }
}
if ($lkLastColumnPosition !== null) {
    foreach ($lkColumns as $lkDoneProbe) {
        if ((int) ($lkDoneProbe['position'] ?? 0) === $lkLastColumnPosition) {
            $lkDoneColumnIds[(int) ($lkDoneProbe['id'] ?? 0)] = true;
        }
    }
}
$lkColors = is_array($colors ?? null) ? $colors : [];
$lkMetaFields = is_array($meta_fields ?? null) ? array_values($meta_fields) : [];
$lkCanWrite = ! empty($can_write);
$lkTaskUrl = function ($taskId): string {
    return $this->url->href('TaskViewController', 'show', ['task_id' => (int) $taskId]);
};

$task = is_array($task ?? null) ? $task : [];
$kind = (string) ($kind ?? 'parent') === 'child' ? 'child' : 'parent';
$parentId = (int) ($parentId ?? 0);
$parentTitle = (string) ($parentTitle ?? '');
$childrenTotal = max(0, (int) ($childrenTotal ?? 0));

require_once __DIR__.'/_card_body.php';

$lkCardVars = compact(
    'lkE',
    'lkA',
    'lkExcerpt',
    'lkInitial',
    'lkNum',
    'lkCanWrite',
    'lkColumns',
    'lkColumnIndex',
    'lkColumnCount',
    'lkDoneColumnIds',
    'lkColors',
    'lkTaskUrl',
    'lkMetaFields',
    'lkCardDateLabel',
    'lkCardDateInput',
    'lkFormatMetaValue',
    'lkMetaInputValue',
    'task',
    'kind',
    'parentId',
    'parentTitle',
    'childrenTotal',
);

ob_start();
lean_kanban_render_card_body($lkCardVars);
echo ob_get_clean();
?>
