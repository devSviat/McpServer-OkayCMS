(function () {
    'use strict';

    function textOf(button) {
        var source = document.querySelector(button.getAttribute('data-target'));
        if (!source) {
            return null;
        }
        var text = source.value !== undefined ? source.value : source.textContent;
        var format = button.getAttribute('data-mcp-format');

        return format ? format.replace('%s', function () { return text; }) : text;
    }

    function confirmCopied(button) {
        var label = button.getAttribute('data-copied');
        if (!label) {
            return;
        }
        // Початковий підпис зберігається один раз: повторне натискання за 2 с інакше запам'ятало б «Скопійовано».
        if (!button.hasAttribute('data-mcp-label')) {
            button.setAttribute('data-mcp-label', button.textContent);
        }
        button.textContent = label;
        clearTimeout(button.mcpCopiedTimer);
        button.mcpCopiedTimer = setTimeout(function () {
            button.textContent = button.getAttribute('data-mcp-label');
        }, 2000);
    }

    document.addEventListener('click', function (event) {
        var copy = event.target.closest('.fn_mcp_copy');
        if (copy) {
            var text = textOf(copy);
            if (text !== null && navigator.clipboard) {
                navigator.clipboard.writeText(text).then(function () { confirmCopied(copy); });
            }
            return;
        }

        // Сам розділ розгортає обробник ядра на .fn_toggle_card; тут лише стан для читачів екрана.
        var toggle = event.target.closest('.mcp_toggle_head');
        if (toggle) {
            toggle.setAttribute('aria-expanded', toggle.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
            return;
        }

        var confirmed = event.target.closest('[data-mcp-confirm]');
        if (confirmed && !window.confirm(confirmed.getAttribute('data-mcp-confirm'))) {
            event.preventDefault();
        }
    });

    document.addEventListener('change', function (event) {
        var expiry = event.target.closest('.fn_mcp_expiry');
        if (!expiry) {
            return;
        }
        var warning = document.querySelector('.fn_mcp_never_warning');
        if (warning) {
            warning.hidden = expiry.value !== 'never';
        }
    });
}());
