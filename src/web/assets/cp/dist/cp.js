/* Asset Monitor: list selection and the bulk bar, confirmations, filters that apply on change, and
   scan progress. Plain JavaScript on top of Craft's control panel; every action also works as an
   ordinary form submission. */
(function () {
    'use strict';

    const t = (message, params) => (window.Craft && Craft.t ? Craft.t('asset-monitor', message, params) : message);

    /* Selection: [data-am-select-all] ticks every [data-am-item] in its form; the bulk bar shows the
       count and its buttons work only while something is selected. */
    function initSelection(root) {
        root.querySelectorAll('form[data-am-list]').forEach((form) => {
            const all = form.querySelector('[data-am-select-all]');
            const items = () => Array.from(form.querySelectorAll('[data-am-item]'));
            const bar = form.querySelector('.am-bulk');
            const count = form.querySelector('[data-am-count]');
            const update = () => {
                const selected = items().filter((box) => box.checked).length;

                if (count) {
                    count.textContent = t('{count, number} selected', { count: selected });
                }

                if (bar) {
                    bar.classList.toggle('is-pinned', selected > 0);
                    bar.querySelectorAll('[data-am-needs-selection]').forEach((button) => {
                        button.disabled = selected === 0;
                        button.setAttribute('aria-disabled', selected === 0 ? 'true' : 'false');
                    });
                }

                if (all) {
                    all.checked = selected > 0 && selected === items().length;
                    all.indeterminate = selected > 0 && selected < items().length;
                }
            };

            if (all) {
                all.addEventListener('change', () => {
                    items().forEach((box) => { box.checked = all.checked; });
                    update();
                });
            }

            form.addEventListener('change', (event) => {
                if (event.target.matches('[data-am-item]')) {
                    update();
                }
            });

            update();
        });
    }

    /* Confirmations: a submit button or form with data-am-confirm asks first. Dangerous actions are
       also confirmed on the server (dry runs, tokens); this only prevents slips. */
    function initConfirm(root) {
        root.addEventListener('click', (event) => {
            const button = event.target.closest('[data-am-confirm]');

            if (button && !window.confirm(button.getAttribute('data-am-confirm'))) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);

        // One submission per click: buttons are disabled once a form is on its way.
        root.addEventListener('submit', (event) => {
            const form = event.target;

            if (form.dataset.amSubmitting) {
                event.preventDefault();

                return;
            }

            form.dataset.amSubmitting = '1';
            window.setTimeout(() => { delete form.dataset.amSubmitting; }, 8000);
        });
    }

    /* Filters apply as soon as one changes (a Filter button is there for keyboard and no-JS use). */
    function initFilters(root) {
        root.querySelectorAll('form[data-am-filters]').forEach((form) => {
            form.addEventListener('change', (event) => {
                if (event.target.matches('select, input[type="date"], input[type="checkbox"]')) {
                    form.querySelectorAll('[name="page"]').forEach((input) => input.remove());
                    form.requestSubmit ? form.requestSubmit() : form.submit();
                }
            });
        });
    }

    /* Scan progress: polls while a scan runs and reloads once it finishes. */
    function initProgress(root) {
        const panel = root.querySelector('[data-am-progress-url]');

        if (!panel) {
            return;
        }

        const bar = panel.querySelector('[data-am-progress-bar]');
        const text = panel.querySelector('[data-am-progress-text]');
        const url = panel.getAttribute('data-am-progress-url');
        let failures = 0;

        const poll = () => {
            fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then((response) => response.ok ? response.json() : Promise.reject(response.status))
                .then((data) => {
                    failures = 0;

                    if (!data.scan || !data.active) {
                        window.location.reload();

                        return;
                    }

                    const percent = Math.round((data.scan.phaseProgress || 0) * 100);

                    if (bar) {
                        bar.style.width = percent + '%';
                        bar.parentElement.setAttribute('aria-valuenow', String(percent));
                    }

                    if (text) {
                        text.textContent = t('{type}: {phase} ({percent}%)', { type: data.scan.typeLabel, phase: data.scan.phaseLabel || data.scan.statusLabel, percent });
                    }

                    window.setTimeout(poll, 3000);
                })
                .catch(() => {
                    failures++;

                    if (failures < 5) {
                        window.setTimeout(poll, 6000);
                    } else if (text) {
                        text.textContent = t('Couldn’t load progress. Reload the page to try again.');
                    }
                });
        };

        window.setTimeout(poll, 2000);
    }

    /* Rule forms: show only the fields the chosen rule type needs. */
    function initRuleForm(root) {
        const form = root.querySelector('[data-am-rule-form]');

        if (!form) {
            return;
        }

        const type = form.querySelector('[name="type"]');
        const sync = () => {
            form.querySelectorAll('[data-am-for]').forEach((field) => {
                const show = field.getAttribute('data-am-for').split(' ').includes(type.value);
                field.hidden = !show;
                field.querySelectorAll('input, select').forEach((input) => { input.disabled = !show; });
            });
        };

        type.addEventListener('change', sync);
        sync();
    }

    function init(root) {
        initSelection(root);
        initFilters(root);
        initProgress(root);
        initRuleForm(root);
    }

    initConfirm(document);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => init(document));
    } else {
        init(document);
    }
})();
