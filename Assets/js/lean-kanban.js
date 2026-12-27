/* global window, document, Element, HTMLFormElement, FormData, URLSearchParams */
/**
 * LeanKanban — 精益看板交互层（无 jQuery、无第三方依赖）
 *
 * - Pointer Events 独立拖拽：允许从卡片的任意非按钮区域（包括标题 <a>）按住；
 *   位移 > 6px 才进入拖拽；未拖动时绝不 preventDefault，链接点击保持原生可用。
 * - 拖拽结束后用一次性的捕获 click 监听 + 时间窗抑制误触发的 click。
 * - 原生 <dialog> 表单：fetch 提交、中文错误展示、成功后局部刷新。
 * - 局部刷新保存/恢复 .lk-board-scroller 的 scrollLeft。
 * - 所有页面初始化「!」悬浮说明；页面没有 #lk-app 时：归档页另初始化
 *   「大任务收起/展开」（localStorage: lk-archive-collapsed:{projectId}），
 *   其它页面只保留说明悬浮层，不产生看板交互副作用。
 */
(function () {
    'use strict';

    var DRAG_THRESHOLD = 6;
    var CLICK_SUPPRESS_MS = 420;

    var app = null;
    var region = null;
    var projectId = '';
    var canWrite = false;
    var canDelete = false;
    var urls = {};

    var busyCount = 0;
    var refreshTail = Promise.resolve();
    var collapsedIds = new Set();
    var announceTimer = 0;
    var suppressClickUntil = 0;
    var pointerPoison = null;
    var drag = null;
    var laneDrag = null;
    var lastDialogTrigger = null;
    var uiMessages = {};
    var activeHelpTip = null;
    var helpTipFrame = 0;
    var helpTipsReady = false;

    /* ---------------------------------------------------------------------
     * Small utilities
     * ------------------------------------------------------------------- */
    function nowMs() {
        return (window.performance && typeof window.performance.now === 'function')
            ? window.performance.now()
            : Date.now();
    }

    function toId(value) {
        var number = Number(value);
        return number > 0 && isFinite(number) ? String(Math.floor(number)) : '';
    }

    /**
     * Client copy comes from the same PHP locale catalogue as the server
     * templates. The current map is embedded once on #lk-app (board) or
     * .lk-archive (archive page) as a data attribute.
     */
    function loadUIMessages() {
        var root = document.getElementById('lk-app') || document.querySelector('.lk-archive');
        if (!root) {
            return;
        }
        var raw = root.getAttribute('data-lk-i18n');
        if (!raw) {
            return;
        }
        try {
            var parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                uiMessages = parsed;
            }
        } catch (parseError) {
            uiMessages = {};
        }
    }

    /**
     * Translate a client-side message.
     *
     * Supports the same printf-style %s / %d placeholders as the PHP catalogues
     * (including positional forms such as %2$s). When a translation is missing
     * the English source key is shown instead of an error or blank UI.
     */
    function lkT(key) {
        var text = Object.prototype.hasOwnProperty.call(uiMessages, key) ? uiMessages[key] : key;
        var args = Array.prototype.slice.call(arguments, 1);
        var next = 0;
        return String(text).replace(/%(?:(\d+)\$)?([%sd])/g, function (match, position, type) {
            if (type === '%') {
                return '%';
            }
            var index = position ? parseInt(position, 10) - 1 : next++;
            var value = args[index];
            return value === undefined || value === null ? '' : String(value);
        });
    }

    /* ---------------------------------------------------------------------
     * Explanatory tips: "!" triggers that reveal their text on hover/focus.
     * The bubble stays inside the trigger so it is clipped by neither the
     * board nor an open <dialog>; it is positioned with fixed coordinates.
     * ------------------------------------------------------------------- */
    function helpTipElement(target) {
        return target && target.closest ? target.closest('.lk-tip') : null;
    }

    function hideHelpTip(tip) {
        if (!tip) {
            return;
        }
        var bubble = tip.querySelector('.lk-tip-bubble');
        if (bubble) {
            bubble.hidden = true;
        }
        tip.classList.remove('is-open');
        tip.setAttribute('aria-expanded', 'false');
        if (activeHelpTip === tip) {
            activeHelpTip = null;
        }
    }

    function hideActiveHelpTip() {
        if (activeHelpTip) {
            hideHelpTip(activeHelpTip);
        }
    }

    function positionHelpTip(tip) {
        if (!tip) {
            return;
        }
        var bubble = tip.querySelector('.lk-tip-bubble');
        if (!bubble || bubble.hidden) {
            return;
        }
        var rect = tip.getBoundingClientRect();
        var bubbleRect = bubble.getBoundingClientRect();
        var edge = 8;
        var gap = 6;
        var viewportWidth = document.documentElement.clientWidth || window.innerWidth || 0;
        var viewportHeight = window.innerHeight || document.documentElement.clientHeight || 0;
        var width = Math.min(bubbleRect.width, Math.max(0, viewportWidth - edge * 2));
        var height = bubbleRect.height;
        var left = rect.left + (rect.width / 2) - (width / 2);
        left = Math.min(Math.max(left, edge), Math.max(edge, viewportWidth - edge - width));
        var spaceBelow = viewportHeight - rect.bottom - gap - edge;
        var spaceAbove = rect.top - gap - edge;
        var openBelow = spaceBelow >= height || spaceBelow >= spaceAbove;
        var top = openBelow ? rect.bottom + gap : rect.top - gap - height;
        if (top < edge) {
            top = edge;
        }
        if (top + height > viewportHeight - edge) {
            top = Math.max(edge, viewportHeight - edge - height);
        }
        bubble.style.left = Math.round(left) + 'px';
        bubble.style.top = Math.round(top) + 'px';
        bubble.setAttribute('data-placement', openBelow ? 'below' : 'above');
    }

    function showHelpTip(tip) {
        if (!tip) {
            return;
        }
        var bubble = tip.querySelector('.lk-tip-bubble');
        if (!bubble) {
            return;
        }
        if (activeHelpTip && activeHelpTip !== tip) {
            hideHelpTip(activeHelpTip);
        }
        bubble.hidden = false;
        tip.classList.add('is-open');
        tip.setAttribute('aria-expanded', 'true');
        activeHelpTip = tip;
        positionHelpTip(tip);
    }

    function scheduleHelpTipPosition() {
        if (!activeHelpTip || helpTipFrame) {
            return;
        }
        helpTipFrame = window.requestAnimationFrame(function () {
            helpTipFrame = 0;
            if (activeHelpTip) {
                positionHelpTip(activeHelpTip);
            }
        });
    }

    function initHelpTips() {
        if (helpTipsReady) {
            return;
        }
        helpTipsReady = true;
        document.addEventListener('mouseover', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            var tip = helpTipElement(target);
            if (tip) {
                showHelpTip(tip);
            }
        });
        document.addEventListener('mouseout', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            var tip = helpTipElement(target);
            if (!tip) {
                return;
            }
            var related = event.relatedTarget;
            if (related && tip.contains(related)) {
                return;
            }
            hideHelpTip(tip);
        });
        document.addEventListener('focusin', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            var tip = helpTipElement(target);
            if (tip) {
                showHelpTip(tip);
            }
        });
        document.addEventListener('focusout', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            var tip = helpTipElement(target);
            if (tip) {
                hideHelpTip(tip);
            }
        });
        document.addEventListener('click', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            var tip = helpTipElement(target);
            if (tip) {
                if (activeHelpTip === tip && event.pointerType === 'touch') {
                    hideHelpTip(tip);
                    return;
                }
                showHelpTip(tip);
                return;
            }
            if (activeHelpTip && (!target || !activeHelpTip.contains(target))) {
                hideActiveHelpTip();
            }
        });
        document.addEventListener('keydown', function (event) {
            if ((event.key === 'Escape' || event.key === 'Esc') && activeHelpTip) {
                event.preventDefault();
                event.stopPropagation();
                hideActiveHelpTip();
            }
        }, true);
        window.addEventListener('resize', scheduleHelpTipPosition);
        window.addEventListener('scroll', scheduleHelpTipPosition, true);
        document.addEventListener('animationend', scheduleHelpTipPosition, true);
    }

    function fieldValue(form, name) {
        if (!form || !form.elements) {
            return '';
        }
        var field = form.elements.namedItem(name);
        if (!field) {
            return '';
        }
        if (typeof field.value === 'string') {
            return field.value;
        }
        return '';
    }

    function setFieldValue(form, name, value) {
        if (!form || !form.elements) {
            return;
        }
        var field = form.elements.namedItem(name);
        if (field && typeof field.value !== 'undefined') {
            field.value = value == null ? '' : String(value);
        }
    }

    function setSubmitText(form, text) {
        if (!form) {
            return;
        }
        var submit = form.querySelector('button[type="submit"]');
        if (!submit) {
            return;
        }
        var label = submit.querySelector('.lk-btn-label');
        if (label) {
            label.textContent = text;
        }
        submit.setAttribute('aria-label', text);
        submit.setAttribute('title', text);
    }

    function armClickSuppression(ms) {
        var duration = typeof ms === 'number' ? ms : CLICK_SUPPRESS_MS;
        suppressClickUntil = Math.max(suppressClickUntil, nowMs() + duration);
        window.setTimeout(function () {
            if (suppressClickUntil && nowMs() >= suppressClickUntil) {
                suppressClickUntil = 0;
            }
        }, duration + 40);
    }

    function onSuppressClick(event) {
        if (!suppressClickUntil) {
            return;
        }
        if (nowMs() > suppressClickUntil) {
            suppressClickUntil = 0;
            return;
        }
        suppressClickUntil = 0;
        event.preventDefault();
        event.stopPropagation();
        if (typeof event.stopImmediatePropagation === 'function') {
            event.stopImmediatePropagation();
        }
    }

    function announce(message) {
        var live = document.getElementById('lk-live');
        if (!live) {
            return;
        }
        window.clearTimeout(announceTimer);
        live.textContent = '';
        announceTimer = window.setTimeout(function () {
            live.textContent = String(message || '');
        }, 30);
    }

    function toast(message, type) {
        var text = String(message == null ? '' : message).trim();
        if (!text) {
            return;
        }
        var container = document.getElementById('lk-toasts');
        if (!container) {
            return;
        }
        var kind = type === 'success' || type === 'error' ? type : 'info';
        while (container.children.length >= 2) {
            container.removeChild(container.firstElementChild);
        }
        var icons = {
            success: 'fa-check-circle',
            error: 'fa-exclamation-triangle',
            info: 'fa-info-circle'
        };
        var toastEl = document.createElement('div');
        toastEl.className = 'lk-toast lk-toast--' + kind;
        toastEl.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        toastEl.setAttribute('aria-atomic', 'true');
        var iconWrap = document.createElement('span');
        iconWrap.className = 'lk-toast-icon';
        iconWrap.setAttribute('aria-hidden', 'true');
        var icon = document.createElement('i');
        icon.className = 'fa ' + icons[kind];
        icon.setAttribute('aria-hidden', 'true');
        iconWrap.appendChild(icon);
        var textEl = document.createElement('span');
        textEl.className = 'lk-toast-text';
        textEl.textContent = text;
        toastEl.appendChild(iconWrap);
        toastEl.appendChild(textEl);
        container.appendChild(toastEl);
        window.setTimeout(function () {
            dismissToast(toastEl);
        }, kind === 'error' ? 4500 : 2800);
    }

    function dismissToast(el) {
        if (!el || !el.parentNode) {
            return;
        }
        el.classList.add('is-leaving');
        window.setTimeout(function () {
            if (el.parentNode) {
                el.parentNode.removeChild(el);
            }
        }, 210);
    }

    /* ---------------------------------------------------------------------
     * API client
     * ------------------------------------------------------------------- */
    function makeApiError(message, status, data) {
        var error = new Error(message);
        error.name = 'LkApiError';
        error.status = status || 0;
        error.data = data || null;
        return error;
    }

    function messageFromPayload(data) {
        if (!data || typeof data !== 'object') {
            return '';
        }
        if (typeof data.message === 'string' && data.message.trim() !== '') {
            return data.message.trim();
        }
        if (typeof data.error === 'string' && data.error.trim() !== '') {
            return data.error.trim();
        }
        var messages = [];
        var errors = data.errors;
        if (Array.isArray(errors)) {
            errors.forEach(function (item) {
                if (typeof item === 'string' && item.trim() !== '') {
                    messages.push(item.trim());
                }
            });
        } else if (errors && typeof errors === 'object') {
            Object.keys(errors).forEach(function (key) {
                var value = errors[key];
                if (Array.isArray(value)) {
                    value.forEach(function (item) {
                        if (typeof item === 'string' && item.trim() !== '') {
                            messages.push(item.trim());
                        }
                    });
                } else if (typeof value === 'string' && value.trim() !== '') {
                    messages.push(value.trim());
                }
            });
        }
        return messages.join(lkT('; '));
    }

    function httpFallbackMessage(status) {
        if (status === 400) {
            return lkT('Request parameters are invalid. Please check and try again.');
        }
        if (status === 401) {
            return lkT('Your session has expired. Sign in again and retry.');
        }
        if (status === 403) {
            return lkT('You do not have permission to perform this action. Refresh the page or contact the project administrator.');
        }
        if (status === 404) {
            return lkT('The requested endpoint or data does not exist. Refresh the page and try again.');
        }
        if (status === 409) {
            return lkT('This action conflicts with the current data. Refresh and try again.');
        }
        if (status === 419) {
            return lkT('The page has expired. Refresh the page and try again.');
        }
        if (status === 429) {
            return lkT('Too many requests. Please try again later.');
        }
        if (status >= 500) {
            return lkT('The server cannot process the request right now. Please try again later.');
        }
        if (status === 200) {
            return lkT('The server returned an unrecognized response. Refresh the page and try again.');
        }
        return lkT('The operation failed (HTTP %d). Please try again later.', status);
    }

    function normalizeApiMessage(status, message) {
        if (message && /[\u4e00-\u9fff]/.test(message)) {
            return message;
        }
        if (status === 403) {
            if (message && /csrf|token/i.test(message)) {
                return lkT('The page has expired or the security check failed. Refresh the page and try again.');
            }
            if (!message || /forbidden|denied|not allowed|not permitted/i.test(message)) {
                return lkT('You do not have permission to perform this action. Refresh the page or contact the project administrator.');
            }
        }
        if (message && /csrf|token/i.test(message) && (status === 400 || status === 419)) {
            return lkT('The page has expired or the security check failed. Refresh the page and try again.');
        }
        return message;
    }

    async function postForm(url, params) {
        if (!url) {
            throw makeApiError(lkT('The request URL is missing. Refresh the page and try again.'), 0, null);
        }
        var response;
        try {
            response = await window.fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json, text/plain, */*',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: params instanceof URLSearchParams ? params.toString() : String(params || '')
            });
        } catch (networkError) {
            throw makeApiError(lkT('Network error. Check your connection and try again.'), 0, null);
        }

        var raw = '';
        try {
            raw = await response.text();
        } catch (readError) {
            raw = '';
        }
        var data = null;
        if (raw) {
            try {
                data = JSON.parse(raw);
            } catch (parseError) {
                data = null;
            }
        }
        if (response.ok && data && data.ok === true) {
            return data;
        }
        var payloadMessage = messageFromPayload(data);
        var message = normalizeApiMessage(response.status, payloadMessage);
        if (message) {
            throw makeApiError(message, response.status, data);
        }
        throw makeApiError(httpFallbackMessage(response.status), response.status, data);
    }

    function getCsrfToken() {
        if (!app) {
            return '';
        }
        var input = app.querySelector('form.lk-form input[name="csrf_token"]')
            || app.querySelector('input[name="csrf_token"]');
        return input ? String(input.value || '') : '';
    }

    /* ---------------------------------------------------------------------
     * Dialogs
     * ------------------------------------------------------------------- */
    function dialogForm(dialog) {
        return dialog ? dialog.querySelector('form.lk-form') : null;
    }

    function resetDialog(dialog) {
        if (!dialog) {
            return;
        }
        var form = dialogForm(dialog);
        if (form) {
            setFormBusy(form, false);
            clearInvalid(form);
            clearFormError(form);
        }
        closeTagPickers(dialog);
        hideActiveHelpTip();
    }

    function openDialog(dialog) {
        if (!dialog) {
            return;
        }
        if (!dialog.open) {
            if (typeof dialog.showModal === 'function') {
                try {
                    dialog.showModal();
                } catch (showError) {
                    dialog.setAttribute('open', '');
                }
            } else {
                dialog.setAttribute('open', '');
            }
        }
        // Native showModal() focuses [autofocus] and may scroll the inner
        // dialog card to it. Tall card dialogs (dates + custom fields) should
        // still open at their header; the explicit focus below avoids scrolling.
        var dialogScroller = dialog.querySelector('.lk-dialog-card');
        if (dialogScroller) {
            dialogScroller.scrollTop = 0;
        }
        var focusTarget = dialog.querySelector('[autofocus]')
            || dialog.querySelector('.lk-input, .lk-select, .lk-textarea, button[type="submit"]');
        if (focusTarget) {
            window.requestAnimationFrame(function () {
                if (!dialog.open) {
                    return;
                }
                try {
                    focusTarget.focus({ preventScroll: true });
                    if (focusTarget.tagName === 'INPUT' && (focusTarget.type === 'text' || focusTarget.type === 'number') && typeof focusTarget.select === 'function') {
                        focusTarget.select();
                    }
                } catch (focusError) {
                    /* ignore focus quirks */
                }
            });
        }
    }

    function closeDialog(dialog, force) {
        if (!dialog || !dialog.open) {
            return;
        }
        var form = dialogForm(dialog);
        if (!force && form && form.dataset.busy === '1') {
            return;
        }
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
            resetDialog(dialog);
        }
    }

    function rememberDialogTrigger(action, trigger) {
        if (!trigger) {
            return;
        }
        lastDialogTrigger = {
            action: action,
            element: trigger,
            swimlaneId: trigger.getAttribute('data-swimlane-id') || '',
            columnId: trigger.getAttribute('data-column-id') || '',
            taskId: trigger.getAttribute('data-task-id') || '',
            parentId: trigger.getAttribute('data-parent-id') || ''
        };
    }

    function hasUsableFocus() {
        var active = document.activeElement;
        if (!active || active === document.body || active === document.documentElement || !document.contains(active)) {
            return false;
        }
        var ownerDialog = active.closest ? active.closest('dialog.lk-dialog') : null;
        if (ownerDialog && !ownerDialog.open) {
            return false;
        }
        return true;
    }

    // Native <dialog> restores focus to the element that was focused before
    // showModal(). If a background refresh replaced that trigger (e.g. after a
    // 409 we refresh the board while the dialog stays open), re-resolve the
    // equivalent control so focus does not fall back to <body>.
    function restoreDialogFocus() {
        if (hasUsableFocus()) {
            lastDialogTrigger = null;
            return;
        }
        var info = lastDialogTrigger;
        lastDialogTrigger = null;
        if (!info) {
            return;
        }
        var el = null;
        if (info.element && info.element.isConnected) {
            el = info.element;
        }
        if (!el && region) {
            var selector = '';
            if (info.action === 'edit-lane' && info.swimlaneId) {
                selector = '.lk-lane[data-swimlane-id="' + toId(info.swimlaneId) + '"] [data-action="edit-lane"]';
            } else if (info.action === 'new-parent' && info.swimlaneId && info.columnId) {
                selector = '.lk-add-parent[data-swimlane-id="' + toId(info.swimlaneId) + '"][data-column-id="' + toId(info.columnId) + '"]';
            } else if (info.action === 'new-parent' && info.swimlaneId) {
                selector = '.lk-lane[data-swimlane-id="' + toId(info.swimlaneId) + '"] [data-action="new-parent"]';
            } else if (info.action === 'new-child' && info.parentId) {
                selector = '.lk-card[data-task-id="' + toId(info.parentId) + '"] [data-action="new-child"]';
            } else if (info.action === 'unlink-child' && info.taskId) {
                var unlinkCard = region.querySelector('.lk-card[data-task-id="' + toId(info.taskId) + '"]');
                el = unlinkCard
                    ? (unlinkCard.querySelector('[data-action="unlink-child"]') || unlinkCard.querySelector('.lk-card-link'))
                    : null;
            } else if ((info.action === 'edit-progress' || info.action === 'add-comment') && info.taskId) {
                var actionCard = region.querySelector('.lk-card[data-task-id="' + toId(info.taskId) + '"]');
                el = actionCard
                    ? actionCard.querySelector('[data-action="' + info.action + '"]')
                    : null;
            } else if (info.action === 'archive-lane' && info.swimlaneId) {
                el = region.querySelector('.lk-lane[data-swimlane-id="' + toId(info.swimlaneId) + '"] [data-action="archive-lane"]');
            }
            if (selector) {
                el = region.querySelector(selector);
            }
            if (!el && info.action === 'delete-lane') {
                el = region.querySelector('.lk-lane [data-action="edit-lane"]') || region.querySelector('.lk-lane-toggle');
            }
        }
        if (!el && app) {
            el = app.querySelector('[data-action="new-lane"]');
        }
        if (el) {
            try {
                el.focus({ preventScroll: true });
            } catch (focusError) {
                try {
                    el.focus();
                } catch (focusError2) {
                    /* ignore */
                }
            }
        }
    }

    function focusRefreshFallback() {
        if (document.querySelector('dialog.lk-dialog[open]')) {
            return;
        }
        if (hasUsableFocus()) {
            return;
        }
        var el = region.querySelector('.lk-lane-toggle')
            || region.querySelector('.lk-add-parent')
            || (app ? app.querySelector('[data-action="new-lane"]') : null);
        if (el) {
            try {
                el.focus({ preventScroll: true });
            } catch (focusError) {
                try {
                    el.focus();
                } catch (focusError2) {
                    /* ignore */
                }
            }
        }
    }

    function openLaneDialog(mode, context) {
        var dialog = document.getElementById('lk-lane-dialog');
        var form = document.getElementById('lk-lane-form');
        if (!dialog || !form) {
            return;
        }
        var ctx = context || {};
        var isEdit = mode === 'edit';
        resetDialog(dialog);
        form.reset();
        form.dataset.mode = isEdit ? 'edit' : 'create';
        form.setAttribute('action', isEdit ? (urls.updateLane || '') : (urls.createLane || ''));
        setFieldValue(form, 'swimlane_id', isEdit ? (ctx.swimlaneId || '') : '');
        var nameInput = document.getElementById('lk-lane-name');
        var descInput = document.getElementById('lk-lane-description');
        if (nameInput) {
            nameInput.value = isEdit ? (ctx.name || '') : '';
        }
        if (descInput) {
            descInput.value = isEdit ? (ctx.description || '') : '';
        }
        var title = document.getElementById('lk-lane-dialog-title');
        if (title) {
            title.textContent = isEdit ? lkT('Edit big task') : lkT('New big task');
        }
        setSubmitText(form, isEdit ? lkT('Save changes') : lkT('Create big task'));
        openDialog(dialog);
    }

    /* ---- v1.2.5: tag picker (create-parent / create-child / edit-card) ---- */
    function readProjectTags() {
        if (!region) {
            return [];
        }
        var board = region.querySelector('.lk-board[data-project-tags]');
        if (!board) {
            return [];
        }
        try {
            var parsed = JSON.parse(board.getAttribute('data-project-tags') || '[]');
            if (!Array.isArray(parsed)) {
                return [];
            }
            return parsed.map(function (name) {
                return String(name);
            });
        } catch (parseError) {
            return [];
        }
    }

    function renderTagOptions(container, selected) {
        if (!container) {
            return;
        }
        var tags = readProjectTags();
        var chosen = {};
        (Array.isArray(selected) ? selected : []).forEach(function (name) {
            chosen[String(name).toLowerCase()] = true;
        });
        while (container.firstChild) {
            container.removeChild(container.firstChild);
        }
        if (!tags.length) {
            var empty = document.createElement('p');
            empty.className = 'lk-tag-options-empty';
            empty.textContent = lkT('No project tags yet. Add tags on the task details page first.');
            container.appendChild(empty);
        } else {
            tags.forEach(function (name) {
                var label = document.createElement('label');
                label.className = 'lk-tag-option';
                var input = document.createElement('input');
                input.type = 'checkbox';
                input.name = 'tags[]';
                input.value = name;
                input.checked = !!chosen[String(name).toLowerCase()];
                var caption = document.createElement('span');
                caption.className = 'lk-tag-option-name';
                caption.textContent = name;
                label.appendChild(input);
                label.appendChild(caption);
                container.appendChild(label);
            });
        }
        updateTagPickerSummary(tagPickerOf(container));
    }

    function selectedTagNames(container) {
        var names = [];
        if (!container) {
            return names;
        }
        container.querySelectorAll('input[name="tags[]"]:checked').forEach(function (input) {
            names.push(String(input.value || ''));
        });
        return names;
    }

    function tagPickerOf(container) {
        return container && container.closest ? container.closest('[data-tag-picker]') : null;
    }

    /**
     * v1.2.7: the tag picker is a dropdown multi-select. The trigger shows the
     * current selection and the panel of checkboxes stays open while the user
     * tick several tags.
     */
    function setTagPickerOpen(picker, open) {
        if (!picker) {
            return;
        }
        var trigger = picker.querySelector('[data-tag-toggle]');
        var panel = picker.querySelector('[data-tag-options]');
        if (!trigger || !panel) {
            return;
        }
        var next = !!open;
        picker.classList.toggle('is-open', next);
        panel.hidden = !next;
        trigger.setAttribute('aria-expanded', next ? 'true' : 'false');
    }

    function closeTagPickers(root) {
        var scope = root && root.querySelectorAll ? root : app;
        if (!scope || !scope.querySelectorAll) {
            return;
        }
        scope.querySelectorAll('[data-tag-picker].is-open').forEach(function (picker) {
            setTagPickerOpen(picker, false);
        });
    }

    function updateTagPickerSummary(picker) {
        if (!picker) {
            return;
        }
        var summary = picker.querySelector('[data-tag-summary]');
        if (!summary) {
            return;
        }
        var names = selectedTagNames(picker);
        var text = names.length ? names.join(', ') : lkT('Select tags…');
        summary.textContent = text;
        summary.classList.toggle('is-placeholder', !names.length);
        summary.setAttribute('title', text);
    }

    /**
     * The tag panel is position:fixed so opening it overlays the dialog instead
     * of pushing the form taller. Anchor it to the trigger, flipping above the
     * trigger when there is not enough room below.
     */
    function positionTagPicker(picker) {
        if (!picker || !picker.classList.contains('is-open')) {
            return;
        }
        var trigger = picker.querySelector('[data-tag-toggle]');
        var panel = picker.querySelector('[data-tag-options]');
        if (!trigger || !panel || panel.hidden) {
            return;
        }
        var rect = trigger.getBoundingClientRect();
        var gap = 4;
        var edge = 8;
        var viewportWidth = window.innerWidth || document.documentElement.clientWidth || 0;
        var viewportHeight = window.innerHeight || document.documentElement.clientHeight || 0;
        var spaceBelow = viewportHeight - rect.bottom - gap - edge;
        var spaceAbove = rect.top - gap - edge;
        var openBelow = spaceBelow >= 160 || spaceBelow >= spaceAbove;
        var available = Math.max(80, Math.min(220, openBelow ? spaceBelow : spaceAbove));
        var width = Math.max(0, Math.min(rect.width, viewportWidth - edge * 2));
        var left = Math.min(Math.max(rect.left, edge), Math.max(edge, viewportWidth - edge - width));
        panel.style.left = left + 'px';
        panel.style.width = width + 'px';
        panel.style.maxHeight = available + 'px';
        if (openBelow) {
            panel.style.top = (rect.bottom + gap) + 'px';
            panel.style.bottom = 'auto';
            panel.setAttribute('data-placement', 'below');
        } else {
            panel.style.top = 'auto';
            panel.style.bottom = (viewportHeight - rect.top + gap) + 'px';
            panel.setAttribute('data-placement', 'above');
        }
    }

    function scheduleTagPickerPosition() {
        if (!app) {
            return;
        }
        var openPicker = app.querySelector('[data-tag-picker].is-open');
        if (!openPicker) {
            return;
        }
        window.requestAnimationFrame(function () {
            positionTagPicker(openPicker);
        });
    }

    function toggleTagPicker(trigger) {
        var picker = tagPickerOf(trigger);
        if (!picker) {
            return;
        }
        var willOpen = !picker.classList.contains('is-open');
        closeTagPickers(app);
        setTagPickerOpen(picker, willOpen);
        if (willOpen) {
            positionTagPicker(picker);
            window.requestAnimationFrame(function () {
                positionTagPicker(picker);
            });
        }
    }

    /**
     * Rebuild every tag picker from the (possibly refreshed) board tag list,
     * keeping the current selection. Called after each board refresh so tag
     * changes made on the task details page show up in the dialogs immediately.
     */
    function syncTagPickers() {
        if (!app) {
            return;
        }
        app.querySelectorAll('[data-tag-options]').forEach(function (container) {
            renderTagOptions(container, selectedTagNames(container));
        });
    }

    /* ---- v1.2.8: MetaMagik custom fields (shared create/edit dialogs) ---- */
    function readCardCustomFields(card) {
        if (!card) {
            return {};
        }
        try {
            var parsed = JSON.parse(card.getAttribute('data-custom-fields') || '{}');
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                return parsed;
            }
        } catch (parseError) {
            /* fall through to an empty map */
        }
        return {};
    }

    /**
     * Fill (or clear) the MetaMagik inputs of a dialog from a key => value map.
     * Inputs follow MetaMagik's names: metamagikkey_<key>, and
     * metamagikkey_<key>[] for checkbox groups (stored comma-joined).
     */
    function fillCardCustomFields(form, values) {
        if (!form || !form.elements) {
            return;
        }
        var data = values && typeof values === 'object' && !Array.isArray(values) ? values : {};
        Array.prototype.forEach.call(form.elements, function (field) {
            var name = field.name || '';
            if (name.indexOf('metamagikkey_') !== 0) {
                return;
            }
            var key = name.slice('metamagikkey_'.length);
            if (key.slice(-2) === '[]') {
                key = key.slice(0, -2);
            }
            var raw = Object.prototype.hasOwnProperty.call(data, key) ? data[key] : '';
            raw = raw === null || typeof raw === 'undefined' ? '' : String(raw);

            if (field.type === 'checkbox') {
                var selected = raw === '' ? [] : raw.split(',');
                var isChecked = false;
                for (var i = 0; i < selected.length; i++) {
                    if (String(selected[i]).trim() === String(field.value)) {
                        isChecked = true;
                        break;
                    }
                }
                field.checked = isChecked;
            } else if (field.type === 'radio') {
                field.checked = String(field.value) === raw;
            } else if (field.tagName === 'SELECT') {
                var optionExists = Array.prototype.some.call(field.options, function (option) {
                    return option.value === raw;
                });
                if (!optionExists && raw !== '') {
                    var extra = document.createElement('option');
                    extra.value = raw;
                    extra.textContent = raw;
                    field.appendChild(extra);
                }
                field.value = raw;
            } else {
                field.value = raw;
            }
        });
    }

    function openParentDialog(trigger) {
        var dialog = document.getElementById('lk-parent-dialog');
        var form = document.getElementById('lk-parent-form');
        if (!dialog || !form || !trigger) {
            return;
        }
        resetDialog(dialog);
        form.reset();
        fillCardCustomFields(form, {});
        renderTagOptions(form.querySelector('[data-tag-options]'), []);
        var lane = trigger.closest('.lk-lane');
        var laneName = trigger.getAttribute('data-lane-name') || (lane ? lane.getAttribute('data-lane-name') || '' : '');
        var swimlaneId = trigger.getAttribute('data-swimlane-id') || (lane ? lane.getAttribute('data-swimlane-id') || '' : '');
        var columnId = trigger.getAttribute('data-column-id') || '';
        setFieldValue(form, 'swimlane_id', swimlaneId);
        var columnSelect = document.getElementById('lk-parent-column');
        if (columnSelect && columnId) {
            var found = Array.prototype.some.call(columnSelect.options, function (option) {
                return option.value === String(columnId);
            });
            if (found) {
                columnSelect.value = String(columnId);
            }
        }
        var laneLabel = document.getElementById('lk-parent-lane-name');
        if (laneLabel) {
            laneLabel.textContent = laneName || '—';
        }
        var title = document.getElementById('lk-parent-dialog-title');
        if (title) {
            title.textContent = lkT('New parent card');
        }
        setSubmitText(form, lkT('Create parent card'));
        openDialog(dialog);
    }

    function openChildDialog(trigger) {
        var dialog = document.getElementById('lk-child-dialog');
        var form = document.getElementById('lk-child-form');
        if (!dialog || !form || !trigger) {
            return;
        }
        resetDialog(dialog);
        form.reset();
        fillCardCustomFields(form, {});
        renderTagOptions(form.querySelector('[data-tag-options]'), []);
        var parentId = trigger.getAttribute('data-parent-id') || '';
        var parentTitle = trigger.getAttribute('data-parent-title') || '';
        setFieldValue(form, 'parent_task_id', parentId);
        var label = document.getElementById('lk-child-parent-title');
        if (label) {
            label.textContent = (parentId ? '#' + parentId + ' · ' : '') + (parentTitle || lkT('(Untitled parent card)'));
        }
        setSubmitText(form, lkT('Add child card'));
        openDialog(dialog);
    }

    /**
     * v1.2.5: edit a parent/child card's content (title, description, color,
     * tags) in place. Column, swimlane, position and links stay untouched.
     */
    function openEditCardDialog(trigger) {
        var dialog = document.getElementById('lk-card-dialog');
        var form = document.getElementById('lk-card-form');
        if (!dialog || !form || !trigger) {
            return;
        }
        var card = trigger.closest('.lk-card');
        if (!card) {
            return;
        }
        resetDialog(dialog);
        form.reset();

        var taskId = trigger.getAttribute('data-task-id') || card.getAttribute('data-task-id') || '';
        var title = card.getAttribute('data-title') || '';
        var description = card.getAttribute('data-description') || '';
        var colorId = card.getAttribute('data-color-id') || '';
        var kind = card.getAttribute('data-card-kind') || 'parent';
        var tags = [];
        try {
            var parsedTags = JSON.parse(card.getAttribute('data-tags') || '[]');
            if (Array.isArray(parsedTags)) {
                tags = parsedTags.map(function (name) {
                    return String(name);
                });
            }
        } catch (tagError) {
            tags = [];
        }

        setFieldValue(form, 'task_id', taskId);
        var titleInput = document.getElementById('lk-edit-card-title');
        if (titleInput) {
            titleInput.value = title;
        }
        var descriptionInput = document.getElementById('lk-edit-card-description');
        if (descriptionInput) {
            descriptionInput.value = description;
        }
        var colorSelect = document.getElementById('lk-edit-card-color');
        if (colorSelect) {
            var colorFound = Array.prototype.some.call(colorSelect.options, function (option) {
                return option.value === colorId;
            });
            colorSelect.value = colorFound ? colorId : '';
        }
        setFieldValue(form, 'date_started', card.getAttribute('data-date-started-input') || '');
        setFieldValue(form, 'date_due', card.getAttribute('data-date-due-input') || '');
        fillCardCustomFields(form, readCardCustomFields(card));
        renderTagOptions(form.querySelector('[data-tag-options]'), tags);
        var kindLabel = document.getElementById('lk-card-dialog-kind');
        if (kindLabel) {
            kindLabel.textContent = kind === 'child' ? lkT('Child card') : lkT('Parent card');
        }
        var context = document.getElementById('lk-card-dialog-context');
        if (context) {
            context.textContent = (taskId ? '#' + taskId + ' · ' : '') + (title || lkT('(Untitled task)'));
        }
        setSubmitText(form, lkT('Save changes'));
        openDialog(dialog);
    }

    /* ---- v1.2.0: progress / comment / archive-lane dialogs ---- */
    function updateProgressPreview(value) {
        var v = parseInt(value, 10);
        if (!isFinite(v)) {
            v = 0;
        }
        v = Math.max(0, Math.min(100, v));
        var preview = document.getElementById('lk-progress-preview-value');
        if (preview) {
            preview.textContent = v + '%';
        }
    }

    function setProgressDialogValue(value) {
        var v = parseInt(value, 10);
        if (!isFinite(v)) {
            v = 0;
        }
        v = Math.max(0, Math.min(100, v));
        var range = document.getElementById('lk-progress-range');
        var number = document.getElementById('lk-progress-number');
        if (range) {
            range.value = String(v);
        }
        if (number) {
            number.value = String(v);
        }
        updateProgressPreview(v);
    }

    function syncProgressFromInput(target) {
        if (!target) {
            return;
        }
        var form = target.closest('form');
        if (!form) {
            return;
        }
        var range = form.querySelector('#lk-progress-range');
        var number = form.querySelector('#lk-progress-number');
        if (!range || !number) {
            return;
        }
        if (target === range) {
            number.value = range.value;
            updateProgressPreview(range.value);
            return;
        }
        var raw = String(number.value == null ? '' : number.value).trim();
        if (/^\d+$/.test(raw)) {
            var parsed = parseInt(raw, 10);
            if (parsed >= 0 && parsed <= 100) {
                range.value = String(parsed);
                updateProgressPreview(parsed);
                return;
            }
        }
        // Invalid / empty input: keep the user's text and show the last valid slider value.
        updateProgressPreview(range.value);
    }

    function applyProgressPreset(trigger) {
        if (!trigger) {
            return;
        }
        var dialog = trigger.closest('dialog.lk-progress-dialog, dialog');
        if (!dialog) {
            return;
        }
        var value = parseInt(trigger.getAttribute('data-progress-preset') || '0', 10);
        if (!isFinite(value)) {
            return;
        }
        setProgressDialogValue(value);
        var form = dialog.querySelector('form.lk-form');
        if (form) {
            clearInvalid(form);
            clearFormError(form);
        }
        var number = dialog.querySelector('#lk-progress-number');
        if (number) {
            try {
                number.focus({ preventScroll: true });
            } catch (presetFocusError) {
                /* ignore */
            }
        }
    }

    function openProgressDialog(trigger) {
        var dialog = document.getElementById('lk-progress-dialog');
        var form = document.getElementById('lk-progress-form');
        if (!dialog || !form || !trigger) {
            return;
        }
        resetDialog(dialog);
        form.reset();
        var taskId = trigger.getAttribute('data-task-id') || '';
        var card = trigger.closest('.lk-card');
        var title = trigger.getAttribute('data-task-title') || (card ? card.getAttribute('data-title') || '' : '');
        var current = parseInt(trigger.getAttribute('data-progress') || '0', 10);
        if (!isFinite(current)) {
            current = 0;
        }
        current = Math.max(0, Math.min(100, current));
        setFieldValue(form, 'task_id', taskId);
        var titleEl = document.getElementById('lk-progress-task-title');
        if (titleEl) {
            titleEl.textContent = (taskId ? '#' + taskId + ' · ' : '') + (title || lkT('(Untitled task)'));
        }
        var timeSpentInput = document.getElementById('lk-progress-time-spent');
        if (timeSpentInput) {
            var timeSpent = trigger.getAttribute('data-task-time-spent')
                || (card ? card.getAttribute('data-time-spent') || '' : '');
            timeSpentInput.value = timeSpent || '0.00';
        }
        setSubmitText(form, lkT('Save progress'));
        setProgressDialogValue(current);
        openDialog(dialog);
    }

    function openCommentDialog(trigger) {
        var dialog = document.getElementById('lk-comment-dialog');
        var form = document.getElementById('lk-comment-form');
        if (!dialog || !form || !trigger) {
            return;
        }
        resetDialog(dialog);
        form.reset();
        var taskId = trigger.getAttribute('data-task-id') || '';
        var card = trigger.closest('.lk-card');
        var title = trigger.getAttribute('data-task-title') || (card ? card.getAttribute('data-title') || '' : '');
        var count = parseInt(trigger.getAttribute('data-comment-count') || '0', 10);
        if (!isFinite(count) || count < 0) {
            count = 0;
        }
        setFieldValue(form, 'task_id', taskId);
        var titleEl = document.getElementById('lk-comment-task-title');
        if (titleEl) {
            titleEl.textContent = (taskId ? '#' + taskId + ' · ' : '') + (title || lkT('(Untitled task)'));
        }
        var countEl = document.getElementById('lk-comment-count');
        if (countEl) {
            countEl.textContent = String(count);
        }
        var detailLink = document.getElementById('lk-comment-detail-link');
        if (detailLink) {
            detailLink.setAttribute('href', '?controller=TaskViewController&action=show&task_id=' + encodeURIComponent(taskId));
            detailLink.setAttribute('title', lkT('View task #%s in a new tab: %s', taskId || '', title || ''));
        }
        setSubmitText(form, lkT('Post comment'));
        openDialog(dialog);
    }

    function openArchiveLaneConfirm(trigger) {
        if (!trigger) {
            return;
        }
        var lane = trigger.closest('.lk-lane');
        var laneId = trigger.getAttribute('data-swimlane-id') || (lane ? lane.getAttribute('data-swimlane-id') || '' : '');
        var laneName = trigger.getAttribute('data-lane-name') || (lane ? lane.getAttribute('data-lane-name') || '' : '');
        if (!laneName) {
            laneName = lkT('Untitled big task');
        }
        var total = parseInt(trigger.getAttribute('data-lane-total') || '0', 10);
        var completed = parseInt(trigger.getAttribute('data-lane-completed') || '0', 10);
        var pending = parseInt(trigger.getAttribute('data-lane-pending') || '', 10);
        var eligible = trigger.getAttribute('data-lane-eligible');
        if (!isFinite(total) || total < 0) {
            total = 0;
        }
        if (!isFinite(completed) || completed < 0) {
            completed = 0;
        }
        if (!isFinite(pending) || pending < 0) {
            pending = Math.max(0, total - completed);
        }
        completed = Math.min(total, completed);
        // Archived = all completed. The button is rendered disabled for
        // incomplete / empty lanes; guard again for stale DOM or keyboard paths.
        if (trigger.disabled || eligible === '0' || pending > 0) {
            if (total <= 0 && eligible !== '1') {
                toast(lkT('The empty swimlane has no tasks to archive. Delete the empty swimlane instead.'), 'error');
            } else {
                toast(lkT('There are still %d unfinished cards. Move them all to the "Done" column before archiving.', Math.max(pending, total - completed)), 'error');
            }
            return;
        }
        var message = total > 0
            ? lkT('Archived big task confirm: %s, %d cards all completed. After archiving, this big task leaves the board and can be restored from Archive.', laneName, total)
            : lkT('Archived big task confirm: %s, no unfinished cards (all closed). After archiving, this big task leaves the board and can be restored from Archive.', laneName);
        var note = lkT('You can restore it from Archive at any time; cards, parent-child links, and comments remain unchanged.');
        openConfirm({
            kind: 'archive-lane',
            action: urls.archiveLane || '',
            fields: [['swimlane_id', laneId]],
            title: lkT('Archive big task "%s"?', laneName),
            message: message,
            note: note,
            confirmLabel: lkT('Archive as complete'),
            icon: 'fa-archive',
            danger: false
        });
    }

    function openArchiveCardConfirm(trigger) {
        if (!trigger) {
            return;
        }
        var card = trigger.closest('.lk-card');
        var taskId = trigger.getAttribute('data-task-id') || (card ? card.getAttribute('data-task-id') || '' : '');
        var title = trigger.getAttribute('data-task-title') || (card ? card.getAttribute('data-title') || '' : '');
        var kind = trigger.getAttribute('data-task-kind') || (card ? card.getAttribute('data-card-kind') || '' : '');
        if (!taskId) {
            return;
        }
        if (!title) {
            title = lkT('(Untitled task)');
        }
        var message = kind === 'child'
            ? lkT('Archive child card "%s": it leaves the board and moves to Archive. You can restore it at any time; its parent-child links, progress, and comments stay unchanged.', title)
            : lkT('Archive parent card "%s": it leaves the board and moves to Archive. Its active child cards stay on the board with an "Archived" parent label. You can restore it at any time; progress and comments stay unchanged.', title);
        openConfirm({
            kind: 'archive-card',
            action: urls.archiveCard || '',
            fields: [['task_id', taskId]],
            title: lkT('Archive card "%s"?', title),
            message: message,
            note: lkT('Only cards in the Done column can be archived. Archived cards can be restored from Archive.'),
            confirmLabel: lkT('Archive card'),
            icon: 'fa-archive',
            danger: false
        });
    }

    function openConfirm(config) {
        var dialog = document.getElementById('lk-confirm-dialog');
        var form = document.getElementById('lk-confirm-form');
        if (!dialog || !form || !config) {
            return;
        }
        resetDialog(dialog);
        form.reset();
        form.dataset.confirmKind = config.kind || '';
        form.setAttribute('action', config.action || '');
        var fields = document.getElementById('lk-confirm-fields');
        if (fields) {
            fields.replaceChildren();
            (config.fields || []).forEach(function (pair) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = pair[0];
                input.value = String(pair[1] == null ? '' : pair[1]);
                fields.appendChild(input);
            });
        }
        var title = document.getElementById('lk-confirm-title');
        if (title) {
            title.textContent = config.title || lkT('Confirm action');
        }
        var message = document.getElementById('lk-confirm-message');
        if (message) {
            message.textContent = config.message || '';
        }
        var note = document.getElementById('lk-confirm-note');
        if (note) {
            note.textContent = config.note || '';
            note.hidden = !config.note;
        }
        var icon = document.getElementById('lk-confirm-icon');
        if (icon) {
            icon.replaceChildren();
            var iconEl = document.createElement('i');
            iconEl.className = 'fa ' + (config.icon || 'fa-question-circle');
            iconEl.setAttribute('aria-hidden', 'true');
            icon.appendChild(iconEl);
        }
        var danger = config.danger !== false;
        dialog.classList.toggle('lk-dialog--archive',
            (config.kind || '') === 'archive-lane' || (config.kind || '') === 'archive-card');
        var submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
            submitBtn.classList.toggle('lk-btn--danger', danger);
            submitBtn.classList.toggle('lk-btn--primary', !danger);
        }
        setSubmitText(form, config.confirmLabel || lkT('Confirm'));
        openDialog(dialog);
    }

    /* ---------------------------------------------------------------------
     * Forms
     * ------------------------------------------------------------------- */
    function clearFormError(form) {
        if (!form) {
            return;
        }
        var box = form.querySelector('.lk-form-error');
        if (!box) {
            return;
        }
        var text = box.querySelector('.lk-form-error-text');
        if (text) {
            text.textContent = '';
        }
        box.hidden = true;
    }

    function showFormError(form, message) {
        if (!form) {
            return;
        }
        var box = form.querySelector('.lk-form-error');
        var text = box ? box.querySelector('.lk-form-error-text') : null;
        if (!box || !text) {
            if (message) {
                toast(message, 'error');
            }
            return;
        }
        text.textContent = String(message || '');
        box.hidden = false;
        try {
            box.scrollIntoView({ block: 'nearest' });
        } catch (scrollError) {
            /* ignore */
        }
    }

    function markInvalid(field) {
        if (field && field.setAttribute) {
            field.setAttribute('aria-invalid', 'true');
        }
    }

    function clearInvalid(form) {
        if (!form) {
            return;
        }
        form.querySelectorAll('[aria-invalid="true"]').forEach(function (field) {
            field.removeAttribute('aria-invalid');
        });
    }

    function applyFieldErrors(form, data) {
        if (!data || !data.errors || typeof data.errors !== 'object') {
            return;
        }
        var firstField = null;
        var names = [];
        if (Array.isArray(data.errors)) {
            return;
        }
        names = Object.keys(data.errors);
        names.forEach(function (name) {
            var field = null;
            if (form.elements) {
                var candidate = form.elements.namedItem(name);
                if (candidate && candidate.setAttribute) {
                    field = candidate;
                } else if (candidate && candidate.length && candidate[0] && candidate[0].setAttribute) {
                    // A checkbox/radio group (RadioNodeList): mark every control
                    // of the group so browsers and CSS expose the error state.
                    for (var ci = 0; ci < candidate.length; ci++) {
                        if (candidate[ci] && candidate[ci].setAttribute) {
                            markInvalid(candidate[ci]);
                        }
                    }
                    field = candidate[0];
                }
            }
            if (field) {
                markInvalid(field);
                if (!firstField) {
                    firstField = field;
                }
            }
        });
        if (firstField) {
            try {
                firstField.focus();
            } catch (focusError) {
                /* ignore */
            }
        }
    }

    function validateForm(form) {
        var kind = form.dataset.formKind || '';
        if (kind === 'progress') {
            var progressField = form.elements.namedItem('progress');
            var progressRaw = progressField ? String(progressField.value == null ? '' : progressField.value).trim() : '';
            var progressNumber = Number(progressRaw);
            if (progressRaw === '' || !isFinite(progressNumber) || Math.floor(progressNumber) !== progressNumber || progressNumber < 0 || progressNumber > 100) {
                markInvalid(progressField);
                showFormError(form, lkT('Progress must be an integer between 0 and 100.'));
                try {
                    if (progressField) {
                        progressField.focus();
                    }
                } catch (progressFocusError) {
                    /* ignore */
                }
                return false;
            }
            var timeSpentField = form.elements.namedItem('time_spent');
            if (timeSpentField) {
                var timeSpentRaw = String(timeSpentField.value == null ? '' : timeSpentField.value).trim();
                var validTimeSpent = timeSpentRaw === '' || /^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(timeSpentRaw);
                if (validTimeSpent && timeSpentRaw !== '') {
                    var timeSpentNumber = Number(timeSpentRaw);
                    validTimeSpent = isFinite(timeSpentNumber) && timeSpentNumber >= 0 && timeSpentNumber <= 999999.99;
                }
                if (!validTimeSpent) {
                    markInvalid(timeSpentField);
                    showFormError(form, lkT('Time spent must be between 0 and 999999.99 hours, with up to 2 decimals.'));
                    try {
                        timeSpentField.focus();
                    } catch (timeSpentFocusError) {
                        /* ignore */
                    }
                    return false;
                }
            }
        }
        if (kind === 'comment' || kind === 'progress') {
            var commentField = form.elements.namedItem('comment');
            var commentRaw = commentField ? String(commentField.value == null ? '' : commentField.value) : '';
            var commentTrimmed = commentRaw.trim();
            if (kind === 'comment' && commentTrimmed === '') {
                markInvalid(commentField);
                showFormError(form, lkT('Please enter a comment'));
                try {
                    if (commentField) {
                        commentField.focus();
                    }
                } catch (commentFocusError) {
                    /* ignore */
                }
                return false;
            }
            if (commentTrimmed.length > 2000) {
                markInvalid(commentField);
                showFormError(form, lkT('Comments cannot exceed 2000 characters.'));
                try {
                    if (commentField) {
                        commentField.focus();
                    }
                } catch (commentFocusError2) {
                    /* ignore */
                }
                return false;
            }
        }
        if (kind === 'parent' || kind === 'child' || kind === 'card') {
            var startField = form.elements.namedItem('date_started');
            var dueField = form.elements.namedItem('date_due');
            var startValue = startField && typeof startField.value === 'string' ? startField.value : '';
            var dueValue = dueField && typeof dueField.value === 'string' ? dueField.value : '';
            if (startValue !== '' && dueValue !== '' && dueValue < startValue) {
                markInvalid(dueField);
                showFormError(form, lkT('End time cannot be earlier than start time.'));
                try {
                    dueField.focus();
                } catch (dueFocusError) {
                    /* ignore */
                }
                return false;
            }
            var requiredGroups = form.querySelectorAll('[data-lk-required-group]');
            for (var groupIndex = 0; groupIndex < requiredGroups.length; groupIndex++) {
                var requiredGroup = requiredGroups[groupIndex];
                if (requiredGroup.querySelector('input:checked')) {
                    continue;
                }
                requiredGroup.setAttribute('aria-invalid', 'true');
                var groupLabel = requiredGroup.getAttribute('data-lk-field-label') || '';
                showFormError(form, groupLabel ? lkT('%s is required', groupLabel) : lkT('This field is required'));
                var firstGroupInput = requiredGroup.querySelector('input');
                if (firstGroupInput) {
                    try {
                        firstGroupInput.focus();
                    } catch (groupFocusError) {
                        /* ignore */
                    }
                }
                return false;
            }
        }
        var fields = Array.prototype.slice.call(form.querySelectorAll('input, textarea, select'));
        for (var i = 0; i < fields.length; i++) {
            var field = fields[i];
            if (field.disabled || field.type === 'hidden' || field.type === 'submit' || field.type === 'button') {
                continue;
            }
            var name = field.name || '';
            var raw = String(field.value == null ? '' : field.value);
            if (field.required && raw.trim() === '') {
                var message = lkT('Please fill in all required fields.');
                if (name === 'name') {
                    message = lkT('Please enter a big task name');
                } else if (name === 'title') {
                    message = kind === 'child'
                        ? lkT('Please enter a child card title')
                        : (kind === 'card' ? lkT('Please enter a card title') : lkT('Please enter a parent card title'));
                } else if (name === 'column_id') {
                    message = lkT('Please select a column.');
                }
                markInvalid(field);
                showFormError(form, message);
                try {
                    field.focus();
                } catch (focusError) {
                    /* ignore */
                }
                return false;
            }
            if (field.maxLength > 0 && raw.length > field.maxLength) {
                var label;
                if (name === 'name') {
                    label = lkT('Big task name');
                } else if (name === 'title') {
                    label = kind === 'child'
                        ? lkT('Child card title')
                        : (kind === 'card' ? lkT('Card title') : lkT('Parent card title'));
                } else if (name === 'description') {
                    label = lkT('Description');
                } else {
                    label = lkT('Content');
                }
                markInvalid(field);
                showFormError(form, lkT('%s cannot exceed %d characters.', label, field.maxLength));
                try {
                    field.focus();
                } catch (focusError2) {
                    /* ignore */
                }
                return false;
            }
        }
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
            return false;
        }
        return true;
    }

    function setFormBusy(form, busy) {
        if (!form) {
            return;
        }
        form.dataset.busy = busy ? '1' : '0';
        form.setAttribute('aria-busy', busy ? 'true' : 'false');
        var scope = form.closest('dialog.lk-dialog') || form;
        scope.querySelectorAll('button').forEach(function (button) {
            if (busy) {
                if (button.dataset.lkWasDisabled === undefined) {
                    button.dataset.lkWasDisabled = button.disabled ? '1' : '0';
                }
                button.disabled = true;
            } else if (button.dataset.lkWasDisabled !== undefined) {
                button.disabled = button.dataset.lkWasDisabled === '1';
                delete button.dataset.lkWasDisabled;
            }
        });
        var submit = form.querySelector('button[type="submit"]');
        if (submit) {
            submit.classList.toggle('is-loading', !!busy);
            if (busy) {
                submit.setAttribute('aria-busy', 'true');
                var labelEl = submit.querySelector('.lk-btn-label');
                if (submit.dataset.lkIdleLabel === undefined) {
                    submit.dataset.lkIdleLabel = labelEl
                        ? labelEl.textContent
                        : (submit.getAttribute('aria-label') || '');
                }
                if (labelEl) {
                    labelEl.textContent = lkT('Saving…');
                }
                submit.setAttribute('aria-label', lkT('Saving…'));
                submit.setAttribute('title', lkT('Saving…'));
            } else {
                submit.removeAttribute('aria-busy');
                if (submit.dataset.lkIdleLabel !== undefined) {
                    var idleLabel = submit.dataset.lkIdleLabel;
                    var idleLabelEl = submit.querySelector('.lk-btn-label');
                    if (idleLabelEl) {
                        idleLabelEl.textContent = idleLabel;
                    }
                    submit.setAttribute('aria-label', idleLabel);
                    submit.setAttribute('title', idleLabel);
                    delete submit.dataset.lkIdleLabel;
                }
            }
        }
    }

    function successMessageFor(kind) {
        if (kind === 'lane') {
            return lkT('Big task saved');
        }
        if (kind === 'parent') {
            return lkT('Parent card created');
        }
        if (kind === 'child') {
            return lkT('Child card created');
        }
        if (kind === 'progress') {
            return lkT('Progress updated');
        }
        if (kind === 'card') {
            return lkT('Card updated');
        }
        if (kind === 'comment') {
            return lkT('Comment posted');
        }
        return lkT('Action completed');
    }

    function flashForSuccess(kind, form, payload) {
        var result = { flashTaskId: null, flashLaneId: null };
        var data = payload || {};
        if (kind === 'lane') {
            result.flashLaneId = toId(data.lane_id) || toId(fieldValue(form, 'swimlane_id')) || null;
        } else if (kind === 'parent' || kind === 'child') {
            result.flashTaskId = toId(data.task_id) || null;
        } else if (kind === 'progress' || kind === 'comment' || kind === 'card') {
            result.flashTaskId = toId(data.task_id) || toId(fieldValue(form, 'task_id')) || null;
        } else if (kind === 'confirm') {
            if ((form.dataset.confirmKind || '') === 'unlink-child') {
                result.flashTaskId = toId(data.task_id) || toId(fieldValue(form, 'task_id')) || null;
            }
        }
        return result;
    }

    async function submitForm(form) {
        if (!form || form.dataset.busy === '1') {
            return;
        }
        clearInvalid(form);
        clearFormError(form);
        if (!validateForm(form)) {
            return;
        }
        var kind = form.dataset.formKind || '';
        var actionUrl = form.getAttribute('action') || form.action || '';
        if (!actionUrl) {
            showFormError(form, lkT('The submission URL is missing. Refresh the page and try again.'));
            return;
        }
        var body;
        try {
            body = new URLSearchParams(new FormData(form));
        } catch (formError) {
            showFormError(form, lkT('Unable to read the form data. Refresh the page and try again.'));
            return;
        }
        var dialog = form.closest('dialog.lk-dialog');
        setFormBusy(form, true);

        var payload;
        try {
            payload = await postForm(actionUrl, body);
        } catch (error) {
            setFormBusy(form, false);
            var message = (error && error.message) ? error.message : lkT('The operation failed. Please try again later.');
            applyFieldErrors(form, error && error.data);
            showFormError(form, message);
            toast(message, 'error');
            // 服务端拒绝时，后台静默刷新以恢复真实状态；对话框与用户输入保持不变。
            if (error && error.status && error.status >= 400) {
                refreshBoard().catch(function () { /* keep dialog state */ });
            }
            return;
        }

        setFormBusy(form, false);
        if (dialog && dialog.open) {
            closeDialog(dialog, true);
        }
        var flash = flashForSuccess(kind, form, payload);
        var refreshFailed = false;
        try {
            await refreshAfterFormWrite(kind, payload, flash);
        } catch (refreshError) {
            refreshFailed = true;
        }
        toast((payload && payload.message) || successMessageFor(kind), 'success');
        if (refreshFailed) {
            toast(lkT('The operation succeeded, but the board refresh failed. Refresh the page manually to see the latest state.'), 'error');
        }
    }

    /* ---------------------------------------------------------------------
     * Lane collapse (localStorage: lk-collapsed:{projectId})
     * ------------------------------------------------------------------- */
    function collapsedKey() {
        return 'lk-collapsed:' + (projectId || '0');
    }

    function loadCollapsedIds() {
        var set = new Set();
        try {
            var raw = window.localStorage.getItem(collapsedKey());
            if (!raw) {
                return set;
            }
            var parsed = JSON.parse(raw);
            if (Array.isArray(parsed)) {
                parsed.slice(0, 200).forEach(function (item) {
                    var value = String(item);
                    if (/^\d+$/.test(value)) {
                        set.add(value);
                    }
                });
            }
        } catch (storageError) {
            return new Set();
        }
        return set;
    }

    function saveCollapsedIds() {
        var values = [];
        collapsedIds.forEach(function (id) {
            var number = Number(id);
            if (isFinite(number)) {
                values.push(number);
            }
        });
        try {
            window.localStorage.setItem(collapsedKey(), JSON.stringify(values));
        } catch (storageError) {
            /* private mode / disabled storage — keep the in-memory state */
        }
    }

    function updateToggle(toggle, lane, collapsed) {
        if (!toggle) {
            return;
        }
        var name = lane ? (lane.getAttribute('data-lane-name') || '') : '';
        var label = name
            ? lkT(collapsed ? 'Expand big task "%s"' : 'Collapse big task "%s"', name)
            : lkT(collapsed ? 'Expand big task' : 'Collapse big task');
        toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        toggle.setAttribute('aria-label', label);
        toggle.setAttribute('title', label);
    }

    function applyCollapsedState() {
        if (!region) {
            return;
        }
        var lanes = region.querySelectorAll('.lk-lane[data-swimlane-id]');
        var present = new Set();
        lanes.forEach(function (lane) {
            var id = String(lane.getAttribute('data-swimlane-id') || '');
            present.add(id);
            var collapsed = collapsedIds.has(id);
            lane.classList.toggle('is-collapsed', collapsed);
            updateToggle(lane.querySelector('.lk-lane-toggle'), lane, collapsed);
        });
        var pruned = false;
        collapsedIds.forEach(function (id) {
            if (!present.has(id)) {
                collapsedIds.delete(id);
                pruned = true;
            }
        });
        if (pruned) {
            saveCollapsedIds();
        }
    }

    function expandLane(laneId) {
        var id = String(laneId || '');
        if (!id || !collapsedIds.has(id)) {
            return;
        }
        collapsedIds.delete(id);
        saveCollapsedIds();
        applyCollapsedState();
    }

    function toggleLane(trigger) {
        var lane = trigger ? trigger.closest('.lk-lane') : null;
        if (!lane) {
            return;
        }
        var id = String(lane.getAttribute('data-swimlane-id') || '');
        if (!id) {
            return;
        }
        var collapsed = !lane.classList.contains('is-collapsed');
        if (collapsed) {
            collapsedIds.add(id);
        } else {
            collapsedIds.delete(id);
        }
        saveCollapsedIds();
        lane.classList.toggle('is-collapsed', collapsed);
        updateToggle(lane.querySelector('.lk-lane-toggle'), lane, collapsed);
        var name = lane.getAttribute('data-lane-name') || '';
        announce(name
            ? lkT(collapsed ? 'Collapsed big task "%s"' : 'Expanded big task "%s"', name)
            : lkT(collapsed ? 'Big task collapsed' : 'Big task expanded'));
    }

    /* ---------------------------------------------------------------------
     * Busy state + board refresh
     * ------------------------------------------------------------------- */
    function beginBusy() {
        busyCount += 1;
        if (region) {
            region.classList.add('is-loading');
            region.setAttribute('aria-busy', 'true');
        }
    }

    function endBusy() {
        busyCount = Math.max(0, busyCount - 1);
        if (busyCount === 0 && region) {
            region.classList.remove('is-loading');
            region.setAttribute('aria-busy', 'false');
        }
    }

    function enqueueRefresh(run) {
        var result = refreshTail.then(run, run);
        refreshTail = result.catch(function () { /* keep the queue alive */ });
        return result;
    }

    function refreshBoard(options) {
        var opts = options || {};
        return enqueueRefresh(function () {
            return doRefreshBoard(opts);
        });
    }

    async function doRefreshBoard(options) {
        if (!urls.board) {
            throw new Error(lkT('The board refresh URL is missing. Refresh the page manually.'));
        }
        var oldScroller = region.querySelector('.lk-board-scroller');
        var scrollLeft = oldScroller ? oldScroller.scrollLeft : 0;
        beginBusy();
        try {
            var response;
            try {
                response = await window.fetch(urls.board, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'text/html'
                    }
                });
            } catch (networkError) {
                throw new Error(lkT('Failed to refresh the board: network error. Please try again later.'));
            }
            if (!response.ok) {
                throw new Error(lkT('Failed to refresh the board (HTTP %d). Please try again later.', response.status));
            }
            var html = await response.text();
            if (!html || html.indexOf('lk-board') === -1 || html.indexOf('lk-toolbar') === -1) {
                throw new Error(lkT('Failed to refresh the board: unexpected response or expired session. Refresh the page and try again.'));
            }
            region.innerHTML = html;
            applyCollapsedState();
            hardenDraggables();
            syncTagPickers();
            var newScroller = region.querySelector('.lk-board-scroller');
            if (newScroller) {
                newScroller.scrollLeft = scrollLeft;
            }
        } finally {
            endBusy();
        }
        flashTargets(options || {});
        focusRefreshFallback();
    }

    function cardRefreshUrl(taskId) {
        var separator = urls.card.indexOf('?') === -1 ? '?' : '&';
        return urls.card + separator + 'task_id=' + encodeURIComponent(taskId);
    }

    function parseCardFragment(html, expectedTaskId) {
        if (typeof html !== 'string' || html.trim() === '' || html.indexOf('lk-card') === -1) {
            throw new Error('Unexpected card refresh response.');
        }
        var template = document.createElement('template');
        template.innerHTML = html;
        var card = null;
        var nodes = template.content.childNodes;
        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            if (node.nodeType === 3) {
                if (node.nodeValue && node.nodeValue.trim() !== '') {
                    throw new Error('Unexpected text in card refresh response.');
                }
                continue;
            }
            if (node.nodeType !== 1 || card !== null) {
                throw new Error('Unexpected markup in card refresh response.');
            }
            card = node;
        }
        if (!card
            || !card.classList.contains('lk-card')
            || card.getAttribute('data-task-id') !== String(expectedTaskId)
        ) {
            throw new Error('Card refresh response did not contain the expected card.');
        }
        var kind = card.getAttribute('data-card-kind');
        if (kind !== 'parent' && kind !== 'child') {
            throw new Error('Card refresh response had an invalid card kind.');
        }
        return card;
    }

    /**
     * Refresh one card/one newly inserted card. Any unexpected server state
     * throws so the caller can fall back to the existing whole-board refresh.
     * Aggregates (lane/column totals, parent child-count chip, etc.) are
     * intentionally not updated here.
     */
    async function doRefreshCard(mode, taskId, payload, flash) {
        if (!urls.card) {
            throw new Error('The card refresh URL is missing.');
        }

        beginBusy();
        try {
            var response;
            try {
                response = await window.fetch(cardRefreshUrl(taskId), {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'text/html'
                    }
                });
            } catch (networkError) {
                throw new Error('Card refresh network error.');
            }
            if (!response.ok) {
                throw new Error('Card refresh failed with HTTP ' + response.status + '.');
            }
            var card = parseCardFragment(await response.text(), taskId);
            var cardKind = card.getAttribute('data-card-kind');

            if (mode === 'replace') {
                var oldCards = region.querySelectorAll('.lk-card[data-task-id="' + taskId + '"]');
                if (oldCards.length !== 1) {
                    throw new Error('The card to replace was not found.');
                }
                var oldCard = oldCards[0];
                if (oldCard.getAttribute('data-card-kind') !== cardKind
                    || oldCard.getAttribute('data-column-id') !== card.getAttribute('data-column-id')
                    || oldCard.getAttribute('data-swimlane-id') !== card.getAttribute('data-swimlane-id')
                ) {
                    throw new Error('The card moved or changed kind while it was being refreshed.');
                }
                oldCard.parentNode.replaceChild(card, oldCard);
            } else if (mode === 'append-child') {
                var parentId = toId(payload && payload.parent_task_id) || toId(card.getAttribute('data-parent-id'));
                if (cardKind !== 'child'
                    || !parentId
                    || card.getAttribute('data-parent-id') !== parentId
                ) {
                    throw new Error('The new child card did not match its parent.');
                }
                if (region.querySelector('.lk-card[data-task-id="' + taskId + '"]')) {
                    throw new Error('The new child card was already present.');
                }
                var units = region.querySelectorAll('.lk-unit[data-parent-id="' + parentId + '"][data-parent-in-column="1"]');
                if (units.length !== 1) {
                    throw new Error('The parent card group was not found.');
                }
                var unit = units[0];
                var column = unit.closest('.lk-col');
                if (!column
                    || column.getAttribute('data-swimlane-id') !== card.getAttribute('data-swimlane-id')
                    || column.getAttribute('data-column-id') !== card.getAttribute('data-column-id')
                ) {
                    throw new Error('The parent card group is no longer in the expected column.');
                }
                var childSlot = null;
                for (var childIndex = 0; childIndex < unit.children.length; childIndex++) {
                    if (unit.children[childIndex].classList.contains('lk-child-slot')) {
                        childSlot = unit.children[childIndex];
                        break;
                    }
                }
                if (!childSlot) {
                    childSlot = document.createElement('div');
                    childSlot.className = 'lk-child-slot';
                    unit.appendChild(childSlot);
                }
                childSlot.appendChild(card);
            } else if (mode === 'append-parent') {
                var laneId = toId(payload && payload.swimlane_id) || toId(card.getAttribute('data-swimlane-id'));
                var columnId = toId(payload && payload.column_id) || toId(card.getAttribute('data-column-id'));
                if (cardKind !== 'parent'
                    || card.getAttribute('data-parent-id') !== taskId
                    || !laneId
                    || !columnId
                ) {
                    throw new Error('The new parent card data was invalid.');
                }
                if (region.querySelector('.lk-card[data-task-id="' + taskId + '"]')) {
                    throw new Error('The new parent card was already present.');
                }
                var lane = region.querySelector('.lk-lane[data-swimlane-id="' + laneId + '"]');
                if (!lane) {
                    throw new Error('The target big task was not found.');
                }
                var targetColumns = lane.querySelectorAll('.lk-col[data-column-id="' + columnId + '"]');
                if (targetColumns.length !== 1) {
                    throw new Error('The target column was not found.');
                }
                // Adding the first active card changes the lane's empty-state
                // wording. Use the full board so those derived states stay consistent.
                if (!lane.querySelector('.lk-card')) {
                    throw new Error('The target big task was empty.');
                }
                var columnBody = targetColumns[0].querySelector('.lk-col-body');
                if (!columnBody) {
                    throw new Error('The target column body was not found.');
                }
                var emptyStates = columnBody.querySelectorAll('.lk-col-empty');
                for (var emptyIndex = 0; emptyIndex < emptyStates.length; emptyIndex++) {
                    if (emptyStates[emptyIndex].parentNode === columnBody) {
                        columnBody.removeChild(emptyStates[emptyIndex]);
                    }
                }
                var newUnit = document.createElement('div');
                newUnit.className = 'lk-unit lk-unit--nested';
                newUnit.setAttribute('data-parent-id', taskId);
                newUnit.setAttribute('data-parent-in-column', '1');
                newUnit.setAttribute('data-parent-inactive', '0');
                newUnit.setAttribute('data-parent-title', card.getAttribute('data-title') || '');
                newUnit.appendChild(card);
                columnBody.appendChild(newUnit);
            } else {
                throw new Error('Unknown card refresh mode.');
            }

            hardenDraggables();
            flashTargets(flash || {});
        } finally {
            endBusy();
        }
    }

    function cardRefreshModeFor(kind) {
        if (kind === 'parent') {
            return 'append-parent';
        }
        if (kind === 'child') {
            return 'append-child';
        }
        if (kind === 'card' || kind === 'progress' || kind === 'comment') {
            return 'replace';
        }
        return '';
    }

    async function refreshAfterFormWrite(kind, payload, flash) {
        var mode = cardRefreshModeFor(kind);
        var taskId = toId(payload && payload.task_id);
        if (mode && taskId && urls.card) {
            try {
                await enqueueRefresh(function () {
                    return doRefreshCard(mode, taskId, payload || {}, flash);
                });
                return;
            } catch (cardRefreshError) {
                /* fall through to the authoritative whole-board refresh */
            }
        }
        await refreshBoard(flash);
    }

    function scrollVerticallyIntoView(el, topLimit, bottomPadding) {
        if (!el) {
            return;
        }
        var rect = el.getBoundingClientRect();
        var viewport = window.innerHeight || document.documentElement.clientHeight || 0;
        var top = typeof topLimit === 'number' ? topLimit : 76;
        var bottom = typeof bottomPadding === 'number' ? bottomPadding : 12;
        if (rect.top < top) {
            window.scrollBy(0, rect.top - top);
        } else if (rect.bottom > viewport - bottom) {
            window.scrollBy(0, rect.bottom - (viewport - bottom));
        }
    }

    function flashElement(el, isLane) {
        if (!el) {
            return;
        }
        el.classList.remove('lk-flash');
        // Force a reflow so the highlight can replay after a refresh.
        void el.offsetWidth;
        el.classList.add('lk-flash');
        if (isLane) {
            scrollVerticallyIntoView(el.querySelector('.lk-lane-head') || el, 8, 72);
            var laneToggle = el.querySelector('.lk-lane-toggle');
            if (laneToggle) {
                try {
                    laneToggle.focus({ preventScroll: true });
                } catch (laneFocusError) {
                    /* ignore */
                }
            }
        } else {
            scrollVerticallyIntoView(el, 76, 12);
            var link = el.querySelector('.lk-card-link');
            if (link) {
                try {
                    link.focus({ preventScroll: true });
                } catch (focusError) {
                    /* older browsers: focus() still works without options */
                    try {
                        link.focus();
                    } catch (focusError2) {
                        /* ignore */
                    }
                }
            }
        }
        window.setTimeout(function () {
            el.classList.remove('lk-flash');
        }, 1500);
    }

    function flashTargets(options) {
        if (!options) {
            return;
        }
        if (options.flashLaneId) {
            var laneId = toId(options.flashLaneId);
            var lane = laneId ? region.querySelector('.lk-lane[data-swimlane-id="' + laneId + '"]') : null;
            if (lane) {
                flashElement(lane, true);
            }
        }
        if (options.flashTaskId) {
            var taskId = toId(options.flashTaskId);
            var card = taskId ? region.querySelector('.lk-card[data-task-id="' + taskId + '"]') : null;
            if (card) {
                var laneEl = card.closest('.lk-lane');
                if (laneEl && laneEl.classList.contains('is-collapsed')) {
                    expandLane(laneEl.getAttribute('data-swimlane-id'));
                }
                flashElement(card, false);
            }
        }
    }

    function hardenDraggables() {
        if (!region) {
            return;
        }
        region.querySelectorAll('.lk-card a, .lk-card img, .lk-parent-ref a').forEach(function (el) {
            el.setAttribute('draggable', 'false');
        });
    }

    /* ---------------------------------------------------------------------
     * Move card (drag drop + accessible arrow buttons)
     * ------------------------------------------------------------------- */
    async function performMove(taskId, targetColumnId) {
        if (!canWrite || busyCount > 0) {
            return;
        }
        var id = toId(taskId);
        var columnId = toId(targetColumnId);
        if (!id || !columnId) {
            return;
        }
        if (!urls.move) {
            toast(lkT('The move endpoint URL is missing. Refresh the page and try again.'), 'error');
            return;
        }
        beginBusy();
        var payload;
        try {
            var params = new URLSearchParams();
            params.set('csrf_token', getCsrfToken());
            params.set('task_id', id);
            params.set('column_id', columnId);
            payload = await postForm(urls.move, params);
        } catch (error) {
            endBusy();
            toast((error && error.message) ? error.message : lkT('Move failed. The card was returned to its original position; try again.'), 'error');
            try {
                await refreshBoard();
            } catch (refreshError) {
                toast(lkT('Failed to refresh board state. Refresh the page manually to confirm.'), 'error');
            }
            return;
        }
        endBusy();
        var refreshFailed = false;
        try {
            await refreshBoard({ flashTaskId: id });
        } catch (refreshError) {
            refreshFailed = true;
        }
        if (payload && payload.changed === false) {
            toast((payload && payload.message) || lkT('The card is already in this column.'), 'info');
        } else {
            toast((payload && payload.message) || lkT('Card moved'), 'success');
        }
        if (refreshFailed) {
            toast(lkT('The card moved, but the board refresh failed. Refresh the page manually to see the latest state.'), 'error');
        }
    }

    function moveFromButton(button) {
        if (!button || button.disabled) {
            return;
        }
        var taskId = button.getAttribute('data-task-id') || '';
        var targetColumnId = button.getAttribute('data-target-column-id') || '';
        if (!taskId || !targetColumnId) {
            return;
        }
        performMove(taskId, targetColumnId);
    }

    /* ---------------------------------------------------------------------
     * Pointer Events drag & drop
     * ------------------------------------------------------------------- */
    function poisonNextClickForPointer(pointerId) {
        if (pointerPoison) {
            window.removeEventListener('pointerup', pointerPoison, true);
            pointerPoison = null;
        }
        pointerPoison = function (event) {
            if (event.pointerId !== pointerId) {
                return;
            }
            window.removeEventListener('pointerup', pointerPoison, true);
            pointerPoison = null;
            armClickSuppression(500);
        };
        window.addEventListener('pointerup', pointerPoison, true);
        window.setTimeout(function () {
            if (pointerPoison) {
                window.removeEventListener('pointerup', pointerPoison, true);
                pointerPoison = null;
            }
        }, 8000);
    }

    function onPointerDown(event) {
        if (!canWrite || drag || laneDrag || !region) {
            return;
        }
        var target = event.target instanceof Element ? event.target : null;
        if (!target || !region.contains(target)) {
            return;
        }
        if (event.pointerType === 'mouse' && event.button !== 0) {
            return;
        }
        if (event.isPrimary === false) {
            return;
        }
        if (event.pointerType === 'mouse' && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)) {
            return;
        }
        if (target.closest('button, input, textarea, select, label, option, .lk-no-drag, [contenteditable="true"]')) {
            return;
        }
        var card = target.closest('.lk-card[data-task-id][data-card-kind]');
        if (!card || !region.contains(card)) {
            return;
        }
        // Touch gestures may scroll the board; only the grip opts out of touch
        // scrolling (touch-action:none) and starts a touch drag.
        if (event.pointerType === 'touch' && !target.closest('.lk-card-grip')) {
            return;
        }

        drag = {
            pointerId: event.pointerId,
            pointerType: event.pointerType || 'mouse',
            startX: event.clientX,
            startY: event.clientY,
            lastX: event.clientX,
            lastY: event.clientY,
            card: card,
            laneId: String(card.getAttribute('data-swimlane-id') || ''),
            columnId: String(card.getAttribute('data-column-id') || ''),
            taskId: String(card.getAttribute('data-task-id') || ''),
            taskTitle: card.getAttribute('data-title') || '',
            started: false,
            ghost: null,
            hint: null,
            clone: null,
            targetCol: null,
            targetColumnId: '',
            dropState: 'none',
            grabDX: 0,
            grabDY: 0,
            raf: 0,
            captureSet: false,
            announcedKey: '',
            cancelled: false
        };

        // No preventDefault and no pointer capture yet: a plain click on a
        // title/detail link must stay a native click.
        window.addEventListener('pointermove', onPointerMove, { passive: false });
        window.addEventListener('pointerup', onPointerUp);
        window.addEventListener('pointercancel', onPointerCancel);
        window.addEventListener('blur', onWindowBlur);
        window.addEventListener('keydown', onDragKeyDown, true);
    }

    function startDrag(event) {
        if (!drag) {
            return;
        }
        var card = drag.card;
        var rect = card.getBoundingClientRect();
        drag.started = true;
        drag.grabDX = drag.startX - rect.left;
        drag.grabDY = drag.startY - rect.top;
        drag.width = rect.width;

        var ghost = document.createElement('div');
        ghost.className = 'lk-drag-ghost';
        ghost.setAttribute('aria-hidden', 'true');
        ghost.setAttribute('data-drop', 'none');
        ghost.style.width = Math.max(1, Math.round(rect.width)) + 'px';

        var clone = card.cloneNode(true);
        clone.classList.remove('lk-card', 'is-drag-origin', 'lk-flash');
        clone.classList.add('lk-drag-ghost-card');
        clone.removeAttribute('id');
        clone.removeAttribute('aria-labelledby');
        ['taskId', 'cardKind', 'parentId', 'parentTitle', 'columnId', 'columnTitle', 'swimlaneId', 'title', 'colorId'].forEach(function (key) {
            delete clone.dataset[key];
            clone.removeAttribute('data-' + key.replace(/[A-Z]/g, function (match) {
                return '-' + match.toLowerCase();
            }));
        });
        clone.querySelectorAll('[id]').forEach(function (el) {
            el.removeAttribute('id');
        });
        clone.querySelectorAll('a, button').forEach(function (el) {
            el.setAttribute('tabindex', '-1');
            el.setAttribute('draggable', 'false');
        });
        clone.setAttribute('inert', '');
        clone.setAttribute('aria-hidden', 'true');

        // The ghost lives on <body>, so carry the lane accent variables over.
        try {
            var computed = window.getComputedStyle(card);
            ['--lk-accent', '--lk-accent-ink', '--lk-accent-soft', '--lk-accent-line'].forEach(function (prop) {
                var value = computed.getPropertyValue(prop);
                if (value) {
                    ghost.style.setProperty(prop, value.trim());
                }
            });
        } catch (styleError) {
            /* fall back to the default accent */
        }

        var hint = document.createElement('div');
        hint.className = 'lk-drag-ghost-hint';
        hint.textContent = lkT('Drop on a column in the same swimlane.');
        ghost.appendChild(clone);
        ghost.appendChild(hint);
        document.body.appendChild(ghost);

        drag.ghost = ghost;
        drag.clone = clone;
        drag.hint = hint;
        drag.targetCol = null;
        drag.targetColumnId = '';
        drag.dropState = 'none';
        drag.announcedKey = '';

        card.classList.add('is-drag-origin');
        card.setAttribute('aria-grabbed', 'true');
        document.body.classList.add('lk-is-dragging');
        try {
            card.setPointerCapture(event.pointerId);
            drag.captureSet = true;
        } catch (captureError) {
            drag.captureSet = false;
        }
        try {
            var selection = window.getSelection ? window.getSelection() : null;
            if (selection && selection.removeAllRanges) {
                selection.removeAllRanges();
            }
        } catch (selectionError) {
            /* ignore */
        }

        updateGhostPosition(event.clientX, event.clientY);
        updateDropTarget(event.clientX, event.clientY);
        drag.raf = window.requestAnimationFrame(autoScrollTick);
        announce(drag.taskTitle
            ? lkT('Started dragging: %s. Drop on another column in the same swimlane, or press Escape to cancel.', drag.taskTitle)
            : lkT('Started dragging. Drop on another column in the same swimlane, or press Escape to cancel.'));
    }

    function updateGhostPosition(x, y) {
        if (!drag || !drag.ghost) {
            return;
        }
        drag.ghost.style.transform = 'translate3d('
            + Math.round(x - drag.grabDX) + 'px,'
            + Math.round(y - drag.grabDY) + 'px,0)';
    }

    function resetEmptyLabel(col) {
        if (!col) {
            return;
        }
        var label = col.querySelector('.lk-col-empty-text');
        if (label) {
            label.textContent = lkT('No cards');
        }
    }

    function updateDropTarget(x, y) {
        if (!drag || !drag.started || drag.cancelled) {
            return;
        }
        var col = null;
        try {
            var under = document.elementFromPoint(x, y);
            if (under && under.closest) {
                col = under.closest('.lk-col[data-column-id][data-swimlane-id]');
            }
        } catch (hitError) {
            col = null;
        }
        if (col && !region.contains(col)) {
            col = null;
        }

        var state = 'none';
        if (col) {
            if (String(col.getAttribute('data-swimlane-id') || '') === drag.laneId) {
                state = String(col.getAttribute('data-column-id') || '') === drag.columnId ? 'same' : 'valid';
            } else {
                state = 'invalid';
            }
        }

        if (drag.targetCol && drag.targetCol !== col) {
            drag.targetCol.classList.remove('is-drop-target', 'is-drop-invalid');
            resetEmptyLabel(drag.targetCol);
        }
        if (col) {
            col.classList.toggle('is-drop-target', state === 'valid' || state === 'same');
            col.classList.toggle('is-drop-invalid', state === 'invalid');
            if (state === 'valid' || state === 'same') {
                var emptyLabel = col.querySelector('.lk-col-empty-text');
                if (emptyLabel) {
                    emptyLabel.textContent = lkT('Drop here');
                }
            } else {
                resetEmptyLabel(col);
            }
        }
        drag.targetCol = col;
        drag.dropState = state;
        drag.targetColumnId = (state === 'valid' && col) ? String(col.getAttribute('data-column-id') || '') : '';

        if (drag.ghost) {
            drag.ghost.setAttribute('data-drop', state);
        }
        var colTitle = col ? (col.getAttribute('data-column-title') || '') : '';
        if (drag.hint) {
            if (state === 'valid') {
                drag.hint.textContent = lkT('Release to move to "%s".', colTitle);
            } else if (state === 'same') {
                drag.hint.textContent = lkT('Release to cancel · still in "%s".', colTitle);
            } else if (state === 'invalid') {
                drag.hint.textContent = lkT('Cards can only be moved left or right within the same swimlane.');
            } else {
                drag.hint.textContent = lkT('Drop on a column in the same swimlane.');
            }
        }
        var key = state + ':' + (col ? String(col.getAttribute('data-column-id') || '') : '');
        if (key !== drag.announcedKey) {
            drag.announcedKey = key;
            if (state === 'valid') {
                announce(lkT('Target column: %s. Release to move.', colTitle));
            } else if (state === 'invalid') {
                announce(lkT('Cards can only be moved left or right within the same swimlane.'));
            } else if (state === 'same') {
                announce(lkT('Back in the original column; release will not move the card.'));
            }
        }
    }

    function autoScrollTick() {
        if (!drag || !drag.started || drag.cancelled) {
            return;
        }
        var x = drag.lastX;
        var y = drag.lastY;
        var scrolled = false;
        var scroller = region.querySelector('.lk-board-scroller');
        if (scroller && scroller.scrollWidth > scroller.clientWidth + 2) {
            var rect = scroller.getBoundingClientRect();
            var edge = 56;
            var delta = 0;
            if (x < rect.left + edge) {
                delta = -Math.min(20, Math.ceil((rect.left + edge - x) / 3));
            } else if (x > rect.right - edge) {
                delta = Math.min(20, Math.ceil((x - (rect.right - edge)) / 3));
            }
            if (delta) {
                var before = scroller.scrollLeft;
                scroller.scrollLeft = Math.max(0, Math.min(scroller.scrollWidth - scroller.clientWidth, before + delta));
                if (scroller.scrollLeft !== before) {
                    scrolled = true;
                }
            }
        }
        var viewportHeight = window.innerHeight || document.documentElement.clientHeight || 0;
        var edgeY = 52;
        var deltaY = 0;
        if (y < edgeY) {
            deltaY = -Math.min(18, Math.ceil((edgeY - y) / 3));
        } else if (y > viewportHeight - edgeY) {
            deltaY = Math.min(18, Math.ceil((y - (viewportHeight - edgeY)) / 3));
        }
        if (deltaY) {
            var beforeY = window.scrollY || window.pageYOffset || 0;
            window.scrollBy(0, deltaY);
            var afterY = window.scrollY || window.pageYOffset || 0;
            if (afterY !== beforeY) {
                scrolled = true;
            }
        }
        if (scrolled) {
            updateDropTarget(x, y);
        }
        drag.raf = window.requestAnimationFrame(autoScrollTick);
    }

    function onPointerMove(event) {
        if (!drag || event.pointerId !== drag.pointerId) {
            return;
        }
        drag.lastX = event.clientX;
        drag.lastY = event.clientY;
        if (!drag.started) {
            var dx = event.clientX - drag.startX;
            var dy = event.clientY - drag.startY;
            if (Math.sqrt(dx * dx + dy * dy) <= DRAG_THRESHOLD) {
                return;
            }
            startDrag(event);
            if (!drag || !drag.started) {
                return;
            }
        }
        if (event.cancelable) {
            event.preventDefault();
        }
        updateGhostPosition(event.clientX, event.clientY);
        updateDropTarget(event.clientX, event.clientY);
    }

    function onPointerUp(event) {
        if (!drag || event.pointerId !== drag.pointerId) {
            return;
        }
        if (!drag.started) {
            cleanupDrag();
            return;
        }
        var x = typeof event.clientX === 'number' ? event.clientX : drag.lastX;
        var y = typeof event.clientY === 'number' ? event.clientY : drag.lastY;
        drag.lastX = x;
        drag.lastY = y;
        updateDropTarget(x, y);
        var state = drag.dropState;
        var targetColumnId = drag.targetColumnId;
        var taskId = drag.taskId;
        cleanupDrag();
        armClickSuppression(CLICK_SUPPRESS_MS);
        if (state === 'valid' && targetColumnId) {
            performMove(taskId, targetColumnId);
        } else if (state === 'invalid') {
            toast(lkT('Cards can only be moved left or right within the same swimlane.'), 'error');
        } else if (state === 'same') {
            announce(lkT('Not moved. The card is still in its original column.'));
        } else {
            announce(lkT('Move cancelled.'));
        }
    }

    function onPointerCancel(event) {
        if (!drag) {
            return;
        }
        if (event && event.pointerId !== undefined && event.pointerId !== drag.pointerId) {
            return;
        }
        var started = drag.started;
        cleanupDrag();
        if (started) {
            armClickSuppression(CLICK_SUPPRESS_MS);
            announce(lkT('Drag cancelled.'));
        }
    }

    function onWindowBlur() {
        if (!drag) {
            return;
        }
        var started = drag.started;
        cleanupDrag();
        if (started) {
            armClickSuppression(CLICK_SUPPRESS_MS);
        }
    }

    function onDragKeyDown(event) {
        if (!drag) {
            return;
        }
        if (event.key !== 'Escape' && event.key !== 'Esc') {
            return;
        }
        if (!drag.started) {
            cleanupDrag();
            return;
        }
        var pointerId = drag.pointerId;
        if (event.cancelable) {
            event.preventDefault();
        }
        event.stopPropagation();
        cleanupDrag();
        armClickSuppression(120);
        poisonNextClickForPointer(pointerId);
        toast(lkT('Dragging cancelled.'), 'info');
    }

    function cleanupDrag() {
        if (!drag) {
            return;
        }
        var d = drag;
        drag = null;
        window.removeEventListener('pointermove', onPointerMove);
        window.removeEventListener('pointerup', onPointerUp);
        window.removeEventListener('pointercancel', onPointerCancel);
        window.removeEventListener('blur', onWindowBlur);
        window.removeEventListener('keydown', onDragKeyDown, true);
        if (d.raf) {
            window.cancelAnimationFrame(d.raf);
            d.raf = 0;
        }
        if (d.captureSet && d.card) {
            try {
                if (d.card.hasPointerCapture && d.card.hasPointerCapture(d.pointerId)) {
                    d.card.releasePointerCapture(d.pointerId);
                }
            } catch (releaseError) {
                /* pointer capture is released automatically on pointerup */
            }
        }
        if (d.card) {
            d.card.classList.remove('is-drag-origin');
            d.card.removeAttribute('aria-grabbed');
        }
        document.body.classList.remove('lk-is-dragging');
        if (d.ghost && d.ghost.parentNode) {
            d.ghost.parentNode.removeChild(d.ghost);
        }
        if (region) {
            region.querySelectorAll('.lk-col.is-drop-target, .lk-col.is-drop-invalid').forEach(function (col) {
                col.classList.remove('is-drop-target', 'is-drop-invalid');
                resetEmptyLabel(col);
            });
            region.querySelectorAll('.lk-col-empty-text').forEach(function (label) {
                label.textContent = lkT('No cards');
            });
        }
    }

    /* ---------------------------------------------------------------------
     * v1.2.5: big task (lane) drag & drop reorder
     *
     * A lane is grabbed from its grip or its heading and dragged vertically.
     * A fixed ghost of the lane header follows the pointer; a drop line is
     * shown at the insertion boundary between lanes. The drop position is a
     * 1-based index among the active lanes and is persisted through the
     * native swimlanes.position column by POST moveLane, then the board is
     * refreshed. Reordering is vertical only — no lane data is changed.
     * ------------------------------------------------------------------- */
    function laneElements() {
        if (!region) {
            return [];
        }
        return Array.prototype.slice.call(region.querySelectorAll('.lk-lanes > .lk-lane[data-swimlane-id]'));
    }

    function onLanePointerDown(event) {
        if (!canWrite || drag || laneDrag || busyCount > 0 || !region) {
            return;
        }
        var target = event.target instanceof Element ? event.target : null;
        if (!target || !region.contains(target)) {
            return;
        }
        if (event.pointerType === 'mouse' && event.button !== 0) {
            return;
        }
        if (event.isPrimary === false) {
            return;
        }
        if (event.pointerType === 'mouse' && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)) {
            return;
        }
        var lane = target.closest('.lk-lane[data-swimlane-id]');
        if (!lane || !region.contains(lane)) {
            return;
        }
        var grip = target.closest('[data-lane-grip]');
        var heading = target.closest('.lk-lane-heading');
        if (!grip && !heading) {
            return;
        }
        if (target.closest('button, input, textarea, select, label, option, a, .lk-no-drag, [contenteditable="true"]')) {
            return;
        }
        // On touch only the grip opts out of page scrolling and starts a drag.
        if (event.pointerType === 'touch' && !grip) {
            return;
        }

        var lanes = laneElements();
        var sourceIndex = lanes.indexOf(lane);
        if (sourceIndex < 0) {
            return;
        }

        laneDrag = {
            pointerId: event.pointerId,
            pointerType: event.pointerType || 'mouse',
            startX: event.clientX,
            startY: event.clientY,
            lastX: event.clientX,
            lastY: event.clientY,
            lane: lane,
            laneId: String(lane.getAttribute('data-swimlane-id') || ''),
            laneName: lane.getAttribute('data-lane-name') || '',
            sourcePosition: sourceIndex + 1,
            targetPosition: sourceIndex + 1,
            dropValid: false,
            started: false,
            ghost: null,
            hint: null,
            dropLine: null,
            dropLineLabel: null,
            grabDX: 0,
            grabDY: 0,
            raf: 0,
            captureTarget: null,
            captureSet: false,
            announcedPosition: 0,
            cancelled: false
        };

        // No preventDefault / capture yet: a plain click on the heading stays a click.
        window.addEventListener('pointermove', onLanePointerMove, { passive: false });
        window.addEventListener('pointerup', onLanePointerUp);
        window.addEventListener('pointercancel', onLanePointerCancel);
        window.addEventListener('blur', onLaneWindowBlur);
        window.addEventListener('keydown', onLaneDragKeyDown, true);
    }

    function startLaneDrag(event) {
        if (!laneDrag) {
            return;
        }
        var lane = laneDrag.lane;
        var header = lane.querySelector('.lk-lane-head') || lane;
        var headerRect = header.getBoundingClientRect();

        laneDrag.started = true;
        laneDrag.grabDX = laneDrag.startX - headerRect.left;
        laneDrag.grabDY = laneDrag.startY - headerRect.top;

        var ghost = document.createElement('div');
        ghost.className = 'lk-lane-ghost';
        ghost.setAttribute('aria-hidden', 'true');
        ghost.setAttribute('data-drop', 'same');
        ghost.style.width = Math.max(1, Math.round(headerRect.width)) + 'px';

        var clone = header.cloneNode(true);
        clone.classList.remove('lk-lane-rail');
        clone.removeAttribute('data-lane-index');
        clone.removeAttribute('id');
        clone.querySelectorAll('[id]').forEach(function (el) {
            el.removeAttribute('id');
        });
        clone.querySelectorAll('a, button, input, select, textarea').forEach(function (el) {
            el.setAttribute('tabindex', '-1');
            el.setAttribute('draggable', 'false');
            if ('disabled' in el) {
                el.disabled = true;
            }
        });
        clone.setAttribute('inert', '');
        clone.setAttribute('aria-hidden', 'true');

        try {
            var computed = window.getComputedStyle(lane);
            [
                '--lk-accent', '--lk-accent-ink', '--lk-accent-soft', '--lk-accent-line',
                '--lk-card-bg', '--lk-fg', '--lk-muted-fg', '--lk-border', '--lk-primary', '--lk-focus'
            ].forEach(function (prop) {
                var value = computed.getPropertyValue(prop);
                if (value) {
                    ghost.style.setProperty(prop, value.trim());
                }
            });
        } catch (styleError) {
            /* fall back to the default accent */
        }

        var hint = document.createElement('div');
        hint.className = 'lk-lane-ghost-hint';
        hint.textContent = lkT('Drag to a new position and release.');
        ghost.appendChild(clone);
        ghost.appendChild(hint);
        document.body.appendChild(ghost);

        laneDrag.ghost = ghost;
        laneDrag.hint = hint;

        lane.classList.add('is-lane-drag-origin');
        lane.setAttribute('aria-grabbed', 'true');
        document.body.classList.add('lk-is-lane-dragging');

        var lanesContainer = region.querySelector('.lk-lanes');
        if (lanesContainer) {
            var line = document.createElement('div');
            line.className = 'lk-lane-drop-line';
            line.setAttribute('aria-hidden', 'true');
            line.hidden = true;
            var lineLabel = document.createElement('span');
            lineLabel.className = 'lk-lane-drop-line-label';
            line.appendChild(lineLabel);
            lanesContainer.appendChild(line);
            laneDrag.dropLine = line;
            laneDrag.dropLineLabel = lineLabel;
        }

        try {
            lane.setPointerCapture(event.pointerId);
            laneDrag.captureSet = true;
            laneDrag.captureTarget = lane;
        } catch (captureError) {
            laneDrag.captureSet = false;
        }

        try {
            var selection = window.getSelection ? window.getSelection() : null;
            if (selection && selection.removeAllRanges) {
                selection.removeAllRanges();
            }
        } catch (selectionError) {
            /* ignore */
        }

        updateLaneGhostPosition(event.clientX, event.clientY);
        updateLaneDrop(event.clientX, event.clientY);
        laneDrag.raf = window.requestAnimationFrame(laneAutoScrollTick);
        announce(laneDrag.laneName
            ? lkT('Started dragging big task "%s". Move up or down to reorder, release to drop, or press Escape to cancel.', laneDrag.laneName)
            : lkT('Started dragging the big task. Move up or down to reorder, release to drop, or press Escape to cancel.'));
    }

    function updateLaneGhostPosition(x, y) {
        if (!laneDrag || !laneDrag.ghost) {
            return;
        }
        laneDrag.ghost.style.transform = 'translate3d('
            + Math.round(x - laneDrag.grabDX) + 'px,'
            + Math.round(y - laneDrag.grabDY) + 'px,0)';
    }

    function updateLaneDrop(x, y) {
        if (!laneDrag || !laneDrag.started || laneDrag.cancelled) {
            return;
        }
        var lanes = laneElements();
        var others = [];
        lanes.forEach(function (lane) {
            if (lane !== laneDrag.lane) {
                others.push(lane);
            }
        });

        var hideLine = function () {
            if (laneDrag && laneDrag.dropLine) {
                laneDrag.dropLine.hidden = true;
            }
        };

        if (!others.length) {
            laneDrag.targetPosition = laneDrag.sourcePosition;
            laneDrag.dropValid = false;
            hideLine();
            if (laneDrag.hint) {
                laneDrag.hint.textContent = lkT('Release to cancel · still at position %d.', laneDrag.sourcePosition);
            }
            return;
        }

        // Compare the pointer with a compact anchor at the top of every other
        // lane (mid-point of its header). Big lanes stay easy to reorder: no
        // need to drag across the whole card area to cross a neighbour.
        var insertBefore = others.length;
        for (var i = 0; i < others.length; i++) {
            var probe = others[i].querySelector('.lk-lane-head') || others[i];
            var probeRect = probe.getBoundingClientRect();
            var anchor = probeRect.top + Math.min(probeRect.height, 140) / 2;
            if (y < anchor) {
                insertBefore = i;
                break;
            }
        }

        var targetPosition = insertBefore + 1;
        var valid = targetPosition !== laneDrag.sourcePosition;
        laneDrag.targetPosition = targetPosition;
        laneDrag.dropValid = valid;

        var line = laneDrag.dropLine;
        if (line) {
            if (!valid) {
                line.hidden = true;
            } else {
                var container = line.parentNode;
                var containerRect = container.getBoundingClientRect();
                var top;
                if (insertBefore < others.length) {
                    top = others[insertBefore].getBoundingClientRect().top - containerRect.top - 7;
                } else {
                    top = others[others.length - 1].getBoundingClientRect().bottom - containerRect.top + 7;
                }
                line.hidden = false;
                line.style.top = Math.round(top) + 'px';
                line.setAttribute('data-position', String(targetPosition));
                if (laneDrag.dropLineLabel) {
                    laneDrag.dropLineLabel.textContent = lkT('Position %d', targetPosition);
                }
            }
        }

        if (laneDrag.ghost) {
            laneDrag.ghost.setAttribute('data-drop', valid ? 'valid' : 'same');
        }
        if (laneDrag.hint) {
            laneDrag.hint.textContent = valid
                ? lkT('Release to move to position %d.', targetPosition)
                : lkT('Release to cancel · still at position %d.', laneDrag.sourcePosition);
        }
        if (laneDrag.announcedPosition !== targetPosition) {
            laneDrag.announcedPosition = targetPosition;
            if (valid) {
                announce(lkT('Target position: %d of %d. Release to move.', targetPosition, lanes.length));
            }
        }
    }

    function laneAutoScrollTick() {
        if (!laneDrag || !laneDrag.started || laneDrag.cancelled) {
            return;
        }
        var y = laneDrag.lastY;
        var viewportHeight = window.innerHeight || document.documentElement.clientHeight || 0;
        var edgeY = 64;
        var deltaY = 0;
        if (y < edgeY) {
            deltaY = -Math.min(20, Math.ceil((edgeY - y) / 3));
        } else if (y > viewportHeight - edgeY) {
            deltaY = Math.min(20, Math.ceil((y - (viewportHeight - edgeY)) / 3));
        }
        if (deltaY) {
            var beforeY = window.scrollY || window.pageYOffset || 0;
            window.scrollBy(0, deltaY);
            var afterY = window.scrollY || window.pageYOffset || 0;
            if (afterY !== beforeY) {
                updateLaneDrop(laneDrag.lastX, laneDrag.lastY);
            }
        }
        laneDrag.raf = window.requestAnimationFrame(laneAutoScrollTick);
    }

    function onLanePointerMove(event) {
        if (!laneDrag || event.pointerId !== laneDrag.pointerId) {
            return;
        }
        laneDrag.lastX = event.clientX;
        laneDrag.lastY = event.clientY;
        if (!laneDrag.started) {
            var dx = event.clientX - laneDrag.startX;
            var dy = event.clientY - laneDrag.startY;
            if (Math.sqrt(dx * dx + dy * dy) <= DRAG_THRESHOLD) {
                return;
            }
            startLaneDrag(event);
            if (!laneDrag || !laneDrag.started) {
                return;
            }
        }
        if (event.cancelable) {
            event.preventDefault();
        }
        updateLaneGhostPosition(event.clientX, event.clientY);
        updateLaneDrop(event.clientX, event.clientY);
    }

    function onLanePointerUp(event) {
        if (!laneDrag || event.pointerId !== laneDrag.pointerId) {
            return;
        }
        if (!laneDrag.started) {
            cleanupLaneDrag();
            return;
        }
        var x = typeof event.clientX === 'number' ? event.clientX : laneDrag.lastX;
        var y = typeof event.clientY === 'number' ? event.clientY : laneDrag.lastY;
        laneDrag.lastX = x;
        laneDrag.lastY = y;
        updateLaneDrop(x, y);
        var valid = laneDrag.dropValid;
        var targetPosition = laneDrag.targetPosition;
        var laneId = laneDrag.laneId;
        var sourcePosition = laneDrag.sourcePosition;
        cleanupLaneDrag();
        armClickSuppression(CLICK_SUPPRESS_MS);
        if (valid) {
            performLaneMove(laneId, targetPosition);
        } else {
            announce(lkT('Not moved. The big task is still at position %d.', sourcePosition));
        }
    }

    function onLanePointerCancel(event) {
        if (!laneDrag) {
            return;
        }
        if (event && event.pointerId !== undefined && event.pointerId !== laneDrag.pointerId) {
            return;
        }
        var started = laneDrag.started;
        cleanupLaneDrag();
        if (started) {
            armClickSuppression(CLICK_SUPPRESS_MS);
            announce(lkT('Drag cancelled.'));
        }
    }

    function onLaneWindowBlur() {
        if (!laneDrag) {
            return;
        }
        var started = laneDrag.started;
        cleanupLaneDrag();
        if (started) {
            armClickSuppression(CLICK_SUPPRESS_MS);
        }
    }

    function onLaneDragKeyDown(event) {
        if (!laneDrag) {
            return;
        }
        if (event.key !== 'Escape' && event.key !== 'Esc') {
            return;
        }
        if (!laneDrag.started) {
            cleanupLaneDrag();
            return;
        }
        var pointerId = laneDrag.pointerId;
        if (event.cancelable) {
            event.preventDefault();
        }
        event.stopPropagation();
        cleanupLaneDrag();
        armClickSuppression(120);
        poisonNextClickForPointer(pointerId);
        toast(lkT('Dragging cancelled.'), 'info');
    }

    function cleanupLaneDrag() {
        if (!laneDrag) {
            return;
        }
        var d = laneDrag;
        laneDrag = null;
        window.removeEventListener('pointermove', onLanePointerMove);
        window.removeEventListener('pointerup', onLanePointerUp);
        window.removeEventListener('pointercancel', onLanePointerCancel);
        window.removeEventListener('blur', onLaneWindowBlur);
        window.removeEventListener('keydown', onLaneDragKeyDown, true);
        if (d.raf) {
            window.cancelAnimationFrame(d.raf);
            d.raf = 0;
        }
        if (d.captureSet && d.captureTarget) {
            try {
                if (d.captureTarget.hasPointerCapture && d.captureTarget.hasPointerCapture(d.pointerId)) {
                    d.captureTarget.releasePointerCapture(d.pointerId);
                }
            } catch (releaseError) {
                /* pointer capture is released automatically on pointerup */
            }
        }
        if (d.lane) {
            d.lane.classList.remove('is-lane-drag-origin');
            d.lane.removeAttribute('aria-grabbed');
        }
        document.body.classList.remove('lk-is-lane-dragging');
        if (d.ghost && d.ghost.parentNode) {
            d.ghost.parentNode.removeChild(d.ghost);
        }
        if (d.dropLine && d.dropLine.parentNode) {
            d.dropLine.parentNode.removeChild(d.dropLine);
        }
    }

    async function performLaneMove(laneId, targetPosition) {
        if (!canWrite || busyCount > 0) {
            return;
        }
        var id = toId(laneId);
        var position = parseInt(targetPosition, 10);
        if (!id || !isFinite(position) || position < 1) {
            return;
        }
        if (!urls.moveLane) {
            toast(lkT('The move endpoint URL is missing. Refresh the page and try again.'), 'error');
            return;
        }
        beginBusy();
        var payload;
        try {
            var params = new URLSearchParams();
            params.set('csrf_token', getCsrfToken());
            params.set('swimlane_id', id);
            params.set('position', String(position));
            payload = await postForm(urls.moveLane, params);
        } catch (error) {
            endBusy();
            toast((error && error.message) ? error.message : lkT('Failed to reorder big tasks. Refresh the board and try again.'), 'error');
            try {
                await refreshBoard();
            } catch (refreshError) {
                toast(lkT('Failed to refresh board state. Refresh the page manually to confirm.'), 'error');
            }
            return;
        }
        endBusy();
        var refreshFailed = false;
        try {
            await refreshBoard({ flashLaneId: id });
        } catch (refreshError) {
            refreshFailed = true;
        }
        if (payload && payload.changed === false) {
            toast((payload && payload.message) || lkT('The big task is already at this position.'), 'info');
        } else {
            toast((payload && payload.message) || lkT('Big task order updated'), 'success');
        }
        if (refreshFailed) {
            toast(lkT('The big task order was saved, but the board refresh failed. Refresh the page manually to see the latest state.'), 'error');
        }
    }

    function moveLaneFromButton(button) {
        if (!button || button.disabled) {
            return;
        }
        var laneId = button.getAttribute('data-swimlane-id') || '';
        var position = button.getAttribute('data-position') || '';
        if (!laneId || !position) {
            return;
        }
        performLaneMove(laneId, position);
    }

    /* ---------------------------------------------------------------------
     * Event routing
     * ------------------------------------------------------------------- */
    function onAppClick(event) {
        if (event.defaultPrevented || !app) {
            return;
        }
        var target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        // Tag dropdown: a click outside an open picker closes it. The trigger
        // toggle below runs afterwards so switching pickers stays a single click.
        app.querySelectorAll('[data-tag-picker].is-open').forEach(function (picker) {
            if (!picker.contains(target)) {
                setTagPickerOpen(picker, false);
            }
        });
        var tagToggle = target.closest('[data-tag-toggle]');
        if (tagToggle && app.contains(tagToggle)) {
            event.preventDefault();
            toggleTagPicker(tagToggle);
            return;
        }
        // Progress quick presets inside #lk-progress-dialog.
        var presetTrigger = target.closest('[data-progress-preset]');
        if (presetTrigger && app.contains(presetTrigger)) {
            event.preventDefault();
            applyProgressPreset(presetTrigger);
            return;
        }
        // Parent strip: locate the parent card in-page when it is visible in
        // this board; archived/deleted parents fall through to their task page.
        var refLink = target.closest('a.lk-parent-ref-title[data-parent-ref-link]');
        if (refLink && region && region.contains(refLink)) {
            var refId = toId(refLink.getAttribute('data-parent-ref-link'));
            var refCard = refId ? region.querySelector('.lk-card[data-task-id="' + refId + '"]') : null;
            if (refCard) {
                event.preventDefault();
                var refLane = refCard.closest('.lk-lane');
                if (refLane && refLane.classList.contains('is-collapsed')) {
                    expandLane(refLane.getAttribute('data-swimlane-id'));
                }
                try {
                    refCard.scrollIntoView({ block: 'center', inline: 'center', behavior: 'auto' });
                } catch (scrollError) {
                    try {
                        refCard.scrollIntoView();
                    } catch (scrollError2) {
                        /* ignore */
                    }
                }
                flashElement(refCard, false);
                return;
            }
        }
        var trigger = target.closest('[data-action]');
        if (!trigger || !app.contains(trigger)) {
            return;
        }
        var action = trigger.getAttribute('data-action') || '';
        if (action === 'new-lane' || action === 'edit-lane' || action === 'delete-lane'
            || action === 'new-parent' || action === 'new-child' || action === 'unlink-child'
            || action === 'edit-progress' || action === 'add-comment' || action === 'archive-lane'
            || action === 'archive-card' || action === 'edit-card') {
            rememberDialogTrigger(action, trigger);
        }
        switch (action) {
            case 'new-lane':
                if (canWrite) {
                    openLaneDialog('create');
                }
                break;
            case 'edit-lane':
                if (canWrite) {
                    openLaneDialog('edit', {
                        swimlaneId: trigger.getAttribute('data-swimlane-id') || '',
                        name: trigger.getAttribute('data-lane-name') || '',
                        description: trigger.getAttribute('data-lane-description') || ''
                    });
                }
                break;
            case 'delete-lane': {
                if (!canWrite || !canDelete) {
                    break;
                }
                var deleteLane = trigger.closest('.lk-lane');
                var deleteLaneName = trigger.getAttribute('data-lane-name')
                    || (deleteLane ? deleteLane.getAttribute('data-lane-name') || '' : '');
                var deleteLaneId = trigger.getAttribute('data-swimlane-id')
                    || (deleteLane ? deleteLane.getAttribute('data-swimlane-id') || '' : '');
                var deleteCardCount = parseInt(trigger.getAttribute('data-lane-cards') || '0', 10);
                var deleteClosedCount = parseInt(trigger.getAttribute('data-lane-closed') || '0', 10);
                if (!isFinite(deleteCardCount) || deleteCardCount < 0) {
                    deleteCardCount = 0;
                }
                if (!isFinite(deleteClosedCount) || deleteClosedCount < 0) {
                    deleteClosedCount = 0;
                }
                var deleteMessage;
                var deleteNote;
                if (deleteCardCount > 0) {
                    deleteMessage = deleteClosedCount > 0
                        ? lkT('This big task has %d cards (%d closed). Deleting the big task permanently deletes these cards as well as their parent-child links, progress, and comments.', deleteCardCount, deleteClosedCount)
                        : lkT('This big task has %d cards. Deleting the big task permanently deletes these cards as well as their parent-child links, progress, and comments.', deleteCardCount);
                    deleteNote = lkT('This action cannot be undone and the task will not be archived.');
                } else {
                    deleteMessage = lkT('This big task has no cards. Deletion cannot be undone.');
                    deleteNote = lkT('This action cannot be undone.');
                }
                openConfirm({
                    kind: 'delete-lane',
                    action: urls.deleteLane || '',
                    fields: [['swimlane_id', deleteLaneId]],
                    title: lkT('Delete big task "%s"?', deleteLaneName || lkT('Untitled big task')),
                    message: deleteMessage,
                    note: deleteNote,
                    confirmLabel: lkT('Delete permanently'),
                    icon: 'fa-trash-o',
                    danger: true
                });
                break;
            }
            case 'new-parent':
                if (canWrite) {
                    openParentDialog(trigger);
                }
                break;
            case 'new-child':
                if (canWrite) {
                    openChildDialog(trigger);
                }
                break;
            case 'unlink-child': {
                if (!canWrite) {
                    break;
                }
                var taskId = trigger.getAttribute('data-task-id') || '';
                var taskTitle = trigger.getAttribute('data-task-title') || '';
                var childCard = trigger.closest('.lk-card');
                var childColumnTitle = (childCard && childCard.getAttribute('data-column-title')) || '';
                var unlinkMessage = childColumnTitle
                    ? lkT('"%s" will become a standalone parent card and remain in the "%s" column.', taskTitle || lkT('Untitled task'), childColumnTitle)
                    : lkT('"%s" will become a standalone parent card and remain in its current column.', taskTitle || lkT('Untitled task'));
                openConfirm({
                    kind: 'unlink-child',
                    action: urls.unlinkChild || '',
                    fields: [['task_id', taskId]],
                    title: lkT('Unlink parent and child?'),
                    message: unlinkMessage,
                    note: '',
                    confirmLabel: lkT('Unlink'),
                    icon: 'fa-chain-broken'
                });
                break;
            }
            case 'edit-progress':
                if (canWrite) {
                    openProgressDialog(trigger);
                }
                break;
            case 'add-comment':
                if (canWrite) {
                    openCommentDialog(trigger);
                }
                break;
            case 'archive-lane':
                if (canWrite) {
                    openArchiveLaneConfirm(trigger);
                }
                break;
            case 'archive-card':
                if (canWrite) {
                    openArchiveCardConfirm(trigger);
                }
                break;
            case 'edit-card':
                if (canWrite) {
                    openEditCardDialog(trigger);
                }
                break;
            case 'move-lane':
                if (canWrite) {
                    moveLaneFromButton(trigger.closest('button') || trigger);
                }
                break;
            case 'toggle-lane':
                toggleLane(trigger);
                break;
            case 'move-card':
                moveFromButton(trigger.closest('button') || trigger);
                break;
            case 'close-dialog':
                closeDialog(trigger.closest('dialog.lk-dialog'));
                break;
            default:
                break;
        }
    }

    function onAppSubmit(event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        if (!app || !app.contains(form) || !form.classList.contains('lk-form')) {
            return;
        }
        event.preventDefault();
        submitForm(form);
    }

    function onAppInput(event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target || !app) {
            return;
        }
        var form = target.closest('form.lk-form');
        if (!form || !app.contains(form)) {
            return;
        }
        if (target.hasAttribute('aria-invalid')) {
            target.removeAttribute('aria-invalid');
        }
        var box = form.querySelector('.lk-form-error');
        if (box && !box.hidden) {
            clearFormError(form);
        }
        if (target.id === 'lk-progress-range' || target.id === 'lk-progress-number') {
            syncProgressFromInput(target);
            return;
        }
        if (target.matches && target.matches('[data-tag-picker] input[name="tags[]"]')) {
            updateTagPickerSummary(tagPickerOf(target));
        }
    }

    function onAppKeyDown(event) {
        if (event.defaultPrevented || !app) {
            return;
        }
        if (event.key !== 'Escape' && event.key !== 'Esc') {
            return;
        }
        var openPicker = app.querySelector('[data-tag-picker].is-open');
        if (!openPicker) {
            return;
        }
        // Escape only closes the dropdown; the surrounding dialog stays open.
        event.preventDefault();
        event.stopPropagation();
        setTagPickerOpen(openPicker, false);
        var trigger = openPicker.querySelector('[data-tag-toggle]');
        if (trigger) {
            try {
                trigger.focus({ preventScroll: true });
            } catch (focusError) {
                trigger.focus();
            }
        }
    }

    function bindDialog(dialog) {
        if (!dialog) {
            return;
        }
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                closeDialog(dialog);
            }
        });
        dialog.addEventListener('cancel', function (event) {
            var form = dialogForm(dialog);
            if (form && form.dataset.busy === '1') {
                event.preventDefault();
            }
        });
        dialog.addEventListener('close', function () {
            resetDialog(dialog);
            restoreDialogFocus();
        });
    }

    /* ---------------------------------------------------------------------
     * Archive page: collapsible completed big tasks
     * (localStorage: lk-archive-collapsed:{projectId})
     *
     * The archive page has no #lk-app and no board interactions; only the
     * per-lane "收起/展开" and "全部收起/全部展开" controls live here. Bodies
     * stay server-rendered and expanded by default, so the page remains fully
     * readable without JavaScript. Controls are rendered hidden and revealed
     * only after this initializer has bound them.
     * ------------------------------------------------------------------- */
    function initArchiveCollapse() {
        var root = document.querySelector('.lk-archive');
        if (!root || root.dataset.lkCollapseReady === '1') {
            return;
        }

        var lanes = Array.prototype.slice.call(root.querySelectorAll('.lk-archive-lane[data-swimlane-id]'));
        if (!lanes.length) {
            return;
        }

        var archiveProjectId = root.dataset.projectId || '0';
        var storageKey = 'lk-archive-collapsed:' + archiveProjectId;
        var archiveCollapsedIds = new Set();
        try {
            var raw = window.localStorage.getItem(storageKey);
            if (raw) {
                var parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    parsed.slice(0, 200).forEach(function (item) {
                        var value = String(item);
                        if (/^\d+$/.test(value)) {
                            archiveCollapsedIds.add(value);
                        }
                    });
                }
            }
        } catch (storageError) {
            archiveCollapsedIds = new Set();
        }

        var entries = [];
        lanes.forEach(function (lane) {
            var laneId = String(lane.getAttribute('data-swimlane-id') || '');
            var toggle = lane.querySelector('[data-archive-toggle]');
            var body = lane.querySelector('.lk-archive-lane-body');
            if (!laneId || !toggle || !body) {
                return;
            }
            if (!body.id) {
                body.id = 'lk-archive-lane-body-' + laneId;
            }
            if (!toggle.hasAttribute('aria-controls')) {
                toggle.setAttribute('aria-controls', body.id);
            }
            entries.push({ lane: lane, id: laneId, toggle: toggle, body: body });
            toggle.hidden = false;
        });

        if (!entries.length) {
            return;
        }

        function applyArchiveEntry(entry, collapsed) {
            entry.lane.classList.toggle('is-collapsed', collapsed);
            if (collapsed) {
                entry.lane.dataset.collapsed = '1';
            } else {
                delete entry.lane.dataset.collapsed;
            }
            entry.body.hidden = collapsed;
            entry.toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');

            var label = entry.toggle.querySelector('[data-archive-toggle-label]');
            if (label) {
                label.textContent = collapsed ? lkT('Expand') : lkT('Collapse');
            }

            var icon = entry.toggle.querySelector('.fa');
            if (icon) {
                icon.classList.toggle('fa-chevron-down', collapsed);
                icon.classList.toggle('fa-chevron-up', !collapsed);
            }

            var name = entry.toggle.getAttribute('data-lane-name') || '';
            var text = name
                ? lkT(collapsed ? 'Expand deliverables for big task "%s"' : 'Collapse deliverables for big task "%s"', name)
                : lkT(collapsed ? 'Expand deliverables for big task' : 'Collapse deliverables for big task');
            entry.toggle.setAttribute('aria-label', text);
            entry.toggle.setAttribute('title', text);
        }

        function saveArchiveCollapsed() {
            var present = new Set();
            entries.forEach(function (entry) {
                present.add(entry.id);
            });
            archiveCollapsedIds.forEach(function (id) {
                if (!present.has(id)) {
                    archiveCollapsedIds.delete(id);
                }
            });
            var values = [];
            entries.forEach(function (entry) {
                if (archiveCollapsedIds.has(entry.id)) {
                    values.push(Number(entry.id));
                }
            });
            try {
                window.localStorage.setItem(storageKey, JSON.stringify(values));
            } catch (storageError) {
                /* private mode / disabled storage — keep the in-memory state */
            }
        }

        var allToggle = root.querySelector('[data-archive-toggle-all]');
        if (allToggle) {
            allToggle.setAttribute('aria-controls', entries.map(function (entry) {
                return entry.body.id;
            }).join(' '));
        }

        function syncArchiveAllToggle() {
            if (!allToggle) {
                return;
            }
            allToggle.hidden = false;
            var allCollapsed = entries.every(function (entry) {
                return entry.lane.classList.contains('is-collapsed');
            });
            allToggle.dataset.allCollapsed = allCollapsed ? '1' : '0';
            allToggle.setAttribute('aria-expanded', allCollapsed ? 'false' : 'true');

            var label = allToggle.querySelector('[data-archive-toggle-all-label]');
            if (label) {
                label.textContent = allCollapsed ? lkT('Expand all') : lkT('Collapse all');
            }

            var icon = allToggle.querySelector('.fa');
            if (icon) {
                icon.classList.toggle('fa-expand', allCollapsed);
                icon.classList.toggle('fa-compress', !allCollapsed);
            }

            var text = lkT(allCollapsed ? 'Expand all archived big tasks (%d)' : 'Collapse all archived big tasks (%d)', entries.length);
            allToggle.setAttribute('aria-label', text);
            allToggle.setAttribute('title', text);
        }

        entries.forEach(function (entry) {
            applyArchiveEntry(entry, archiveCollapsedIds.has(entry.id));
            entry.toggle.addEventListener('click', function () {
                var next = !entry.lane.classList.contains('is-collapsed');
                applyArchiveEntry(entry, next);
                if (next) {
                    archiveCollapsedIds.add(entry.id);
                } else {
                    archiveCollapsedIds.delete(entry.id);
                }
                saveArchiveCollapsed();
                syncArchiveAllToggle();
            });
        });

        if (allToggle) {
            allToggle.addEventListener('click', function () {
                var allCollapsed = entries.every(function (entry) {
                    return entry.lane.classList.contains('is-collapsed');
                });
                var next = !allCollapsed;
                entries.forEach(function (entry) {
                    applyArchiveEntry(entry, next);
                    if (next) {
                        archiveCollapsedIds.add(entry.id);
                    } else {
                        archiveCollapsedIds.delete(entry.id);
                    }
                });
                saveArchiveCollapsed();
                syncArchiveAllToggle();
            });
        }

        saveArchiveCollapsed();
        syncArchiveAllToggle();
        root.dataset.lkCollapseReady = '1';
        root.classList.add('has-archive-collapse');
    }

    /* ---------------------------------------------------------------------
     * Archive page: administrator-only big-task deletion
     *
     * The archive page has no #lk-app confirm dialog, so this module owns the
     * small delete dialog. Deletion itself goes through the same deleteLane
     * endpoint as the board (AJAX + reusable CSRF + admin-only server check),
     * which cascades every card in the lane; on success the archive reloads.
     * ------------------------------------------------------------------- */
    function initArchiveDelete() {
        var root = document.querySelector('.lk-archive');
        if (!root || root.dataset.lkDeleteReady === '1' || root.dataset.canDelete !== '1') {
            return;
        }

        var dialog = root.querySelector('[data-archive-delete-dialog]');
        var form = document.getElementById('lk-archive-delete-form');
        var triggers = Array.prototype.slice.call(root.querySelectorAll('[data-archive-delete]'));
        if (!dialog || !form || !triggers.length) {
            return;
        }

        var title = document.getElementById('lk-archive-delete-title');
        var message = document.getElementById('lk-archive-delete-message');
        var note = document.getElementById('lk-archive-delete-note');
        var laneInput = document.getElementById('lk-archive-delete-lane-id');
        var errorBox = document.getElementById('lk-archive-delete-error');
        var submit = document.getElementById('lk-archive-delete-submit');
        var submitLabel = submit ? submit.querySelector('[data-archive-delete-submit-label]') : null;
        var busy = false;

        function clearArchiveDeleteError() {
            if (!errorBox) {
                return;
            }
            errorBox.hidden = true;
            var text = errorBox.querySelector('.lk-form-error-text');
            if (text) {
                text.textContent = '';
            }
        }

        function showArchiveDeleteError(textMessage) {
            if (!errorBox) {
                return;
            }
            var text = errorBox.querySelector('.lk-form-error-text');
            if (text) {
                text.textContent = String(textMessage || lkT('Failed to delete big task. Please try again later.'));
            }
            errorBox.hidden = false;
        }

        function setArchiveDeleteBusy(nextBusy) {
            busy = !!nextBusy;
            if (submit) {
                submit.disabled = busy;
            }
            if (submitLabel) {
                submitLabel.textContent = busy ? lkT('Deleting…') : lkT('Delete permanently');
            }
            dialog.dataset.busy = busy ? '1' : '0';
        }

        function closeArchiveDeleteDialog() {
            if (busy) {
                return;
            }
            if (typeof dialog.close === 'function' && dialog.open) {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
        }

        function openArchiveDeleteDialog(trigger) {
            clearArchiveDeleteError();
            setArchiveDeleteBusy(false);
            form.reset();

            var laneId = trigger.getAttribute('data-swimlane-id') || '';
            var laneName = trigger.getAttribute('data-lane-name') || lkT('Untitled big task');
            var cardCount = parseInt(trigger.getAttribute('data-card-count') || '0', 10);
            var closedCount = parseInt(trigger.getAttribute('data-closed-count') || '0', 10);
            if (!isFinite(cardCount) || cardCount < 0) {
                cardCount = 0;
            }
            if (!isFinite(closedCount) || closedCount < 0) {
                closedCount = 0;
            }

            if (laneInput) {
                laneInput.value = laneId;
            }
            if (title) {
                title.textContent = lkT('Delete big task "%s"?', laneName);
            }
            if (message) {
                if (cardCount > 0) {
                    message.textContent = closedCount > 0
                        ? lkT('This archive delete has %d cards (%d closed). Deleting permanently removes these cards, their parent-child links, progress, and comments, and removes the big task from the archive.', cardCount, closedCount)
                        : lkT('This archive delete has %d cards. Deleting permanently removes these cards, their parent-child links, progress, and comments, and removes the big task from the archive.', cardCount);
                } else {
                    message.textContent = lkT('This archived big task has no cards. It will be removed from the archive.');
                }
            }
            if (note) {
                note.textContent = lkT('This action cannot be undone and no archive record will be kept.');
            }

            if (typeof dialog.showModal === 'function') {
                dialog.showModal();
            } else {
                dialog.setAttribute('open', 'open');
            }
        }

        triggers.forEach(function (trigger) {
            trigger.hidden = false;
            trigger.addEventListener('click', function () {
                openArchiveDeleteDialog(trigger);
            });
        });

        dialog.querySelectorAll('[data-archive-delete-cancel]').forEach(function (button) {
            button.addEventListener('click', closeArchiveDeleteDialog);
        });
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                closeArchiveDeleteDialog();
            }
        });
        dialog.addEventListener('cancel', function (event) {
            if (busy) {
                event.preventDefault();
            }
        });
        dialog.addEventListener('close', function () {
            if (!busy) {
                clearArchiveDeleteError();
            }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) {
                return;
            }
            clearArchiveDeleteError();
            setArchiveDeleteBusy(true);

            var action = form.getAttribute('action') || root.dataset.deleteLaneUrl || '';
            fetch(action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: new FormData(form)
            }).then(function (response) {
                return response.text().then(function (text) {
                    var data = null;
                    try {
                        data = JSON.parse(text);
                    } catch (parseError) {
                        data = null;
                    }
                    return { ok: response.ok, status: response.status, data: data };
                });
            }).then(function (result) {
                if (result.ok && result.data && result.data.ok) {
                    window.location.reload();
                    return;
                }
                setArchiveDeleteBusy(false);
                showArchiveDeleteError(
                    (result.data && result.data.message) || lkT('Failed to delete big task. Please try again later.')
                );
            }).catch(function () {
                setArchiveDeleteBusy(false);
                showArchiveDeleteError(lkT('Network error. Failed to delete the big task; please try again later.'));
            });
        });

        root.dataset.lkDeleteReady = '1';
    }

    /* ---------------------------------------------------------------------
     * Boot
     * ------------------------------------------------------------------- */
    function boot() {
        loadUIMessages();
        initHelpTips();
        initArchiveCollapse();
        initArchiveDelete();

        app = document.getElementById('lk-app');
        if (!app || app.dataset.lkReady === '1') {
            return;
        }
        region = app.querySelector('#lk-board-region');
        if (!region) {
            return;
        }
        projectId = app.dataset.projectId || '';
        canWrite = app.dataset.canWrite === '1';
        canDelete = app.dataset.canDelete === '1';
        urls = {
            board: app.dataset.boardUrl || '',
            card: app.dataset.cardUrl || '',
            move: app.dataset.moveUrl || '',
            createLane: app.dataset.createLaneUrl || '',
            updateLane: app.dataset.updateLaneUrl || '',
            deleteLane: app.dataset.deleteLaneUrl || '',
            createParent: app.dataset.createParentUrl || '',
            createChild: app.dataset.createChildUrl || '',
            unlinkChild: app.dataset.unlinkChildUrl || '',
            archive: app.dataset.archiveUrl || '',
            updateProgress: app.dataset.updateProgressUrl || '',
            addComment: app.dataset.addCommentUrl || '',
            archiveLane: app.dataset.archiveLaneUrl || '',
            archiveCard: app.dataset.archiveCardUrl || '',
            restoreLane: app.dataset.restoreLaneUrl || '',
            moveLane: app.dataset.moveLaneUrl || '',
            updateCard: app.dataset.updateCardUrl || ''
        };

        collapsedIds = loadCollapsedIds();
        applyCollapsedState();
        hardenDraggables();
        syncTagPickers();

        region.addEventListener('pointerdown', onPointerDown);
        region.addEventListener('pointerdown', onLanePointerDown);
        // Chrome tries native link/text drag first without this; keep the board
        // on Pointer Events only.
        region.addEventListener('dragstart', function (event) {
            event.preventDefault();
        }, true);
        app.addEventListener('click', onAppClick);
        app.addEventListener('submit', onAppSubmit);
        app.addEventListener('input', onAppInput);
        app.addEventListener('change', onAppInput);
        app.addEventListener('keydown', onAppKeyDown, true);
        window.addEventListener('resize', scheduleTagPickerPosition);
        window.addEventListener('scroll', scheduleTagPickerPosition, true);
        // The dialog opening animation temporarily establishes a containing
        // block, so re-anchor an already-open tag panel once it has finished.
        app.addEventListener('animationend', scheduleTagPickerPosition);
        window.addEventListener('click', onSuppressClick, true);

        bindDialog(document.getElementById('lk-lane-dialog'));
        bindDialog(document.getElementById('lk-parent-dialog'));
        bindDialog(document.getElementById('lk-child-dialog'));
        bindDialog(document.getElementById('lk-progress-dialog'));
        bindDialog(document.getElementById('lk-comment-dialog'));
        bindDialog(document.getElementById('lk-confirm-dialog'));
        bindDialog(document.getElementById('lk-card-dialog'));

        app.dataset.lkReady = '1';
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
})();
