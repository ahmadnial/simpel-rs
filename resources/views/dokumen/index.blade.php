@extends('layouts.app')

@section('title', 'Dokumen Saya')

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Dokumen Saya</span>
@endsection

@section('content')

<div class="page-header dokumen-page-header" style="display:flex; align-items:center; justify-content:space-between">
    <div>
        <h1 class="page-title">Dokumen Saya</h1>
        <p class="page-subtitle">Cari pengajuan Anda dan dokumen yang sudah ditandatangani di unit Anda.</p>
    </div>
    <a href="{{ route('dokumen.create') }}" class="btn btn-primary">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        Buat Dokumen
    </a>
</div>

<div class="document-index-filters">
    <details class="card document-filter-panel">
        <summary class="document-filter-toggle">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                <path d="M4 6h16M7 12h10m-7 6h4"/>
            </svg>
            <span>Filter dokumen</span>
            <span class="badge badge-indigo" id="document-filter-count" @if($search === '' && blank($status)) hidden @endif>{{ (int) ($search !== '') + (int) filled($status) }} aktif</span>
            <svg class="document-filter-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="m6 9 6 6 6-6"/>
            </svg>
        </summary>
        <form id="document-filters" method="GET" action="{{ route('dokumen.index') }}" class="filter-bar">
            <input type="hidden" name="folder" value="{{ $folder?->id }}">
            <div class="document-index-search">
                <label for="document-search" class="form-label">Judul dokumen</label>
                <input id="document-search" class="form-control" type="search" name="search" value="{{ $search }}" placeholder="Cari judul dokumen">
            </div>
            <div>
                <label for="document-status" class="form-label">Status</label>
                <select id="document-status" name="status" class="form-control">
                    @include('dokumen.partials.index-status-options')
                </select>
            </div>
            <button type="submit" class="btn btn-primary" data-apply-filters>Terapkan</button>
            <a href="{{ route('dokumen.index', ['folder' => $folder?->id]) }}" class="btn btn-secondary" data-reset-filters @style(['display:none' => $search === '' && blank($status)])>Reset</a>
        </form>
    </details>
    <p id="document-filter-feedback" role="status"></p>
</div>

<div id="document-results">
    @include('dokumen.partials.index-results')
</div>

<script>
(() => {
    const form = document.getElementById('document-filters');
    const search = document.getElementById('document-search');
    const status = document.getElementById('document-status');
    const folder = form.elements.folder;
    const results = document.getElementById('document-results');
    const feedback = document.getElementById('document-filter-feedback');
    const filterCount = document.getElementById('document-filter-count');
    const apply = form.querySelector('[data-apply-filters]');
    const reset = form.querySelector('[data-reset-filters]');
    let timer;
    let pending;
    apply.style.display = 'none';

    function filterUrl() {
        const url = new URL(form.action);
        if (search.value.trim()) url.searchParams.set('search', search.value.trim());
        if (status.value) url.searchParams.set('status', status.value);
        if (folder.value) url.searchParams.set('folder', folder.value);
        return url;
    }

    function appendDocuments(fragment) {
        const content = results.querySelector('[data-folder-content]');
        const more = results.querySelector('[data-folder-more]');
        for (const list of fragment.querySelectorAll('[data-document-status]')) {
            const existing = Array.from(content.querySelectorAll('[data-document-status]'))
                .find(item => item.dataset.documentStatus === list.dataset.documentStatus);
            if (existing) existing.append(...list.children);
            else content.append(list.previousElementSibling, list);
        }
        const next = fragment.querySelector('[data-folder-more]');
        more.replaceChildren(...(next?.children ?? []));
    }

    async function load(url, { replace = false, restore = false, append = false, focusFolder = false, folderTile = null } = {}) {
        clearTimeout(timer);
        pending?.abort();
        const request = new AbortController();
        pending = request;
        folderTile?.setAttribute('aria-busy', 'true');
        results.setAttribute('aria-busy', 'true');
        feedback.textContent = 'Memuat dokumen...';
        reset.style.display = search.value.trim() || status.value ? '' : 'none';

        try {
            const response = await fetch(url, {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                signal: request.signal
            });
            if (!response.ok || response.redirected) throw new Error('Filter request failed');
            const fragment = document.createElement('template');
            fragment.innerHTML = await response.text();
            if (request.signal.aborted) return;
            const options = fragment.content.querySelector('[data-status-options]');
            if (!options) throw new Error('Filter response incomplete');
            if (append) {
                appendDocuments(fragment.content);
                feedback.textContent = 'Daftar dokumen diperbarui.';
                return;
            }
            status.replaceChildren(options.content);
            options.remove();
            results.replaceChildren(fragment.content);
            folder.value = url.searchParams.get('folder') || '';
            const activeFilters = Number(url.searchParams.has('search')) + Number(url.searchParams.has('status'));
            filterCount.textContent = `${activeFilters} aktif`;
            filterCount.hidden = activeFilters === 0;
            if (focusFolder) (results.querySelector('[data-folder-heading]') ?? results.querySelector('[data-folder-nav]'))?.focus();
            reset.style.display = search.value.trim() || status.value ? '' : 'none';
            if (!restore && url.href !== location.href) {
                if (replace) history.replaceState(null, '', url);
                else history.pushState(null, '', url);
            }
            feedback.textContent = '';
            apply.style.display = 'none';
        } catch (error) {
            if (!request.signal.aborted) {
                feedback.textContent = append
                    ? 'Dokumen berikutnya gagal dimuat. Coba lagi.'
                    : 'Daftar gagal diperbarui. Pilih Terapkan untuk mencoba lagi.';
                if (!append) apply.style.display = '';
            }
        } finally {
            folderTile?.removeAttribute('aria-busy');
            if (pending === request) {
                pending = null;
                results.removeAttribute('aria-busy');
            }
        }
    }

    search.addEventListener('input', () => {
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(() => load(filterUrl(), {replace: true}), 350);
    });
    status.addEventListener('change', () => load(filterUrl()));
    form.addEventListener('submit', event => {
        event.preventDefault();
        load(filterUrl());
    });
    reset.addEventListener('click', event => {
        event.preventDefault();
        search.value = '';
        status.value = '';
        load(filterUrl());
        search.focus();
    });
    results.addEventListener('click', event => {
        const link = event.target.closest('[data-folder-nav], [data-folder-more] a[href]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const append = link.closest('[data-folder-more]') !== null;
        if ((append && pending) || link.getAttribute('aria-busy') === 'true') return;
        const folderTile = link.matches('.document-index-folder') ? link : null;
        load(new URL(link.href), {append, focusFolder: !append, folderTile});
    });
    window.addEventListener('popstate', () => {
        const url = new URL(location.href);
        search.value = url.searchParams.get('search') || '';
        status.value = url.searchParams.get('status') || '';
        load(url, {restore: true});
    });
})();
</script>
@endsection
