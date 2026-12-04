<dialog class="publication-dialog" data-publication-dialog aria-labelledby="publication-dialog-title">
    <form method="POST">
        @csrf
        <header class="publication-dialog-header">
            <h2 id="publication-dialog-title" data-dialog-heading>Publikasikan Naskah Dinas</h2>
            <button type="button" class="btn btn-icon publication-dialog-close" data-dialog-close aria-label="Tutup dialog">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
            </button>
        </header>

        <div class="publication-dialog-body">
            <div class="publication-document-summary">
                <p class="publication-document-name" data-dialog-document></p>
                <p class="publication-meta" data-dialog-number hidden></p>
                <p class="publication-meta" data-dialog-meta></p>
                <p class="publication-meta" data-dialog-reason hidden></p>
            </div>

            <fieldset class="publication-scopes">
                <legend>Tingkat Visibilitas / Hak Akses</legend>
                <div class="publication-scope-list">
                    @foreach([
                        'internal' => ['Publik Internal RS', 'Seluruh pegawai RS'],
                        'unit' => ['Unit Terkait', 'Unit pengusul dan unit tujuan yang dipilih'],
                        'terbatas' => ['Terbatas / Rahasia', 'Unit pengusul dan Admin'],
                    ] as $scope => [$label, $description])
                        <label class="publication-option">
                            <input type="radio" name="visibility_scope" value="{{ $scope }}" required>
                            <span><strong>{{ $label }}</strong><small>{{ $description }}</small></span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <div class="publication-notice" data-access-warning hidden>
                <strong>Akses untuk seluruh pegawai RS</strong>
                <p>Dokumen ini bertanda rahasia. Pilihan ini memberi akses kepada seluruh pegawai RS yang sudah masuk.</p>
                <label><input type="checkbox" value="1" name="confirm_internal" disabled> Saya mengonfirmasi perluasan akses ini.</label>
            </div>

            <fieldset class="publication-destinations" data-publication-destinations hidden disabled>
                <legend>Unit Tujuan</legend>
                <div class="publication-destinations-heading">
                    <p class="publication-meta">Unit pengusul otomatis mendapat akses.</p>
                    <span class="publication-count" data-unit-count aria-live="polite"></span>
                </div>
                <input id="publication-unit-search" class="form-control" type="search" aria-label="Cari unit tujuan"
                       placeholder="Cari nama atau kode unit" data-unit-search>
                <div class="publication-unit-list" data-unit-list>
                    @foreach($units as $unit)
                        <label class="publication-unit" data-unit-option>
                            <input type="checkbox" name="unit_ids[]" value="{{ $unit->id }}">
                            <span>{{ $unit->nama }}</span><small>{{ $unit->kode }}</small>
                        </label>
                    @endforeach
                </div>
                <p class="publication-meta" data-unit-empty hidden>Unit tidak ditemukan.</p>
            </fieldset>
        </div>

        <footer class="publication-dialog-actions">
            <button type="button" class="btn btn-secondary" data-dialog-close>Batal</button>
            <button type="submit" class="btn btn-primary" data-dialog-submit>Konfirmasi &amp; Publikasikan</button>
        </footer>
    </form>
</dialog>

<dialog class="publication-dialog" data-withdraw-dialog aria-labelledby="withdraw-dialog-title">
    <form method="POST">
        @csrf
        <header class="publication-dialog-header">
            <h2 id="withdraw-dialog-title">Tarik Naskah Dinas dari Publikasi</h2>
            <button type="button" class="btn btn-icon publication-dialog-close" data-dialog-close aria-label="Tutup dialog">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
            </button>
        </header>

        <div class="publication-dialog-body">
            <div class="publication-document-summary">
                <p class="publication-document-name" data-dialog-document></p>
                <p class="publication-meta" data-dialog-number hidden></p>
            </div>

            <p class="publication-notice">Dokumen akan ditarik dari Arsip Digital. Penarikan ini dicatat dalam riwayat.</p>
            <div class="form-group">
                <label for="publication-withdraw-reason" class="form-label">Alasan Penarikan</label>
                <textarea id="publication-withdraw-reason" name="alasan_penarikan" class="form-control" rows="3" maxlength="1000" required></textarea>
            </div>
            <div class="form-group">
                <label for="publication-replacement" class="form-label">Dokumen Pengganti (opsional)</label>
                <select id="publication-replacement" name="pengganti_document_id" class="form-control">
                    <option value="">Tidak ada dokumen pengganti</option>
                    @foreach($dokumenPengganti as $document)
                        <option value="{{ $document->id }}">{{ $document->nomor_surat }} — {{ Str::limit($document->judul, 90) }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <footer class="publication-dialog-actions">
            <button type="button" class="btn btn-secondary" data-dialog-close>Batal</button>
            <button type="submit" class="btn btn-danger">Konfirmasi Penarikan</button>
        </footer>
    </form>
</dialog>
