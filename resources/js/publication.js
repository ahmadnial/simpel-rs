import { initLiveFilters } from './live-filters';
import '../css/publication.css';

const page = document.querySelector('[data-publication]');
if (page) {
    initLiveFilters(page, 'X-Publication-Fragment');

    const dialog = page.querySelector('[data-publication-dialog]');
    const form = dialog.querySelector('form');
    const withdraw = page.querySelector('[data-withdraw-dialog]');
    const destinations = dialog.querySelector('[data-publication-destinations]');
    const unitList = destinations.querySelector('[data-unit-list]');
    const unitSearch = destinations.querySelector('[data-unit-search]');
    const warning = dialog.querySelector('[data-access-warning]');
    const confirmInternal = form.elements.namedItem('confirm_internal');
    const scope = form.elements.namedItem('visibility_scope');
    let confidential = false;

    function renderScope() {
        const showWarning = confidential && scope.value === 'internal';
        warning.hidden = !showWarning;
        confirmInternal.required = showWarning;
        confirmInternal.disabled = !showWarning;
        confirmInternal.checked = false;
        destinations.hidden = scope.value !== 'unit';
        destinations.disabled = destinations.hidden;
    }

    function renderUnits() {
        const keyword = unitSearch.value.trim().toLocaleLowerCase('id');
        let visible = 0;
        let selected = 0;

        unitList.querySelectorAll('[data-unit-option]').forEach(option => {
            option.hidden = !option.textContent.toLocaleLowerCase('id').includes(keyword);
            if (!option.hidden) visible++;
            if (option.querySelector('input').checked) selected++;
        });

        destinations.querySelector('[data-unit-empty]').hidden = visible > 0;
        destinations.querySelector('[data-unit-count]').textContent = `${selected} unit dipilih`;
    }

    function restoreUnits(savedUnits) {
        unitList.querySelectorAll('[data-previous-unit]').forEach(option => option.remove());
        const options = new Map(Array.from(unitList.querySelectorAll('input'), input => [input.value, input]));

        for (const unit of savedUnits) {
            const option = options.get(String(unit.id));
            if (option) {
                option.checked = true;
                continue;
            }

            const label = document.createElement('label');
            label.className = 'publication-unit';
            label.setAttribute('data-unit-option', '');
            label.setAttribute('data-previous-unit', '');
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.name = 'unit_ids[]';
            input.value = unit.id;
            input.checked = true;
            const name = document.createElement('span');
            name.textContent = unit.name ?? 'Unit tujuan sebelumnya';
            const details = document.createElement('small');
            details.textContent = unit.code ? `${unit.code} · Nonaktif` : 'Nonaktif';
            label.append(input, name, details);
            unitList.append(label);
        }
        renderUnits();
    }

    function setDocument(dialog, data) {
        dialog.querySelector('form').action = data.action;
        dialog.querySelector('[data-dialog-document]').textContent = data.title;
        const number = dialog.querySelector('[data-dialog-number]');
        number.textContent = data.number ?? '';
        number.hidden = !data.number;
    }

    form.addEventListener('change', event => {
        if (event.target.name === 'visibility_scope') renderScope();
        if (event.target.name === 'unit_ids[]') renderUnits();
    });
    unitSearch.addEventListener('input', renderUnits);

    page.addEventListener('click', event => {
        const close = event.target.closest('[data-dialog-close]');
        const publish = event.target.closest('[data-publication-open]');
        const pull = event.target.closest('[data-publication-withdraw]');

        if (close) {
            close.closest('dialog').close();
        } else if (publish) {
            const data = publish.dataset;
            const republish = publish.hasAttribute('data-republish');
            confidential = data.confidential === 'true';
            form.reset();
            setDocument(dialog, data);
            dialog.querySelector('[data-dialog-heading]').textContent = republish ? 'Publikasikan Ulang' : 'Publikasikan Naskah Dinas';
            dialog.querySelector('[data-dialog-submit]').textContent = republish ? 'Publikasikan Ulang' : 'Konfirmasi & Publikasikan';
            dialog.querySelector('[data-dialog-meta]').textContent = [
                data.unit ? 'Unit pengusul: ' + data.unit : '',
                confidential ? 'Dokumen rahasia' : '',
            ].filter(Boolean).join(' · ');
            const reason = dialog.querySelector('[data-dialog-reason]');
            reason.hidden = !data.reason;
            reason.textContent = data.reason ? 'Alasan penarikan: ' + data.reason : '';

            scope.value = republish && data.scope ? data.scope : confidential ? 'terbatas' : 'internal';
            restoreUnits(data.destinations ? JSON.parse(data.destinations) : []);
            renderScope();
            dialog.showModal();
            dialog.querySelector('.publication-dialog-body').scrollTop = 0;
            unitList.scrollTop = 0;
        } else if (pull) {
            const withdrawForm = withdraw.querySelector('form');
            withdrawForm.reset();
            setDocument(withdraw, pull.dataset);
            withdraw.showModal();
            withdraw.querySelector('.publication-dialog-body').scrollTop = 0;
        }
    });
}
