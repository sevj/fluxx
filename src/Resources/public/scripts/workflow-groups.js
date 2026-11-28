// Workflows list: category groups fold and unfold; the page filter of the Switchyard shell unfolds
// every group while it holds text, and Enter searches every page on the server (?q=).
(function () {
    function items(group) {
        const found = [];
        let next = group.nextElementSibling;

        while (next && !next.hasAttribute('data-workflow-group')) {
            if (next.hasAttribute('data-workflow-item')) {
                found.push(next);
            }

            next = next.nextElementSibling;
        }

        return found;
    }

    function setOpen(group, open) {
        group.setAttribute('aria-expanded', open ? 'true' : 'false');
        items(group).forEach(function (item) {
            item.hidden = !open;
        });
    }

    function init() {
        const list = document.querySelector('[data-workflow-list]');

        if (!list) {
            return;
        }

        const groups = Array.from(list.querySelectorAll('[data-workflow-group]'));

        groups.forEach(function (group) {
            group.addEventListener('click', function () {
                setOpen(group, group.getAttribute('aria-expanded') !== 'true');
            });
            group.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    setOpen(group, group.getAttribute('aria-expanded') !== 'true');
                }
            });
        });

        const search = document.querySelector('[data-search]');

        if (!search) {
            return;
        }

        search.value = list.dataset.searchQuery || '';
        search.addEventListener('input', function () {
            if (search.value.trim() !== '') {
                groups.forEach(function (group) {
                    setOpen(group, true);
                });
            }
        });
        search.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') {
                return;
            }

            event.preventDefault();
            const query = search.value.trim();
            window.location.href = list.dataset.searchUrl + (query === '' ? '' : '?q=' + encodeURIComponent(query));
        });
    }

    document.addEventListener('DOMContentLoaded', init);
}());
