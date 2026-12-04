<div data-live-results data-active-tab="{{ $activeTab }}" data-unit-id="{{ $filters['unit_id'] ?? '' }}"
     data-has-filters="{{ $hasFilters ? 'true' : 'false' }}" tabindex="-1">
<div class="signature-history-tabs" role="navigation" aria-label="Bagian pengesahan">
    <a data-live-tab href="{{ route('ttd.index', array_merge($filters, ['tab' => 'antrian'])) }}"
       class="signature-history-tab {{ $activeTab === 'antrian' ? 'is-active' : '' }}"
       @if($activeTab === 'antrian') aria-current="page" @endif>
        <span>Menunggu Pengesahan</span>
        <strong>{{ $queueTotal }}</strong>
    </a>
    <a data-live-tab href="{{ route('ttd.index', array_merge($filters, ['tab' => 'riwayat'])) }}"
       class="signature-history-tab {{ $activeTab === 'riwayat' ? 'is-active' : '' }}"
       @if($activeTab === 'riwayat') aria-current="page" @endif>
        <span>Riwayat Pengesahan Saya</span>
        <strong>{{ $historyTotal }}</strong>
    </a>
</div>

@if($activeTab === 'antrian')
<div class="card signature-queue-card">
    <div class="card-header">
        <span class="card-title">Menunggu Pengesahan ({{ $queueTotal }})</span>
    </div>

    @if($antrian->isEmpty())
        <div class="empty-state">
            <div class="empty-state-icon">🔏</div>
            <div class="empty-state-title">Tidak ada antrian pengesahan</div>
            <div class="empty-state-text">{{ $hasFilters ? 'Coba ubah kata kunci atau pilihan filter.' : 'Saat ini tidak ada dokumen yang menunggu pengesahan Anda.' }}</div>
        </div>
    @else
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Dokumen</th>
                        <th>Jenis Naskah</th>
                        <th>Pengusul / Unit</th>
                        <th>Tanggal Lolos Verifikasi</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($antrian as $doc)
                    <tr>
                        <td style="font-weight:600; color:var(--text-primary)">
                            {{ $doc->judul }}
                            <div style="font-size:0.72rem; color:#d97706; font-family:monospace; margin-top:2px">[DRAFT - Menunggu Pengesahan Internal]</div>
                        </td>
                        <td><span class="badge badge-purple">{{ $doc->documentType->nama }}</span></td>
                        <td>{{ $doc->pengusul->name }} &bull; {{ $doc->unit->nama }}</td>
                        <td>{{ $doc->updated_at->format('d/m/Y H:i') }}</td>
                        <td>
                            <a href="{{ route('ttd.show', $doc) }}" class="btn btn-warning btn-sm">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 19l7-7 3 3-7 7-3-3z"/></svg>
                                Proses Pengesahan
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="signature-page-links" data-live-pagination>{{ $antrian->links() }}</div>
    @endif
</div>
@else
<div class="signature-history-summary" aria-label="Ringkasan riwayat pengesahan">
    <div class="signature-history-summary-item">
        <span class="badge badge-green">Disahkan</span>
        <strong>{{ $historyCounts['signed'] ?? 0 }}</strong>
        <small>dokumen telah Anda sahkan</small>
    </div>
    <div class="signature-history-summary-item">
        <span class="badge badge-orange">Dikembalikan</span>
        <strong>{{ $historyCounts['returned'] ?? 0 }}</strong>
        <small>keputusan dikembalikan ke verifikator</small>
    </div>
</div>

<div class="card signature-queue-card">
    <div class="card-header">
        <div>
            <span class="card-title">Riwayat Pengesahan Saya ({{ $historyTotal }})</span>
            <p class="signature-history-help">Keputusan menunjukkan tindakan Anda saat itu. Status terkini menunjukkan posisi dokumen sekarang.</p>
        </div>
    </div>

    @if($history->isEmpty())
        <div class="empty-state">
            <div class="empty-state-icon">📋</div>
            <div class="empty-state-title">Belum ada riwayat pengesahan</div>
            <div class="empty-state-text">{{ $hasFilters ? 'Coba ubah kata kunci atau pilihan filter.' : 'Dokumen yang Anda sahkan atau kembalikan ke verifikator akan tercatat di sini.' }}</div>
        </div>
    @else
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Dokumen</th>
                        <th>Keputusan Anda</th>
                        <th>Pengusul / Unit</th>
                        <th>Catatan</th>
                        <th>Waktu Keputusan</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($history as $event)
                        @php($doc = $event->document)
                        @continue(!$doc)
                        <tr>
                            <td>
                                <div style="font-weight:600; color:var(--text-primary)">{{ $doc->judul }}</div>
                                <div class="signature-history-document-meta">
                                    {{ $doc->nomor_surat ?: 'Belum bernomor' }}
                                    @if($doc->documentType) &bull; {{ $doc->documentType->nama }} @endif
                                </div>
                            </td>
                            <td>
                                @if($event->event_type === 'signed')
                                    <span class="badge badge-green">Disahkan</span>
                                @else
                                    <span class="badge badge-orange">Dikembalikan ke Verifikator</span>
                                @endif
                                <div class="signature-history-current-status">
                                    Status terkini: <span class="badge badge-{{ $doc->status_color }}">{{ $doc->status_label }}</span>
                                </div>
                            </td>
                            <td>
                                <div>{{ $doc->pengusul?->name ?? 'Pengusul tidak tersedia' }}</div>
                                <div class="signature-history-document-meta">{{ $doc->unit?->nama ?? 'Unit tidak tersedia' }}</div>
                            </td>
                            <td>
                                @if($event->event_type === 'returned')
                                    <span class="signature-history-note">{{ $event->note ?: 'Tidak ada catatan.' }}</span>
                                @else
                                    <span class="signature-history-muted">Dokumen disahkan secara elektronik.</span>
                                @endif
                            </td>
                            <td>
                                {{ \Illuminate\Support\Carbon::parse($event->event_at)->format('d/m/Y H:i') }}
                                <div class="signature-history-document-meta">WIB</div>
                            </td>
                            <td>
                                @if($event->event_type === 'signed' && $doc->signature?->qr_token)
                                    <a href="{{ route('public.verify', $doc->signature->qr_token) }}" class="btn btn-secondary btn-sm">Lihat Bukti</a>
                                @elseif($doc->isAccessibleBy(auth()->user()))
                                    <a href="{{ route('dokumen.show', $doc) }}" class="btn btn-secondary btn-sm">Lihat Dokumen</a>
                                @else
                                    <span class="signature-history-muted">Tidak tersedia</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="signature-page-links" data-live-pagination>{{ $history->links() }}</div>
    @endif
</div>
@endif
</div>
