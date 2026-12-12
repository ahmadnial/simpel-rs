import $ from 'jquery';
import registerSelect2 from 'select2';
import 'select2/dist/css/select2.css';
import '../css/live-select.css';

export function initLiveFilters(page, fragmentHeader, { fragment = 'results', pageParam, onApplied } = {}) {
    if (!page) return;
    registerSelect2(window, $);

    const form = page.querySelector('[data-live-filters]');
    const feedback = page.querySelector('[data-live-feedback]');
    const reset = page.querySelector('[data-live-reset]');
    const tab = form.elements.namedItem('tab');
    const year = form.elements.namedItem('tahun');
    const controls = Array.from(form.elements);
    const scopedKeys = pageParam ? [...controls.filter(control => control.name).map(control => control.name), pageParam] : null;
    const selects = $(controls.filter(control => control.tagName === 'SELECT')).each(function () {
        $(this).select2({
            width: this.dataset.liveWidth ?? '100%',
            placeholder: this.dataset.placeholder,
            allowClear: !this.hasAttribute('data-live-default'),
            minimumResultsForSearch: this.hasAttribute('data-live-no-search') ? Infinity : 0,
            selectionCssClass: 'live-filter-select',
            dropdownCssClass: 'live-filter-select-dropdown',
            language: { noResults: () => 'Tidak ada pilihan yang cocok' },
        });
    });

    let results = page.querySelector('[data-live-results]');
    let pending;
    let timer;
    let appliedFilters = filterUrl().search;
    let appliedSearch = filterUrl().searchParams.get('search');
    let appliedLocation = scopeState(new URL(window.location.href));

    function filterUrl() {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) {
            if (value.trim() && value !== form.elements.namedItem(key)?.dataset?.liveDefault) {
                url.searchParams.set(key, value.trim());
            }
        }
        return url;
    }

    function scopeState(url) {
        return scopedKeys ? JSON.stringify(scopedKeys.map(key => url.searchParams.get(key))) : url.search;
    }

    function mergeScope(url) {
        if (!scopedKeys) return url;
        const merged = new URL(window.location.href);
        for (const key of scopedKeys) {
            const value = url.searchParams.get(key);
            if (value === null) merged.searchParams.delete(key);
            else merged.searchParams.set(key, value);
        }
        return merged;
    }

    function syncFilters(url, replacement) {
        if (tab) tab.value = results.dataset.activeTab;
        for (const control of form.elements) {
            if (control.type === 'search' && control.name) {
                control.value = url.searchParams.get(control.name) ?? '';
            }
        }
        if (year) year.value = url.searchParams.get('tahun') ?? '';
        selects.each(function () {
            const isUnit = this.name === 'unit_id' || this.hasAttribute('data-live-unit');
            const value = isUnit ? results.dataset.unitId : url.searchParams.get(this.name);
            $(this).val(value || this.dataset.liveDefault || '').trigger('change.select2');
        });
        reset.href = tab ? new URL('?tab=' + tab.value, form.action) : mergeScope(new URL(form.action));
        reset.hidden = replacement.dataset.hasFilters !== 'true';
        const total = page.querySelector('[data-live-total]');
        if (total && replacement.dataset.total !== undefined) total.textContent = replacement.dataset.total;
    }

    async function load(url, { remember = true, focus = '', region } = {}) {
        clearTimeout(timer);
        pending?.controller.abort();
        pending?.target.removeAttribute('aria-busy');
        if (url.searchParams.get('search') !== appliedSearch) region = undefined;
        const selector = region ? `[data-live-region="${CSS.escape(region)}"]` : '[data-live-results]';
        const target = region ? results.querySelector(selector) : results;
        if (!target) return;

        const controller = new AbortController();
        pending = { controller, target };
        target.setAttribute('aria-busy', 'true');
        feedback.textContent = 'Memuat hasil…';

        try {
            const response = await fetch(mergeScope(url), {
                headers: { [fragmentHeader]: region ?? fragment },
                signal: controller.signal,
            });
            if (response.redirected || !response.ok) throw new Error('Live filter request failed');

            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const replacement = template.content.querySelector(selector);
            if (controller.signal.aborted) return;
            if (!replacement) throw new Error('Live filter results missing');

            const focusedSearch = !region && target.contains(document.activeElement)
                && document.activeElement.type === 'search' && document.activeElement.form === form
                ? document.activeElement.name : null;
            target.replaceWith(replacement);
            if (!region) results = replacement;
            syncFilters(url, replacement);
            onApplied?.(form);
            const appliedUrl = filterUrl();
            appliedFilters = appliedUrl.search;
            appliedSearch = appliedUrl.searchParams.get('search');
            if (focusedSearch) form.elements.namedItem(focusedSearch)?.focus({ preventScroll: true });
            const destination = mergeScope(url);
            appliedLocation = scopeState(destination);
            if (remember && destination.href !== window.location.href) window.history.pushState(null, '', destination);
            if (focus === 'tab') results.querySelector('[aria-current="page"]')?.focus({ preventScroll: true });
            if (focus === 'pagination') replacement.focus();
            feedback.textContent = '';
        } catch {
            if (!controller.signal.aborted) feedback.textContent = 'Hasil belum dapat dimuat. Silakan coba lagi.';
        } finally {
            if (pending?.controller === controller) {
                target.removeAttribute('aria-busy');
                pending = null;
            }
        }
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        loadSearch(document.activeElement);
    });
    selects.on('change.liveFilters', () => load(filterUrl()));

    function loadSearch(control) {
        const region = control?.dataset.liveRegionTrigger;
        const url = filterUrl();
        if (region && url.searchParams.get('search') === appliedSearch) {
            const current = new URL(window.location.href);
            for (const [key, value] of current.searchParams) {
                if ((key === 'page' || key.endsWith('_page')) && key !== control.dataset.livePageParam) {
                    url.searchParams.set(key, value);
                }
            }
        }
        load(url, { region });
    }

    function scheduleSearch(event) {
        if (event.isComposing || event.target.type !== 'search' || event.target.form !== form) return;
        clearTimeout(timer);
        pending?.controller.abort();
        timer = setTimeout(() => loadSearch(event.target), 250);
    }
    page.addEventListener('input', scheduleSearch);
    page.addEventListener('compositionend', scheduleSearch);

    page.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('[data-live-reset], [data-live-tab], [data-live-pagination] a');
        if (!link) return;

        event.preventDefault();
        const destination = new URL(link.href);
        if (link === reset) {
            load(destination);
        } else if (link.hasAttribute('data-live-tab')) {
            const url = filterUrl();
            url.searchParams.set('tab', destination.searchParams.get('tab'));
            load(url, { focus: 'tab' });
        } else {
            const url = filterUrl();
            const filtersMatch = url.search === appliedFilters;
            const region = filtersMatch ? link.closest('[data-live-pagination]').dataset.liveRegionTrigger : undefined;
            load(filtersMatch ? destination : url, { focus: 'pagination', region });
        }
    });

    window.addEventListener('popstate', () => {
        const url = new URL(window.location.href);
        if (!scopedKeys || pending || appliedLocation !== scopeState(url)) {
            load(url, { remember: false });
        }
    });
}
