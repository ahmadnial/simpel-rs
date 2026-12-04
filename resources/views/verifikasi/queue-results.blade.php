<div class="verification-results" data-live-results data-total="{{ $antrian->total() }}"
     data-unit-id="{{ $queueFilters['params']['unit_id'] ?? '' }}"
     data-has-filters="{{ $queueParams !== [] ? 'true' : 'false' }}" tabindex="-1" aria-labelledby="verification-queue-title">
    @if($antrian->isEmpty())
        <div class="empty-state">
            <div class="empty-state-icon">✓</div>
            @if($antrian->total())
                <div class="empty-state-title">Halaman ini kosong</div>
                <div class="empty-state-text">Pilih halaman sebelumnya untuk melihat antrean.</div>
            @else
                <div class="empty-state-title">{{ $queueFilters['params'] === [] ? 'Semua Bersih!' : 'Dokumen tidak ditemukan' }}</div>
                <div class="empty-state-text">{{ $queueFilters['params'] === [] ? 'Saat ini tidak ada naskah dinas yang menunggu verifikasi Anda.' : 'Coba ubah kata kunci atau pilihan filter.' }}</div>
            @endif
        </div>
    @else
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Dokumen</th>
                        <th>Pengusul / Unit</th>
                        <th>Level</th>
                        <th>Masuk ke Level Ini</th>
                        <th>Batas Waktu (SLA)</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($antrian as $v)
                    <tr>
                        <td>
                            <div style="font-weight:600; color:var(--text-primary)">{{ $v->document->judul }}</div>
                            <div style="font-size:0.75rem; color:var(--brand-400)">{{ $v->document->documentType->nama }}</div>
                            <div style="font-size:0.72rem; color:#d97706; font-family:monospace; margin-top:2px">[DRAFT - Belum Disahkan]</div>
                        </td>
                        <td>
                            <div>{{ $v->document->pengusul->name }}</div>
                            <div style="font-size:0.75rem; color:var(--text-muted)">{{ $v->document->unit->nama }}</div>
                        </td>
                        <td><span class="badge badge-indigo">Level {{ $v->level }}</span>
                            <span class="badge badge-yellow">Belum Diputuskan</span>
                        </td>
                        <td>
                            @if($v->created_at)
                                @php($receivedAt = $v->created_at->copy()->setTimezone('Asia/Jakarta'))
                                <time datetime="{{ $receivedAt->toIso8601String() }}">{{ $receivedAt->format('d/m/Y H:i') }} WIB</time>
                                @if($v->activation_reason === \App\Models\DocumentVerification::REASON_ADVANCED)
                                    <div style="font-size:0.75rem; color:var(--text-muted)">Dari level sebelumnya</div>
                                @elseif($v->activation_reason === \App\Models\DocumentVerification::REASON_RETURNED_BY_VERIFIER || $v->activation_reason === \App\Models\DocumentVerification::REASON_RETURNED_BY_SIGNER)
                                    <div style="font-size:0.75rem; color:var(--text-muted)">Dikembalikan untuk diperiksa ulang</div>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            @if($v->isOverdue())
                                <span class="badge badge-red">Terlambat ({{ $v->batas_waktu?->format('d/m/Y') }})</span>
                            @else
                                <span class="badge badge-yellow">{{ $v->batas_waktu?->format('d/m/Y') ?? '2 Hari' }}</span>
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('verifikasi.show', $v) }}" class="btn btn-primary btn-sm">
                                Review Dokumen
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if($antrian->hasPages())
        <div data-live-pagination>{{ $antrian->onEachSide(1)->links() }}</div>
    @endif
</div>
