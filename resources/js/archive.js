import { initLiveFilters } from './live-filters';
import '../css/archive.css';

const archive = document.querySelector('[data-archive]');

function updateFilterSummary(form) {
    const labels = [];
    for (const field of form.elements) {
        if (!field.name || field.type === 'hidden' || !field.value.trim()) continue;
        labels.push(field.selectedOptions?.[0]?.textContent ?? field.value.trim());
    }
    const count = archive.querySelector('[data-archive-count]');
    count.hidden = !labels.length;
    count.textContent = labels.length + ' aktif';
    const preview = archive.querySelector('[data-archive-preview]');
    preview.textContent = labels.join(' \u00b7 ') || 'Cari dokumen, unit, jenis atau tahun';
    preview.title = preview.textContent;
}

if (archive) {
    initLiveFilters(archive, 'X-Archive-Fragment', { onApplied: updateFilterSummary });
    updateFilterSummary(archive.querySelector('[data-live-filters]'));
}
