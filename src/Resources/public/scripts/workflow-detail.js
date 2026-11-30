(function () {
    document.addEventListener('DOMContentLoaded', function () {
        const workflowTabStorageKey = 'fluxx-workflow-detail-tab';
        const tabs = document.querySelector('[data-fx-tabs]');

        if (!tabs) {
            return;
        }

        const buttons = Array.from(tabs.querySelectorAll('[data-tab-button]'));
        const panels = Array.from(document.querySelectorAll('[data-tab-panel]'));
        const panelTargets = {};
        const availableTabs = buttons.map(function (button) {
            return button.dataset.tabButton;
        });
        const pageStorageKey = workflowTabStorageKey + ':' + window.location.pathname;
        const tabBaseUrl = tabs.dataset.tabBaseUrl || '';
        const loadingLabel = tabs.dataset.tabLoadingLabel || 'Loading';
        const errorLabel = tabs.dataset.tabErrorLabel || 'Unable to load this tab.';
        const tabState = {};
        let activeTabName = null;
        const executionPollingControls = document.querySelector('[data-executions-polling]');

        // The live indicator (sy_live) only shows, and only refreshes, on the executions tab.
        const syncExecutionPollingUi = function () {
            if (executionPollingControls) {
                executionPollingControls.hidden = activeTabName !== 'executions';
            }
        };

        panels.forEach(function (panel) {
            const tabName = panel.dataset.tabPanel;

            if (!tabName) {
                return;
            }

            const target = panel.querySelector('[data-tab-content="' + tabName + '"]');

            if (target) {
                panelTargets[tabName] = target;
            }
        });

        const renderTabState = function (tabName, html) {
            const target = panelTargets[tabName];

            if (!target) {
                return;
            }

            target.innerHTML = html;
        };

        const tabUrl = function (tabName, url) {
            if (url) {
                return url;
            }

            if (!tabBaseUrl) {
                return '';
            }

            return tabBaseUrl.replace('__tab__', tabName);
        };

        const loadTab = async function (tabName, options) {
            const config = options || {};
            const state = tabState[tabName] || {
                loaded: false,
                loading: false,
                currentUrl: tabUrl(tabName),
            };
            const target = panelTargets[tabName];

            if (!target) {
                return;
            }

            if (state.loading) {
                return;
            }

            if (!config.force && state.loaded) {
                return;
            }

            state.loading = true;
            state.currentUrl = tabUrl(tabName, config.url || state.currentUrl);
            tabState[tabName] = state;

            syncExecutionPollingUi();

            if (!state.loaded) {
                renderTabState(tabName, '<div class="sy-empty">' + loadingLabel + '</div>');
            }

            try {
                const response = await fetch(state.currentUrl, {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'text/html',
                    },
                    cache: 'no-store',
                });

                if (!response.ok) {
                    throw new Error('Tab request failed');
                }

                renderTabState(tabName, await response.text());
                state.loaded = true;
            } catch (error) {
                // A live refresh that fails keeps the rows shown: the indicator says it failed.
                if (config.live) {
                    throw error;
                }

                if (!state.loaded || config.force) {
                    renderTabState(tabName, '<div class="sy-empty">' + errorLabel + '</div>');
                }
            } finally {
                state.loading = false;

                syncExecutionPollingUi();
            }
        };

        const activateTab = async function (tabName, options) {
            if (!availableTabs.includes(tabName)) {
                return;
            }

            activeTabName = tabName;

            buttons.forEach(function (button) {
                const isActive = button.dataset.tabButton === tabName;

                button.classList.toggle('is-active', isActive);
                button.setAttribute('aria-selected', String(isActive));
            });

            panels.forEach(function (panel) {
                panel.hidden = panel.dataset.tabPanel !== tabName;
            });

            syncExecutionPollingUi();

            try {
                sessionStorage.setItem(pageStorageKey, tabName);
            } catch (error) {
                // Ignore storage failures and keep the in-memory tab state.
            }

            await loadTab(tabName, options);
        };

        let initialTab = availableTabs[0] || 'steps';
        const requestedInitialTab = tabs.dataset.tabInitial || '';

        if (requestedInitialTab && availableTabs.includes(requestedInitialTab)) {
            initialTab = requestedInitialTab;
        }

        try {
            const storedTab = sessionStorage.getItem(pageStorageKey);

            if (!requestedInitialTab && storedTab && availableTabs.includes(storedTab)) {
                initialTab = storedTab;
            }
        } catch (error) {
            // Ignore storage failures and keep the default tab.
        }

        activateTab(initialTab);

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                activateTab(button.dataset.tabButton);
            });
        });

        document.addEventListener('sy:refresh', function (event) {
            if (activeTabName !== 'executions') {
                event.preventDefault();

                return;
            }

            event.detail.wait(loadTab('executions', { force: true, live: true }));
        });

        panels.forEach(function (panel) {
            panel.addEventListener('click', function (event) {
                const link = event.target.closest('a[data-tab-nav]');

                if (!link || link.getAttribute('aria-disabled') === 'true') {
                    return;
                }

                event.preventDefault();
                activateTab(link.dataset.tabNav || panel.dataset.tabPanel, {
                    force: true,
                    url: link.href,
                });
            });

            panel.addEventListener('submit', function (event) {
                const form = event.target.closest('form[data-tab-form]');

                if (!form) {
                    return;
                }

                event.preventDefault();

                const url = new URL(form.action || window.location.href, window.location.origin);
                const formData = new FormData(form);

                url.search = '';

                formData.forEach(function (value, key) {
                    if (typeof value !== 'string' || value === '') {
                        return;
                    }

                    url.searchParams.set(key, value);
                });

                activateTab(form.dataset.tabForm || panel.dataset.tabPanel, {
                    force: true,
                    url: url.pathname + url.search,
                });
            });
        });

        syncExecutionPollingUi();
    });
}());
