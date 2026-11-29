(function () {
    // Run list: the suite's live indicator (sy_live) asks for each refresh; the poll URL answers the list's
    // HTML. Once the user acts on a row (a menu, a form), the list is left as it is so the action is not lost.
    var holding = false;

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-run-catalog-content] [data-run-catalog-action]')) {
            holding = true;
        }
    });

    document.addEventListener('submit', function (event) {
        if (event.target.closest('[data-run-catalog-content]')) {
            holding = true;
        }
    });

    document.addEventListener('sy:refresh', function (event) {
        var catalog = document.querySelector('[data-run-catalog]');
        var content = document.querySelector('[data-run-catalog-content]');

        if (!catalog || !content) {
            return;
        }

        if (holding) {
            event.preventDefault();

            return;
        }

        event.detail.wait(fetch(catalog.dataset.runCatalogPollUrl, {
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
            if (!holding) {
                content.innerHTML = html;
            }
        }));
    });
}());
