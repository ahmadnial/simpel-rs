<div class="archive-results" data-live-results data-active-tab="{{ $folderMode ? 'folder' : 'list' }}" data-unit-id="{{ $filters['unit_id'] ?? '' }}"
     data-has-filters="{{ $filters !== [] ? 'true' : 'false' }}" tabindex="-1" aria-labelledby="archive-results-count">
    <div class="archive-toolbar">
        <nav class="archive-switch" aria-label="Tampilan arsip">
            <a data-live-tab href="{{ route('arsip.index', ['tab' => 'list'] + $filters) }}" @if(!$folderMode) aria-current="page" @endif>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h2m3 0h13M3 12h2m3 0h13M3 18h2m3 0h13"/></svg>
                Daftar
            </a>
            <a data-live-tab href="{{ route('arsip.index', ['tab' => 'folder'] + $filters) }}" @if($folderMode) aria-current="page" @endif>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 5h7l2 2h9v12H3Z"/></svg>
                Folder
            </a>
        </nav>
        <p id="archive-results-count" class="archive-results-count">
        <strong>{{ number_format($documents?->total() ?? $folders->sum('count'), 0, ',', '.') }}</strong> dokumen
        @if(isset($filters['tahun']))
            &middot; Tahun {{ $filters['tahun'] }}
        @endif
    </p>

    </div>
    @if($folderMode && !$documents)
        <div class="document-index-shelf" data-live-pagination>
            @forelse($folders as $folder)
                <a class="document-index-folder" href="{{ route('arsip.index', ['tab' => 'folder', 'unit_id' => $folder['id']] + $filters) }}">
                    <svg class="document-index-folder-icon" width="48" height="40" viewBox="0 0 48 40" fill="currentColor" aria-hidden="true">
                        <path d="M2 8a5 5 0 0 1 5-5h10c3 0 5 5 8 5h16a5 5 0 0 1 5 5v19H2Z"/>
                        <rect x="6" y="11" width="36" height="18" rx="3" fill="white" opacity=".92"/>
                        <path d="M2 19a4 4 0 0 1 4-4h36a4 4 0 0 1 4 4v13a5 5 0 0 1-5 5H7a5 5 0 0 1-5-5Z" class="document-index-folder-front"/>
                    </svg>
                    <strong>{{ $folder['name'] }}</strong>
                    <span class="document-index-folder-count">{{ $folder['count'] }} dokumen <span aria-hidden="true">&rarr;</span></span>
                </a>
            @empty
                <div class="card archive-empty">Arsip tidak ditemukan. Coba ubah filter.</div>
            @endforelse
        </div>
    @else
    @if($folderMode)
        <div class="document-index-folder-toolbar" data-live-pagination>
            <a class="btn btn-secondary btn-sm" href="{{ route('arsip.index', ['tab' => 'folder'] + collect($filters)->except('unit_id')->all()) }}">&larr; Semua unit</a>
            <h2>{{ $unit['name'] ?? 'Unit tidak tersedia' }}</h2>
        </div>
    @endif
    @forelse($groups as $unitId => $items)
        <section class="archive-unit" aria-labelledby="archive-unit-{{ $unitId }}">
            <h2 id="archive-unit-{{ $unitId }}">{{ $folderMode ? ($items->first()->documentType?->nama ?? 'Jenis belum tercatat') : ($unitsById[$unitId]['name'] ?? 'Unit tidak tersedia') }}</h2>
            <ul class="archive-documents">
                @foreach($items as $document)
                    <li>
                        <a class="archive-document" href="{{ route('arsip.show', $document) }}">
                            <div class="archive-document-text">
                                <span class="archive-document-title">{{ $document->judul }}</span>
                                <ul class="archive-document-meta" aria-label="Informasi dokumen">
                                    <li>{{ $document->documentType?->nama ?? 'Jenis belum tercatat' }}</li>
                                    @if(!$document->isInternalArchive())
                                        <li @class(['archive-document-number' => $document->nomor_surat])>{{ $document->nomor_surat ?: 'Belum bernomor' }}</li>
                                    @endif
                                    @if($document->isInternalArchive())
                                        <li><time datetime="{{ $document->created_at->toDateString() }}">{{ $document->created_at->translatedFormat('d M Y') }}</time></li>
                                    @elseif($document->tanggal_surat)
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
                                    {{ $document->isInternalArchive() ? 'Arsip Internal Unit' : ($document->signature_exists ? 'Disahkan' : 'Bukti pengesahan belum tercatat') }}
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
    @endif
</div>
