<div class="publication-section-content" @if($state === 'published') data-live-region="published"
     data-has-filters="{{ $hasSearch ? 'true' : 'false' }}" tabindex="-1" aria-labelledby="publication-published" @endif>
    @if($state === 'published')
        <div class="publication-section-summary">
            <span class="publication-count">{{ $documents->total() }} dokumen</span>
        </div>
    @endif
    @if($documents->isEmpty())
        <p class="publication-empty">
            @if($documents->total())
                Halaman ini kosong. Pilih halaman sebelumnya.
            @else
                {{ $hasSearch ? 'Tidak ada dokumen yang cocok dengan pencarian.' : $empty }}
            @endif
        </p>
    @else
        <div class="table-wrapper" tabindex="0" role="region" aria-labelledby="publication-{{ $state }}">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Dokumen</th>
                        <th scope="col">Unit Pengusul</th>
                        <th scope="col">{{ match($state) {
                            'ready' => 'Sifat Dokumen',
                            'published' => 'Akses / Visibilitas',
                            default => 'Alasan Penarikan',
                        } }}</th>
                        <th scope="col">{{ match($state) {
                            'ready' => 'Tanggal Pengesahan',
                            'published' => 'Waktu Publikasi',
                            default => 'Waktu Ditarik',
                        } }}</th>
                        <th scope="col">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($documents as $doc)
                        @php
                            $date = match($state) {
                                'ready' => $doc->ditandatangani_at,
                                'published' => $doc->dipublikasikan_at,
                                default => $doc->ditarik_at,
                            };
                        @endphp
                        <tr>
                            <td class="publication-document">
                                <strong>{{ $doc->judul }}</strong>
                                <small>{{ $doc->nomor_surat ?? 'Belum bernomor' }} @if($doc->documentType) &middot; {{ $doc->documentType->singkatan }} @endif</small>
                            </td>
                            <td>
                                {{ $doc->unit?->nama ?? '—' }}
                                @if($doc->pengusul)
                                    <small class="publication-meta">{{ $doc->pengusul->name }}</small>
                                @endif
                            </td>
                            <td>
                                @if($state === 'ready')
                                    <span class="badge {{ $doc->is_rahasia ? 'badge-red' : 'badge-gray' }}">{{ $doc->is_rahasia ? 'Rahasia' : 'Biasa' }}</span>
                                @elseif($state === 'published')
                                    <x-archive-visibility-badge :scope="$doc->visibility_scope" />
                                    @if($doc->visibility_scope === 'unit')
                                        <small class="publication-meta">{{ $doc->distributions_count }} unit tujuan</small>
                                    @endif
                                @else
                                    <div class="publication-reason">{{ $doc->alasan_penarikan }}</div>
                                    @if($doc->penggantiDocument)
                                        <small class="publication-meta">Pengganti
                                            <a href="{{ route('dokumen.show', $doc->penggantiDocument) }}">{{ $doc->penggantiDocument->nomor_surat }}</a>
                                        </small>
                                    @endif
                                @endif
                            </td>
                            <td class="publication-date">
                                @if($date)
                                    <time datetime="{{ $date->toIso8601String() }}">{{ $date->format('d/m/Y H:i') }}</time>
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                <div class="publication-row-actions">
                                    @if($state !== 'ready')
                                        <a href="{{ route('dokumen.show', $doc) }}" class="btn btn-secondary btn-sm">Lihat</a>
                                    @endif
                                    @if($state === 'published')
                                        <button type="button" class="btn btn-danger btn-sm" data-publication-withdraw
                                                data-action="{{ route('publikasi.unpublish', $doc) }}"
                                                data-title="{{ $doc->judul }}" data-number="{{ $doc->nomor_surat }}">Tarik</button>
                                    @else
                                        <button type="button" class="btn btn-primary btn-sm" data-publication-open
                                                data-action="{{ route($state === 'ready' ? 'publikasi.publikasi' : 'publikasi.republish', $doc) }}"
                                                data-title="{{ $doc->judul }}" data-number="{{ $doc->nomor_surat }}" data-unit="{{ $doc->unit?->nama }}"
                                                data-confidential="{{ $doc->is_rahasia ? 'true' : 'false' }}"
                                                @if($state === 'withdrawn')
                                                    data-republish data-scope="{{ $doc->visibility_scope }}" data-reason="{{ $doc->alasan_penarikan }}"
                                                    data-destinations="{{ $doc->distributions->map(fn ($distribution) => ['id' => $distribution->unit_id, 'name' => $distribution->unit?->nama, 'code' => $distribution->unit?->kode])->toJson() }}"
                                                @endif>
                                            {{ $state === 'ready' ? 'Publikasikan' : 'Publikasikan Ulang' }}
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($documents->hasPages())
        <div class="publication-pagination" data-live-pagination @if($state === 'published') data-live-region-trigger="published" @endif>{{ $documents->onEachSide(1)->links() }}</div>
    @endif
</div>
