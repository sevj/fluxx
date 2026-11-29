(function () {
    // Run in progress: the suite's live indicator (sy_live, follow mode) asks for each refresh. The page is
    // fetched again and its content and actions replaced; once the run has finished, the indicator goes away
    // as nothing will change anymore.
    var isSelectingContent = function (content) {
        var selection = window.getSelection();

        return Boolean(selection && !selection.isCollapsed && content.contains(selection.anchorNode));
    };

    // The content is rebuilt on each refresh: horizontal scrolling must survive it.
    var replaceContent = function (content, html) {
        var selector = '.sy-table-wrap, .fx-tl-lanes';
        var offsets = Array.from(content.querySelectorAll(selector)).map(function (element) {
            return element.scrollLeft;
        });

        content.innerHTML = html;

        content.querySelectorAll(selector).forEach(function (element, index) {
            element.scrollLeft = offsets[index] || 0;
        });
    };

    var holding = false;

    document.addEventListener('submit', function (event) {
        if (event.target.closest('[data-run-detail-actions]')) {
            holding = true;
        }
    });

    document.addEventListener('sy:refresh', function (event) {
        var controls = document.querySelector('[data-run-detail]');
        var content = document.querySelector('[data-run-detail-content]');
        var actions = document.querySelector('[data-run-detail-actions]');

        if (!controls || !content || !actions) {
            return;
        }

        if (holding) {
            event.preventDefault();

            return;
        }

        event.detail.wait(fetch(window.location.href, {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'text/html'
            },
            cache: 'no-store'
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Poll request failed');
            }

            return response.text();
        }).then(function (html) {
            var page = new DOMParser().parseFromString(html, 'text/html');
            var newContent = page.querySelector('[data-run-detail-content]');
            var newActions = page.querySelector('[data-run-detail-actions]');

            if (!newContent || !newActions) {
                throw new Error('Unexpected refresh response');
            }

            if (!isSelectingContent(content)) {
                replaceContent(content, newContent.innerHTML);
            }

            if (newActions.dataset.runStatus !== actions.dataset.runStatus) {
                actions.innerHTML = newActions.innerHTML;
                actions.dataset.runStatus = newActions.dataset.runStatus;
            }

            if (!page.querySelector('[data-run-detail]')) {
                controls.remove();
            }
        }));
    });
}());
