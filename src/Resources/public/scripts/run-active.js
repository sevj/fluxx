(function () {
    // Active runs: the suite's live indicator (sy_live, follow mode) asks for each refresh; the poll URL
    // answers the board's HTML.
    document.addEventListener('sy:refresh', function (event) {
        var board = document.querySelector('[data-run-active]');
        var content = document.querySelector('[data-run-active-content]');

        if (!board || !content) {
            return;
        }

        event.detail.wait(fetch(board.dataset.runActivePollUrl, {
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
            content.innerHTML = html;
        }));
    });
}());
