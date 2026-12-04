@php
    $labels = \App\Services\SigningHistory::LABELS;
    $units = $report['units'];
    $unit = $report['unit'];
@endphp

<section class="card dashboard-signing-card" aria-labelledby="rekap-pengesahan-heading">
    <header class="signing-report-header">
        <div>
            <h2 id="rekap-pengesahan-heading">Rekap Pengesahan per Unit</h2>
            <p>{{ auth()->user()->name }} &middot; Seluruh riwayat</p>
        </div>
        @if($units->isNotEmpty())
            <a class="btn btn-secondary btn-sm" href="{{ route('dashboard.signing-report.export') }}">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 3v12m-4-4 4 4 4-4M4 16v4h16v-4"/>
                </svg>
                Unduh Rekap Excel
            </a>
        @endif
    </header>

    <dl class="signing-report-totals">
        <div>
            <dt>Ditandatangani</dt>
            <dd class="signing-report-signed">{{ number_format($units->sum('signed'), 0, ',', '.') }}</dd>
        </div>
        <div>
            <dt>Dikembalikan</dt>
            <dd class="signing-report-returned">{{ number_format($units->sum('returned'), 0, ',', '.') }}</dd>
        </div>
        <div>
            <dt>Total unit kerja</dt>
            <dd>{{ number_format($units->count(), 0, ',', '.') }}</dd>
        </div>
    </dl>

    @if($units->isEmpty())
        <p class="signing-report-empty">Belum ada unit yang terdaftar di master unit.</p>
    @else
        <p class="signing-report-description">Setiap dokumen dihitung sekali per tindakan. Dokumen yang dikembalikan lalu ditandatangani tampil di kedua kategori.</p>

        <div class="signing-report-grid">
            <section aria-labelledby="rekap-unit-heading">
                <h3 id="rekap-unit-heading">Unit Kerja</h3>
                <div class="table-wrapper signing-report-units" tabindex="0" role="region" aria-labelledby="rekap-unit-heading">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">Unit</th>
                                <th scope="col">Ditandatangani</th>
                                <th scope="col">Dikembalikan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($units as $summary)
                                <tr data-dashboard-unit="{{ $summary->unit_id }}" @class(['is-selected' => $unit?->unit_id === $summary->unit_id])>
                                    <th scope="row">
                                        <a data-dashboard-filter data-dashboard-unit-link
                                           @if($unit?->unit_id === $summary->unit_id) aria-current="true" @endif
                                           href="{{ route('dashboard', ['rekap_unit' => $summary->unit_id]) }}#daftar-keputusan">
                                            {{ $summary->unit_name }}
                                        </a>
                                        @if(! $summary->is_active)
                                            <small class="signing-report-unit-status">Nonaktif</small>
                                        @endif
                                    </th>
                                    @foreach($labels as $value => $label)
                                        <td>
                                            @if($summary->{$value} > 0)
                                                <a class="signing-report-count signing-report-{{ $value }}" data-dashboard-filter
                                                   href="{{ route('dashboard', ['rekap_unit' => $summary->unit_id, 'rekap_tindakan' => $value]) }}#daftar-keputusan"
                                                   aria-label="{{ $summary->unit_name }}, {{ $summary->{$value} }} dokumen {{ Str::lower($label) }}">
                                                    {{ number_format($summary->{$value}, 0, ',', '.') }}
                                                </a>
                                            @else
                                                <span class="signing-report-zero">0</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <div>
                <p class="dashboard-feedback" data-dashboard-document-feedback role="status" hidden></p>
                @include('dashboard.signing-documents', [
                    'unit' => $report['unit'],
                    'action' => $report['action'],
                    'documents' => $report['documents'],
                ])
            </div>
        </div>
    @endif
</section>
