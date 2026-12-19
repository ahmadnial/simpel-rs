<div class="document-index-results">
    @if($folder)
        <div class="document-index-folder-toolbar">
            <a class="btn btn-secondary btn-sm" data-folder-nav href="{{ route('dokumen.index', $filters) }}">&larr; Semua folder</a>
            <h2 data-folder-heading tabindex="-1">{{ $folder->nama }}</h2>
        </div>
    @endif
    <p class="document-index-summary" role="status">{{ $total }} dokumen</p>

    @if($total === 0)
        <div class="card empty-state">
            <div class="empty-state-title">{{ $search !== '' || filled($status) ? 'Tidak ada hasil yang cocok' : 'Belum ada dokumen' }}</div>
        </div>
    @elseif($folder)
        @php($colors = ['gray'=>'badge-gray','blue'=>'badge-blue','yellow'=>'badge-yellow','orange'=>'badge-orange','purple'=>'badge-purple','green'=>'badge-green','teal'=>'badge-teal','indigo'=>'badge-indigo','red'=>'badge-red'])
        <div class="card document-index-folder-content" data-folder-content>
        @foreach($documents->getCollection()->groupBy('status') as $statusDocuments)
            @php($first = $statusDocuments->first())
            <h3 class="badge {{ $colors[$first->status_color] ?? 'badge-gray' }}">{{ $first->status_label }}</h3>
            <ul class="document-index-list" data-document-status="{{ $first->status }}">
                @foreach($statusDocuments as $doc)
                    <li>
                        <div class="document-index-title">
                            <a href="{{ route('dokumen.show', $doc) }}">{{ $doc->judul }}</a>
                            @if($doc->nomor_surat)
                                <div class="document-index-number">{{ $doc->nomor_surat }}</div>
                            @endif
                        </div>
                        <div class="document-index-footer">
                            <div class="document-index-meta">
                                @if($doc->currentVersion)
                                    <span class="document-index-version">v{{ $doc->currentVersion->versi }}</span>
                                @endif
                                @if($doc->updated_at)
                                    <time datetime="{{ $doc->updated_at->toIso8601String() }}">{{ $doc->updated_at->diffForHumans() }}</time>
                                @endif
                            </div>
                            @if($doc->currentVersion && in_array($doc->status, $finalStatuses, true))
                                <a href="{{ route('dokumen.download-pdf', $doc) }}" class="btn btn-secondary btn-sm" aria-label="Unduh PDF resmi {{ $doc->judul }}">Unduh PDF</a>
                            @elseif($doc->currentVersion && $doc->isInternalArchive())
                                <a href="{{ route('dokumen.download-pdf', $doc) }}" class="btn btn-secondary btn-sm" aria-label="Unduh PDF arsip {{ $doc->judul }}">Unduh PDF</a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endforeach
        </div>
        <div data-folder-more>
            @if($documents->hasMorePages())
                <a class="btn btn-secondary" href="{{ $documents->nextPageUrl() }}">Muat dokumen berikutnya</a>
            @endif
        </div>
    @else
        <div class="document-index-shelf">
            @foreach($folders as ['type' => $type, 'count' => $count])
                <a class="document-index-folder" data-folder-nav href="{{ route('dokumen.index', $filters + ['folder' => $type->id]) }}">
                    <svg class="document-index-folder-icon" width="48" height="40" viewBox="0 0 48 40" fill="currentColor" aria-hidden="true">
                        <path d="M2 8a5 5 0 0 1 5-5h10c3 0 5 5 8 5h16a5 5 0 0 1 5 5v19H2Z"/>
                        <rect x="6" y="11" width="36" height="18" rx="3" fill="white" opacity=".92"/>
                        <path d="M2 19a4 4 0 0 1 4-4h36a4 4 0 0 1 4 4v13a5 5 0 0 1-5 5H7a5 5 0 0 1-5-5Z" class="document-index-folder-front"/>
                    </svg>
                    <strong>{{ $type->nama }}</strong>
                    <span class="document-index-folder-count">
                        {{ $count }} dokumen
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 12h15m-6-6 6 6-6 6"/>
                        </svg>
                    </span>
                </a>
            @endforeach
        </div>
    @endif
</div>

@if(request()->ajax())
    <template data-status-options>@include('dokumen.partials.index-status-options')</template>
@endif
