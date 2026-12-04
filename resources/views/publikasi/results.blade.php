<div class="publication-results" data-live-results data-has-filters="{{ $search !== '' || $publishedSearch !== '' ? 'true' : 'false' }}"
     tabindex="-1" aria-label="Daftar dokumen publikasi">
    @foreach([
        ['state' => 'ready', 'title' => 'Siap Dipublikasikan', 'documents' => $siapPublikasi, 'empty' => 'Belum ada dokumen yang menunggu publikasi.'],
        ['state' => 'published', 'title' => 'Telah Dipublikasikan', 'documents' => $dipublikasikan, 'empty' => 'Belum ada dokumen yang dipublikasikan.'],
        ['state' => 'withdrawn', 'title' => 'Ditarik dari Publikasi', 'documents' => $ditarik, 'empty' => 'Belum ada dokumen yang ditarik.'],
    ] as $section)
        @php
            $state = $section['state'];
            $documents = $section['documents'];
        @endphp
        <section class="card publication-section" aria-labelledby="publication-{{ $state }}">
            <header class="publication-section-header">
                <h2 id="publication-{{ $state }}">{{ $section['title'] }}</h2>
                @if($state === 'published')
                    <div class="publication-section-search">
                        <input type="search" name="published_search" form="publication-search-form" class="form-control"
                               aria-label="Cari di Telah Dipublikasikan" placeholder="Cari dokumen terbit"
                               value="{{ $publishedSearch }}" maxlength="200"
                               data-live-region-trigger="published" data-live-page-param="published_page">
                    </div>
                @else
                    <span class="publication-count">{{ $documents->total() }} dokumen</span>
                @endif
            </header>

            @include('publikasi.section-results', [
                'state' => $state,
                'documents' => $documents,
                'hasSearch' => $search !== '' || ($state === 'published' && $publishedSearch !== ''),
                'empty' => $section['empty'],
            ])
        </section>
    @endforeach
</div>
