const dashboard = document.querySelector('[data-dashboard]');

if (dashboard) {
    const fragments = {
        content: ['[data-dashboard-content]', '[data-dashboard-feedback]'],
        'signing-documents': ['[data-dashboard-documents]', '[data-dashboard-document-feedback]'],
    };
    let pending;

    async function loadDashboard(url, fragment, { updateHistory = false, focus = false } = {}) {
        const [selector, feedbackSelector] = fragments[fragment];
        const target = dashboard.querySelector(selector);
        const feedback = dashboard.querySelector(feedbackSelector);
        if (!target || !feedback) return;

        pending?.controller.abort();
        pending?.target.removeAttribute('aria-busy');
        const controller = new AbortController();
        pending = { controller, target };
        target.setAttribute('aria-busy', 'true');
        feedback.hidden = true;

        try {
            const response = await fetch(url, {
                headers: { 'X-Dashboard-Fragment': fragment },
                signal: controller.signal,
            });
            if (response.redirected || !response.ok) throw new Error('Dashboard request failed');

            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const replacement = template.content.querySelector(selector);
            if (!replacement) throw new Error('Dashboard fragment missing');
            if (controller.signal.aborted) return;

            target.replaceWith(replacement);

            if (fragment === 'signing-documents') {
                dashboard.querySelectorAll('[data-dashboard-unit]').forEach(row => {
                    const selected = row.dataset.dashboardUnit === replacement.dataset.unitId;
                    row.classList.toggle('is-selected', selected);
                    const unitLink = row.querySelector('[data-dashboard-unit-link]');
                    if (selected) unitLink.setAttribute('aria-current', 'true');
                    else unitLink.removeAttribute('aria-current');
                });
            }

            if (updateHistory && url.href !== window.location.href) {
                window.history.pushState(null, '', url);
            }

            if (focus && fragment === 'signing-documents') {
                replacement.querySelector('h3')?.focus({ preventScroll: true });
                replacement.scrollIntoView({ block: 'start' });
            } else if (focus) {
                replacement.querySelector('[data-dashboard-refresh]')?.focus({ preventScroll: true });
                feedback.textContent = 'Data dashboard diperbarui.';
                feedback.hidden = false;
            }
        } catch (error) {
            if (controller.signal.aborted) return;
            feedback.textContent = 'Data belum dapat dimuat. Silakan coba lagi.';
            feedback.hidden = false;
        } finally {
            if (pending?.controller === controller) {
                target.removeAttribute('aria-busy');
                pending = null;
            }
        }
    }

    dashboard.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[data-dashboard-refresh], a[data-dashboard-filter], [data-dashboard-pagination] a');
        if (!link) return;

        event.preventDefault();
        if (link.hasAttribute('data-dashboard-refresh')) {
            loadDashboard(new URL(window.location.href), 'content', { focus: true });
        } else {
            loadDashboard(new URL(link.href), 'signing-documents', { updateHistory: true, focus: true });
        }
    });

    window.addEventListener('popstate', () => {
        if (dashboard.querySelector('[data-dashboard-documents]')) {
            loadDashboard(new URL(window.location.href), 'signing-documents');
        }
    });
}
