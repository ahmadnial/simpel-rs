@if($paginator->hasPages())
    <nav class="archive-pagination" data-live-pagination aria-label="Halaman arsip">
        <p>
            @if($paginator->firstItem())
                {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} dari {{ number_format($paginator->total(), 0, ',', '.') }} dokumen
            @else
                Halaman {{ $paginator->currentPage() }}
            @endif
        </p>
        <div class="archive-pagination-pages">
            @if(!$paginator->onFirstPage())
                <a class="btn btn-secondary btn-sm" href="{{ $paginator->previousPageUrl() }}" rel="prev">Sebelumnya</a>
            @endif
            @foreach($elements as $element)
                @if(is_string($element))
                    <span aria-hidden="true">{{ $element }}</span>
                @else
                    @foreach($element as $page => $url)
                        @if($page === $paginator->currentPage())
                            <span class="is-current" aria-current="page">{{ $page }}</span>
                        @else
                            <a class="btn btn-secondary btn-sm" href="{{ $url }}" aria-label="Halaman {{ $page }}">{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach
            @if($paginator->hasMorePages())
                <a class="btn btn-secondary btn-sm" href="{{ $paginator->nextPageUrl() }}" rel="next">Berikutnya</a>
            @endif
        </div>
    </nav>
@endif
