<div class="archive-results" data-live-results data-unit-id="{{ $filters['unit_id'] ?? '' }}"
     data-has-filters="{{ $filters !== [] ? 'true' : 'false' }}" tabindex="-1" aria-labelledby="archive-results-count">
    <p id="archive-results-count" class="archive-results-count">
        <strong>{{ number_format($documents->total(), 0, ',', '.') }}</strong> dokumen
        @if(isset($filters['tahun']))
            &middot; Tahun {{ $filters['tahun'] }}
        @endif
    </p>

    @forelse($groups as $unitId => $items)
        <section class="archive-unit" aria-labelledby="archive-unit-{{ $unitId }}">
            <h2 id="archive-unit-{{ $unitId }}">{{ $unitsById[$unitId]['name'] ?? 'Unit tidak tersedia' }}</h2>
            <ul class="archive-documents">
                @foreach($items as $document)
                    <li>
                        <a class="archive-document" href="{{ route('arsip.show', $document) }}">
                            <div class="archive-document-text">
                                <span class="archive-document-title">{{ $document->judul }}</span>
                                <ul class="archive-document-meta" aria-label="Informasi dokumen">
                                    <li>{{ $document->documentType?->nama ?? 'Jenis belum tercatat' }}</li>
                                    <li @class(['archive-document-number' => $document->nomor_surat])>{{ $document->nomor_surat ?: 'Belum bernomor' }}</li>
                                    @if($document->tanggal_surat)
                                        <li><time datetime="{{ $document->tanggal_surat->toDateString() }}">{{ $document->tanggal_surat->translatedFormat('d M Y') }}</time></li>
                                    @endif
                                </ul>
                            </div>
                            <div class="archive-document-status">
                                <dl class="archive-document-access">
                                    <dt>Akses / Visibilitas</dt>
                                    <dd><x-archive-visibility-badge :scope="$document->visibility_scope" /></dd>
                                </dl>
                                <span @class(['archive-signature', 'archive-signature-valid' => $document->signature_exists])>
                                    {{ $document->signature_exists ? 'Disahkan' : 'Bukti pengesahan belum tercatat' }}
                                </span>
                            </div>
                            <span class="archive-document-arrow" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="m9 6 6 6-6 6"/>
                                </svg>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <div class="card archive-empty">
            <h2>{{ $documents->total() ? 'Halaman ini kosong' : 'Arsip tidak ditemukan' }}</h2>
            <p>{{ $documents->total() ? 'Pilih halaman sebelumnya untuk melihat dokumen.' : ($filters === [] ? 'Arsip yang dapat Anda lihat akan muncul di sini.' : 'Coba kata kunci lain atau ubah filter unit dan jenis naskah.') }}</p>
        </div>
    @endforelse

    {{ $documents->onEachSide(1)->links('arsip.pagination') }}
</div>
