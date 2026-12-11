/* Modo FAQ - optional progressive enhancement. The FAQ works without JavaScript. */
(function () {
    'use strict';

    function enhance(root) {
        var items = root.querySelectorAll('details.modo-faq__item');
        if (!items.length) {
            return;
        }

        var accordion = root.getAttribute('data-modo-faq-accordion') === 'true';

        function sync(details) {
            var summary = details.querySelector('summary');
            if (summary) {
                summary.setAttribute('aria-expanded', details.open ? 'true' : 'false');
            }
        }

        Array.prototype.forEach.call(items, function (details) {
            sync(details);

            details.addEventListener('toggle', function () {
                sync(details);

                if (accordion && details.open) {
                    Array.prototype.forEach.call(items, function (other) {
                        if (other !== details && other.open) {
                            other.open = false;
                        }
                    });
                }
            });
        });
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-modo-faq]'), enhance);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
