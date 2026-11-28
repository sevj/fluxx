(function () {
    document.addEventListener('DOMContentLoaded', function () {
        const runtimeMonitor = document.querySelector('[data-runtime-monitor]');

        if (!runtimeMonitor) {
            return;
        }

        const snapshotUrl = runtimeMonitor.dataset.runtimeSnapshotUrl;
        const labels = {
            backlog: runtimeMonitor.dataset.runtimeLabelBacklog || 'Backlog',
            inFlight: runtimeMonitor.dataset.runtimeLabelInFlight || 'In flight',
            consumers: runtimeMonitor.dataset.runtimeLabelConsumers || 'Consumers',
            activeLocks: runtimeMonitor.dataset.runtimeLabelActiveLocks || 'Active locks',
            oldestPending: runtimeMonitor.dataset.runtimeLabelOldestPending || 'Oldest pending',
            transport: runtimeMonitor.dataset.runtimeLabelTransport || 'Transport',
            stream: runtimeMonitor.dataset.runtimeLabelStream || 'Redis stream',
            group: runtimeMonitor.dataset.runtimeLabelGroup || 'Redis group',
            noWorkers: runtimeMonitor.dataset.runtimeLabelNoWorkers || 'No active consumer was detected.',
            noMessages: runtimeMonitor.dataset.runtimeLabelNoMessages || 'No message is currently visible in the fluxx queue.',
            stateLive: runtimeMonitor.dataset.runtimeLabelStateLive || 'Live',
            stateError: runtimeMonitor.dataset.runtimeLabelStateError || 'Error',
            stateOffline: runtimeMonitor.dataset.runtimeLabelStateOffline || 'Offline',
            queued: runtimeMonitor.dataset.runtimeLabelMessageQueued || 'Queued',
            inFlightState: runtimeMonitor.dataset.runtimeLabelMessageInFlight || 'In flight',
            refreshFailed: runtimeMonitor.dataset.runtimeLabelRefreshFailed || 'Snapshot request failed',
            workerStateProcessing: runtimeMonitor.dataset.runtimeLabelWorkerStateProcessing || 'Processing',
            workerStateActive: runtimeMonitor.dataset.runtimeLabelWorkerStateActive || 'Active',
            workerStateIdle: runtimeMonitor.dataset.runtimeLabelWorkerStateIdle || 'Idle',
            workerStateStopped: runtimeMonitor.dataset.runtimeLabelWorkerStateStopped || 'Stopped',
            workerName: runtimeMonitor.dataset.runtimeLabelWorkerName || 'Worker',
            workerState: runtimeMonitor.dataset.runtimeLabelWorkerState || 'State',
            workerPending: runtimeMonitor.dataset.runtimeLabelWorkerPending || 'Pending',
            workerLastSeen: runtimeMonitor.dataset.runtimeLabelWorkerLastSeen || 'Last seen',
            workerCurrentEmpty: runtimeMonitor.dataset.runtimeLabelWorkerCurrentEmpty || 'No message is currently being handled.',
            workerMessage: runtimeMonitor.dataset.runtimeLabelWorkerMessage || 'Message',
            workerCurrent: runtimeMonitor.dataset.runtimeLabelWorkerCurrent || 'Current message',
            workerRuntime: runtimeMonitor.dataset.runtimeLabelWorkerRuntime || 'Runtime',
            noLocks: runtimeMonitor.dataset.runtimeLabelNoLocks || 'No active workflow lock was detected.',
            rateLimitName: runtimeMonitor.dataset.runtimeLabelRatelimitName || 'Limiter',
            rateLimitRemaining: runtimeMonitor.dataset.runtimeLabelRatelimitRemaining || 'Remaining',
            rateLimitUsage: runtimeMonitor.dataset.runtimeLabelRatelimitUsage || 'Usage',
            rateLimitRetry: runtimeMonitor.dataset.runtimeLabelRatelimitRetry || 'Next availability',
            rateLimitReset: runtimeMonitor.dataset.runtimeLabelRatelimitReset || 'Resets in',
            rateLimitError: runtimeMonitor.dataset.runtimeLabelRatelimitError || 'Rate limiter monitoring is unavailable.',
            lockWorkflow: runtimeMonitor.dataset.runtimeLabelLockWorkflow || 'Workflow',
            lockRun: runtimeMonitor.dataset.runtimeLabelLockRun || 'Run',
            lockScope: runtimeMonitor.dataset.runtimeLabelLockScope || 'Scope',
            lockKey: runtimeMonitor.dataset.runtimeLabelLockKey || 'Lock key',
            lockAcquired: runtimeMonitor.dataset.runtimeLabelLockAcquired || 'Acquired',
            releaseLock: runtimeMonitor.dataset.runtimeLabelReleaseLock || 'Release lock',
            releaseLockConfirm: runtimeMonitor.dataset.runtimeLabelReleaseLockConfirm || 'Release the lock owned by this run?',
            loadMoreLocks: runtimeMonitor.dataset.runtimeLabelLoadMoreLocks || 'Load %count% more locks',
            loadMoreMessages: runtimeMonitor.dataset.runtimeLabelLoadMoreMessages || 'Load %count% more messages',
            pausePolling: runtimeMonitor.dataset.runtimeLabelPausePolling || 'Pause polling',
            resumePolling: runtimeMonitor.dataset.runtimeLabelResumePolling || 'Resume polling',
            lockActions: runtimeMonitor.dataset.runtimeLabelLockActions || 'Actions',
            messageRun: runtimeMonitor.dataset.runtimeLabelMessageRun || 'Run',
            messageState: runtimeMonitor.dataset.runtimeLabelMessageState || 'State',
            messageWorkflow: runtimeMonitor.dataset.runtimeLabelMessageWorkflow || 'Workflow',
            messageStep: runtimeMonitor.dataset.runtimeLabelMessageStep || 'Step',
            messageConsumer: runtimeMonitor.dataset.runtimeLabelMessageConsumer || 'Consumer',
            messageDelivery: runtimeMonitor.dataset.runtimeLabelMessageDelivery || 'Delivery',
            messageAge: runtimeMonitor.dataset.runtimeLabelMessageAge || 'Age',
        };
        const summaryTarget = runtimeMonitor.querySelector('[data-runtime-summary]');
        const queueTarget = runtimeMonitor.querySelector('[data-runtime-queue]');
        const workersTarget = runtimeMonitor.querySelector('[data-runtime-workers]');
        const locksTarget = runtimeMonitor.querySelector('[data-runtime-locks]');
        const rateLimitSection = runtimeMonitor.querySelector('[data-runtime-ratelimit-section]');
        const rateLimitTarget = runtimeMonitor.querySelector('[data-runtime-ratelimit]');
        const messagesTarget = runtimeMonitor.querySelector('[data-runtime-messages]');
        const stateTarget = runtimeMonitor.querySelector('[data-runtime-state]');
        const refreshTarget = runtimeMonitor.querySelector('[data-runtime-refresh]');
        const errorTarget = runtimeMonitor.querySelector('[data-runtime-error]');
        const runtimeLoader = runtimeMonitor.querySelector('[data-runtime-loader]');
        const runtimePollingToggle = runtimeMonitor.querySelector('[data-runtime-poll-toggle]');
        const runtimePollingToggleLabel = runtimePollingToggle
            ? runtimePollingToggle.querySelector('[data-button-label]')
            : null;
        const runtimePollingStorageKey = 'fluxx-runtime-polling-enabled:' + window.location.pathname;
        const LOAD_MORE_PAGE_SIZE = 10;
        let requestInFlight = false;
        let runtimePollingEnabled = true;
        let runtimeRefreshTimer = null;
        let runtimePollingGeneration = 0;
        let latestLocks = [];
        let latestMessages = [];
        let locksVisibleCount = LOAD_MORE_PAGE_SIZE;
        let messagesVisibleCount = LOAD_MORE_PAGE_SIZE;

        try {
            const storedRuntimePollingState = sessionStorage.getItem(runtimePollingStorageKey);

            if (storedRuntimePollingState === 'false') {
                runtimePollingEnabled = false;
            }
        } catch (error) {
            // Ignore storage failures and keep polling enabled by default.
        }

        runtimeMonitor.addEventListener('submit', function (event) {
            const form = event.target instanceof HTMLFormElement
                ? event.target
                : event.target.closest('form');

            if (!form) {
                return;
            }

            const confirmMessage = form.getAttribute('data-lock-release-confirm');
            if (!confirmMessage) {
                return;
            }

            if (!window.confirm(confirmMessage)) {
                event.preventDefault();
                event.stopPropagation();
            }
        });

        const escapeHtml = function (value) {
            return String(value)
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        };

        const formatDateTime = function (value) {
            if (!value) {
                return '-';
            }

            return new Date(value).toLocaleString(locale);
        };

        const formatDuration = function (milliseconds) {
            if (milliseconds === null || milliseconds === undefined) {
                return '-';
            }

            if (milliseconds < 1000) {
                return milliseconds + ' ms';
            }

            const seconds = milliseconds / 1000;

            if (seconds < 60) {
                return seconds.toFixed(1) + ' s';
            }

            const minutes = Math.floor(seconds / 60);

            if (minutes < 60) {
                return minutes + ' min ' + String(Math.floor(seconds % 60)).padStart(2, '0') + ' s';
            }

            return Math.floor(minutes / 60) + ' h ' + String(minutes % 60).padStart(2, '0') + ' min';
        };

        const formatMemory = function (bytes) {
            if (bytes === null || bytes === undefined) {
                return '-';
            }

            return (bytes / 1048576).toFixed(1) + ' MB';
        };

        const liveTarget = runtimeMonitor.querySelector('[data-runtime-live]');
        const dotTarget = runtimeMonitor.querySelector('[data-runtime-dot]');
        const locale = document.documentElement.lang || undefined;
        let liveState = 'loading';

        const formatTime = function (value) {
            return value ? new Date(value).toLocaleTimeString(locale) : '-';
        };

        // The live indicator: a spinner until the first snapshot, then a dot toned by state
        // (pulsing while polling is on), the state's label and the last refresh time.
        const setState = function (state, label) {
            liveState = state;

            if (stateTarget) {
                stateTarget.textContent = label;
            }

            if (liveTarget) {
                liveTarget.className = 'sy-live' + (state === 'error' ? ' error' : state === 'offline' ? ' offline' : '');
            }

            syncLiveDot();
        };

        const syncLiveDot = function () {
            if (!dotTarget) {
                return;
            }

            const tones = { live: 'running', error: 'bad', offline: 'warning' };
            dotTarget.hidden = liveState === 'loading';
            dotTarget.className = 'sy-dot ' + (runtimePollingEnabled ? tones[liveState] || 'neutral' : 'off')
                + (runtimePollingEnabled && liveState === 'live' ? ' pulse' : '');
        };

        const setError = function (message) {
            if (!errorTarget) {
                return;
            }

            if (!message) {
                errorTarget.hidden = true;
                errorTarget.textContent = '';
                return;
            }

            errorTarget.hidden = false;
            errorTarget.innerHTML = '<span class="sy-dot bad"></span><div>' + escapeHtml(message) + '</div>';
        };

        const setRuntimeLoading = function (loading) {
            if (!runtimeLoader) {
                return;
            }

            runtimeLoader.hidden = !(loading && liveState === 'loading');
            syncLiveDot();
        };

        const syncRuntimePollingUi = function () {
            if (runtimePollingToggle && runtimePollingToggleLabel) {
                runtimePollingToggleLabel.textContent = runtimePollingEnabled ? labels.pausePolling : labels.resumePolling;
                runtimePollingToggle.setAttribute('aria-pressed', String(runtimePollingEnabled));
            }

            setRuntimeLoading(runtimePollingEnabled);
        };

        const stopRuntimeRefresh = function () {
            if (runtimeRefreshTimer !== null) {
                window.clearTimeout(runtimeRefreshTimer);
                runtimeRefreshTimer = null;
            }
        };

        // Table helpers: rows are display:contents inside the .sy-table grid; every cell carries
        // its column label, shown when the table is narrow enough to turn into cards.
        const cell = function (label, content, className) {
            return '<span role="cell"' + (className ? ' class="' + className + '"' : '') + '>'
                + '<span class="sy-cell-label">' + escapeHtml(label) + '</span>' + content + '</span>';
        };
        const stack = function (label, lines) {
            return cell(label, '<span class="fx-stack">' + lines.filter(Boolean).join('') + '</span>');
        };
        const line = function (value, className) {
            return '<span' + (className ? ' class="' + className + '"' : '') + '>' + escapeHtml(value) + '</span>';
        };
        const note = function (value) {
            return line(value, 'fx-note');
        };
        const row = function (cells, className) {
            return '<div class="sy-tr' + (className ? ' ' + className : '') + '" role="row">' + cells.join('') + '</div>';
        };
        const fullRow = function (content) {
            return '<div class="fx-span" role="row">' + content + '</div>';
        };
        const empty = function (message) {
            return fullRow('<div class="sy-empty">' + escapeHtml(message) + '</div>');
        };
        const loadMore = function (attribute, label, hiddenCount) {
            return fullRow('<div class="fx-load-more"><button type="button" class="sy-btn sm" ' + attribute + '>'
                + escapeHtml(label.replace('%count%', String(Math.min(hiddenCount, LOAD_MORE_PAGE_SIZE))))
                + '</button></div>');
        };
        const badge = function (tone, label) {
            return '<span class="sy-badge ' + tone + '">' + escapeHtml(label) + '</span>';
        };
        // A step type pill: Fluxx's own types by class, a host's hex colour through --step-tone.
        const stepPill = function (tone, toneStyle, label) {
            return '<span class="sy-step ' + escapeHtml(tone || 'custom') + '"'
                + (toneStyle ? ' style="' + escapeHtml(toneStyle) + '"' : '') + '><i></i>' + escapeHtml(label) + '</span>';
        };

        const renderSummary = function (summary) {
            if (!summaryTarget) {
                return;
            }

            summaryTarget.innerHTML = [
                [labels.backlog, summary.backlogCount],
                [labels.inFlight, summary.inFlightCount],
                [labels.consumers, summary.consumerCount],
                [labels.activeLocks, summary.activeLockCount],
                [labels.oldestPending, formatDuration(summary.oldestPendingAgeMs)],
            ].map(function (item) {
                return '<div class="sy-kpi">'
                    + '<div class="sy-th">' + escapeHtml(item[0]) + '</div>'
                    + '<div class="value"><strong>' + escapeHtml(item[1] ?? '-') + '</strong></div>'
                    + '</div>';
            }).join('');
        };

        const renderLocks = function (locks) {
            if (!locksTarget) {
                return;
            }

            latestLocks = locks;

            if (!locks.length) {
                locksVisibleCount = LOAD_MORE_PAGE_SIZE;
                locksTarget.innerHTML = empty(labels.noLocks);
                return;
            }

            const lockReleaseUrlTemplate = runtimeMonitor.dataset.runtimeLockReleaseUrl || '';
            const lockReleaseToken = runtimeMonitor.dataset.runtimeLockReleaseToken || '';
            const visibleLocks = locks.slice(0, locksVisibleCount);
            const hiddenLockCount = locks.length - visibleLocks.length;
            let lockRows = visibleLocks.map(function (lock) {
                const runId = lock.runId || '';
                const releaseUrl = lockReleaseUrlTemplate.replace('__RUN_ID__', encodeURIComponent(runId));
                const releaseAction = runId && lockReleaseUrlTemplate
                    ? '<form method="post" action="' + escapeHtml(releaseUrl) + '" class="fx-inline-form" data-lock-release-confirm="' + escapeHtml(labels.releaseLockConfirm) + '">'
                        + '<input type="hidden" name="_token" value="' + escapeHtml(lockReleaseToken) + '">'
                        + '<input type="hidden" name="_redirect" value="' + escapeHtml(window.location.pathname) + '">'
                        + '<button type="submit" class="sy-btn sm dng">' + escapeHtml(labels.releaseLock) + '</button>'
                        + '</form>'
                    : '';

                return row([
                    stack(labels.lockWorkflow, [line(lock.workflowName || lock.workflowCode || '-', 'strong'), note(lock.workflowCode || '-')]),
                    stack(labels.lockRun, [line(runId || '-', 'sy-m'), lock.status ? note(lock.status) : '']),
                    cell(labels.lockScope, '<span class="sy-chip fx-chip-wrap">' + escapeHtml(lock.scope || '-') + '</span>'),
                    stack(labels.lockKey, [line(lock.lockKey || '-', 'fx-break'), lock.businessPartitionKey ? note(lock.businessPartitionKey) : '']),
                    cell(labels.lockAcquired, escapeHtml(formatDateTime(lock.acquiredAt))),
                    cell(labels.lockActions, releaseAction, 'r'),
                ]);
            }).join('');

            if (hiddenLockCount > 0) {
                lockRows += loadMore('data-runtime-load-more-locks', labels.loadMoreLocks, hiddenLockCount);
            }

            locksTarget.innerHTML = lockRows;
        };

        const renderRateLimiters = function (rateLimiters) {
            if (!rateLimitTarget || !rateLimitSection) {
                return;
            }

            const rows = (rateLimiters && rateLimiters.limiters) || [];
            const monitoringFailed = !rateLimiters || rateLimiters.ok === false;

            if (!rows.length && !monitoringFailed) {
                rateLimitSection.hidden = true;

                return;
            }

            rateLimitSection.hidden = false;

            if (monitoringFailed) {
                rateLimitTarget.innerHTML = empty((rateLimiters && rateLimiters.error) || labels.rateLimitError);
                return;
            }

            rateLimitTarget.innerHTML = rows.map(function (limiter) {
                if (!limiter.ok) {
                    return row([
                        cell(labels.rateLimitName, line(limiter.name, 'strong')),
                        cell(labels.rateLimitUsage, line(limiter.error || labels.rateLimitError, 'fx-error'), 'fx-span-rest'),
                    ], 'bad');
                }

                const remaining = limiter.remaining ?? 0;
                const limit = limiter.limit ?? 0;
                const used = Math.min(Math.max(limiter.usedPercent ?? 0, 0), 100);
                const tone = used >= 90 ? 'bad' : used >= 70 ? 'warning' : 'ok';
                const usage = '<span class="sy-quota fx-grow"><span class="sy-bar-track fx-track ' + tone + '"><span style="width: ' + used + '%"></span></span><span>' + escapeHtml(used + '%') + '</span></span>';
                const retry = limiter.accepted
                    ? '-'
                    : '<span class="fx-stack">' + line(formatDuration(limiter.retryAfterMs)) + note(formatDateTime(limiter.retryAfterAt)) + '</span>';
                const reset = limiter.resetMs === null || limiter.resetMs === undefined
                    ? '-'
                    : '<span class="fx-stack">' + line(formatDuration(limiter.resetMs)) + note(formatDateTime(limiter.resetAt)) + '</span>';

                return row([
                    cell(labels.rateLimitName, line(limiter.name, 'strong')),
                    cell(labels.rateLimitRemaining, escapeHtml(remaining + ' / ' + limit), 'r'),
                    cell(labels.rateLimitUsage, usage),
                    cell(labels.rateLimitRetry, retry),
                    cell(labels.rateLimitReset, reset),
                ]);
            }).join('');
        };

        const renderQueue = function (queue, queues) {
            if (!queueTarget) {
                return;
            }

            // Several transports: listed in the order workers read them, each with its backlog.
            if (Array.isArray(queues) && queues.length > 1) {
                queue = {
                    name: queues.map(function (item) { return (item.name || '-') + ' (' + (item.backlogCount || 0) + ')'; }).join(' → '),
                    stream: queues.map(function (item) { return item.stream || '-'; }).join(' → '),
                    group: queue.group,
                };
            }

            queueTarget.innerHTML = [
                [labels.transport, queue.name],
                [labels.stream, queue.stream],
                [labels.group, queue.group],
            ].map(function (item) {
                return '<dt>' + escapeHtml(item[0]) + '</dt><dd>' + escapeHtml(item[1] || '-') + '</dd>';
            }).join('');
        };

        const renderWorkers = function (workers) {
            if (!workersTarget) {
                return;
            }

            const visibleWorkers = workers.filter(function (worker) {
                return worker.state !== 'offline' && worker.state !== 'stopped';
            });

            if (!visibleWorkers.length) {
                workersTarget.innerHTML = empty(labels.noWorkers);
                return;
            }

            const stateLabelMap = {
                processing: labels.workerStateProcessing,
                active: labels.workerStateActive,
                idle: labels.workerStateIdle,
                offline: labels.stateOffline,
                stopped: labels.workerStateStopped,
            };
            const stateToneMap = {
                processing: 'running',
                active: 'running',
                idle: 'neutral',
                offline: 'bad',
                stopped: 'bad',
            };

            workersTarget.innerHTML = visibleWorkers.map(function (worker) {
                const workerMeta = [];
                const progress = worker.stepProgress
                    ? '<span class="sy-quota fx-progress"><span class="sy-bar-track fx-track" role="progressbar" aria-valuenow="' + escapeHtml(worker.stepProgress.percent) + '" aria-valuemin="0" aria-valuemax="100"><span style="width: ' + escapeHtml(worker.stepProgress.percent) + '%"></span></span>'
                        + (worker.stepProgress.label ? '<span>' + escapeHtml(worker.stepProgress.label) + '</span>' : '')
                        + '<span>' + escapeHtml(worker.stepProgress.done) + ' / ' + escapeHtml(worker.stepProgress.total) + '</span></span>'
                    : '';
                const currentMessage = worker.currentMessageClass
                    ? '<span class="fx-stack">'
                        + '<span class="fx-step-line">' + (worker.stepTypeLabel ? stepPill(worker.stepTypeTone, worker.stepTypeToneStyle, worker.stepTypeLabel) : '')
                        + line(worker.stepName || worker.stepCode || labels.workerMessage, 'strong') + '</span>'
                        + progress
                        + (worker.workflowName || worker.workflowCode ? note(worker.workflowName || worker.workflowCode) : '')
                        + (worker.runId ? note(labels.lockRun + ' ' + worker.runId) : '')
                        + (worker.currentTransportMessageId ? note(worker.currentTransportMessageId) : '')
                        + note(worker.currentMessageClass)
                        + '</span>'
                    : line(labels.workerCurrentEmpty, 'sy-mu');

                if (worker.host) {
                    workerMeta.push(worker.host);
                }

                if (worker.pid) {
                    workerMeta.push('PID ' + worker.pid);
                }

                return row([
                    stack(labels.workerName, [line(worker.name, 'strong'), workerMeta.length ? note(workerMeta.join(' / ')) : '']),
                    cell(labels.workerState, badge(stateToneMap[worker.state] || 'neutral', stateLabelMap[worker.state] || worker.state || '-')),
                    cell(labels.workerPending, escapeHtml(worker.pendingCount ?? '-'), 'r'),
                    cell(labels.workerCurrent, currentMessage),
                    stack(labels.workerRuntime, [line(formatDuration(worker.processingDurationMs)), note(formatMemory(worker.memoryBytes))]),
                    stack(labels.workerLastSeen, [line(formatDateTime(worker.lastSeenAt)), note(formatDuration(worker.idleMs))]),
                ]);
            }).join('');
        };

        const renderMessages = function (messages) {
            if (!messagesTarget) {
                return;
            }

            latestMessages = messages;

            if (!messages.length) {
                messagesVisibleCount = LOAD_MORE_PAGE_SIZE;
                messagesTarget.innerHTML = empty(labels.noMessages);
                return;
            }

            const visibleMessages = messages.slice(0, messagesVisibleCount);
            const hiddenMessageCount = messages.length - visibleMessages.length;
            let messageRows = visibleMessages.map(function (message) {
                const inFlight = message.state === 'in_flight';
                const delivery = message.deliveryCount === null || message.deliveryCount === undefined ? '-' : message.deliveryCount;
                const runtime = message.durationMs !== null || message.memoryPeakBytes !== null
                    ? note(formatDuration(message.durationMs) + ' / ' + formatMemory(message.memoryPeakBytes))
                    : '';

                return row([
                    stack(labels.messageRun, [line(message.runId, 'sy-m'), note(message.id)]),
                    cell(labels.messageState, badge(inFlight ? 'running' : 'neutral', inFlight ? labels.inFlightState : labels.queued)),
                    stack(labels.messageWorkflow, [line(message.workflowName || message.workflowCode || '-', 'strong'), note(message.workflowCode || '-')]),
                    cell(labels.messageStep, '<span class="fx-stack">'
                        + '<span class="fx-step-line">' + stepPill(message.stepTypeTone, message.stepTypeToneStyle, message.stepTypeLabel || message.stepType || '-')
                        + line(message.stepName || message.stepCode || '-', 'strong') + '</span>'
                        + note(message.stepCode || '-')
                        + runtime
                        + (message.errorMessage ? line(message.errorMessage, 'fx-error') : '')
                        + '</span>'),
                    cell(labels.messageConsumer, escapeHtml(message.consumerName || '-')),
                    cell(labels.messageDelivery, escapeHtml(delivery), 'r'),
                    stack(labels.messageAge, [line(formatDuration(message.ageMs)), note(formatDateTime(message.enqueuedAt))]),
                ], message.errorMessage ? 'bad' : '');
            }).join('');

            if (hiddenMessageCount > 0) {
                messageRows += loadMore('data-runtime-load-more-messages', labels.loadMoreMessages, hiddenMessageCount);
            }

            messagesTarget.innerHTML = messageRows;
        };

        const renderSnapshot = function (snapshot) {
            renderSummary(snapshot.summary || {});
            renderQueue(snapshot.queue || {}, snapshot.queues || []);
            renderRateLimiters(snapshot.rateLimiters);
            renderWorkers(snapshot.workers || []);
            renderLocks(snapshot.activeLocks || []);
            renderMessages(snapshot.messages || []);

            if (refreshTarget) {
                refreshTarget.textContent = formatTime(snapshot.refreshedAt);
            }

            if (snapshot.ok) {
                setError(null);
                setState('live', labels.stateLive);
            } else {
                setError(snapshot.error || labels.refreshFailed);
                setState('error', labels.stateError);
            }
        };

        // once: a single snapshot while polling is paused, so a page opened paused still shows data.
        const refreshSnapshot = async function (generation, once) {
            if (!snapshotUrl || requestInFlight) {
                return;
            }

            if (!once && (!runtimePollingEnabled || generation !== runtimePollingGeneration)) {
                syncRuntimePollingUi();

                return;
            }

            requestInFlight = true;
            syncRuntimePollingUi();

            try {
                const response = await fetch(snapshotUrl, {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                    },
                    cache: 'no-store',
                });
                const snapshot = await response.json();

                renderSnapshot(snapshot);
            } catch (error) {
                setError(labels.refreshFailed);
                setState('offline', labels.stateOffline);

                if (refreshTarget) {
                    refreshTarget.textContent = labels.refreshFailed;
                }
            } finally {
                requestInFlight = false;
                syncRuntimePollingUi();

                // Polling may have been resumed while this request was running: keep one chain going
                // with the current generation.
                if (runtimePollingEnabled && runtimeRefreshTimer === null) {
                    runtimeRefreshTimer = window.setTimeout(function () {
                        runtimeRefreshTimer = null;
                        refreshSnapshot(runtimePollingGeneration);
                    }, 1000);
                }
            }
        };

        if (locksTarget) {
            locksTarget.addEventListener('click', function (event) {
                if (!event.target.closest('[data-runtime-load-more-locks]')) {
                    return;
                }

                locksVisibleCount += LOAD_MORE_PAGE_SIZE;
                renderLocks(latestLocks);
            });
        }

        if (messagesTarget) {
            messagesTarget.addEventListener('click', function (event) {
                if (!event.target.closest('[data-runtime-load-more-messages]')) {
                    return;
                }

                messagesVisibleCount += LOAD_MORE_PAGE_SIZE;
                renderMessages(latestMessages);
            });
        }

        if (runtimePollingToggle) {
            runtimePollingToggle.addEventListener('click', function () {
                runtimePollingEnabled = !runtimePollingEnabled;
                runtimePollingGeneration += 1;

                try {
                    sessionStorage.setItem(runtimePollingStorageKey, String(runtimePollingEnabled));
                } catch (error) {
                    // Ignore storage failures and keep the in-memory state.
                }

                stopRuntimeRefresh();
                syncRuntimePollingUi();

                if (runtimePollingEnabled) {
                    refreshSnapshot(runtimePollingGeneration);
                }
            });
        }

        syncRuntimePollingUi();
        refreshSnapshot(runtimePollingGeneration, !runtimePollingEnabled);
    });
}());
