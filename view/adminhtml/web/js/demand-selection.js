define([], function () {
    'use strict';

    return function (config, form) {
        var preview = form.querySelector('[data-demand-preview]'),
            selectAll = form.querySelector('[data-demand-select-all]'),
            requests = form.querySelector('[data-demand-requests]'),
            items = Array.from(form.querySelectorAll('[data-demand-item]'));

        if (!preview) {
            return;
        }

        function updateSelection()
        {
            var selected = items.filter(function (item) {
                return item.checked;
            });

            requests.value = ['sku,website,qty,store,group'].concat(selected.map(function (item) {
                return item.value;
            })).join('\n');
            preview.disabled = selected.length === 0;
            if (selectAll) {
                selectAll.checked = selected.length === items.length;
                selectAll.indeterminate = selected.length > 0 && selected.length < items.length;
            }
        }

        form.addEventListener('change', function (event) {
            if (selectAll && event.target === selectAll) {
                items.forEach(function (item) {
                    item.checked = selectAll.checked;
                });
            }
            updateSelection();
        });
        form.addEventListener('submit', function (event) {
            updateSelection();
            if (preview.disabled) {
                event.preventDefault();
            }
        });
        updateSelection();
    };
});
