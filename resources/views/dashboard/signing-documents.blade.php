@php($labels = \App\Services\SigningHistory::LABELS)

<section id="daftar-keputusan" data-dashboard-documents data-unit-id="{{ $unit?->unit_id }}" aria-labelledby="daftar-keputusan-heading">
    <div class="signing-report-list-header">
        <div>
            <h3 id="daftar-keputusan-heading" tabindex="-1">Daftar Dokumen</h3>
            <p>{{ $unit?->unit_name ?? 'Semua unit' }} &middot; {{ $labels[$action] ?? 'Semua tindakan' }}</p>
        </div>
        @if($unit || $action)
            <a class="btn btn-secondary btn-sm" data-dashboard-filter href="{{ route('dashboard') }}#daftar-keputusan">Lihat Semua</a>
        @endif
    </div>

    @if($documents->isEmpty())
        <p class="signing-report-empty">Belum ada dokumen pada pilihan ini.</p>
    @else
        <ul class="signing-report-list">
            @foreach($documents as $document)
                @php($eventDate = $document->event_at ? \Illuminate\Support\Carbon::parse($document->event_at) : null)
                <li>
                    <div class="signing-report-document">
                        <strong>{{ $document->judul }}</strong>
                        <small>{{ $document->unit_name }} @if($document->nomor_surat)&middot; {{ $document->nomor_surat }}@endif</small>
                    </div>
                    <div class="signing-report-action">
                        <span class="signing-report-pill signing-report-{{ $document->event_type }}">
                            {{ $labels[$document->event_type] }}
                        </span>
                        @if($eventDate)
                            <time datetime="{{ $eventDate->toDateString() }}">{{ $eventDate->translatedFormat('d M Y') }}</time>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    @if($documents->hasPages())
        <div data-dashboard-pagination>
            {{ $documents->links('vendor.pagination.custom') }}
        </div>
    @endif
</section>
