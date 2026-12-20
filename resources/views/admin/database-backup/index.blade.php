@extends('layouts.app')

@section('title', 'Backup Database')

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Backup Database</span>
@endsection

@section('content')
    @php
        $last = $state['last_success'] ?? [];
        $current = $state['current'] ?? [];
        $formatDate = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->timezone('Asia/Jakarta')->format('d/m/Y H:i') . ' WIB' : '—';
        $formatSize = fn ($value) => $value ? number_format($value / 1048576, 2, ',', '.') . ' MB' : '—';
    @endphp
    <div class="page-header">
        <h1 class="page-title">Backup Database</h1>
        @if($enabled)
            <form method="POST" action="{{ route('admin.backup.store') }}">
                @csrf
                <button class="btn btn-primary" type="submit" @disabled($pending || !empty($state['active']))>Backup Sekarang</button>
            </form>
        @endif
    </div>
    @if(!$enabled)
        <div class="card">Layanan backup belum diaktifkan.</div>
    @else
        <div class="card" style="margin-bottom: var(--space-4)">
            <div class="card-header">
                <span class="card-title">Status Backup</span>
                @if($pending || ($current['status'] ?? '') === 'running')
                    <span class="badge badge-blue">Dalam proses</span>
                @elseif($warning)
                    <span class="badge badge-red">Perlu perhatian</span>
                @else
                    <span class="badge badge-green">Berhasil</span>
                @endif
            </div>
            @if($warning)<p>{{ $warning }}</p>@endif
            <div class="table-wrapper">
                <table>
                    <tbody>
                        <tr><th>Backup terakhir terverifikasi</th><td>{{ $formatDate($last['at'] ?? null) }}</td></tr>
                        <tr><th>Ukuran</th><td>{{ $formatSize($last['size'] ?? null) }}</td></tr>
                        <tr><th>Enkripsi</th><td>{{ $last['encryption'] ?? '—' }}</td></tr>
                        <tr><th>Salinan kedua</th><td>{{ isset($last['secondary']) ? ($last['secondary'] ? 'Terverifikasi' : 'Belum dikonfigurasi') : '—' }}</td></tr>
                        <tr><th>Jadwal harian berikutnya</th><td>{{ $formatDate($next) }}</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><span class="card-title">Riwayat Backup</span></div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>Waktu</th><th>Jenis</th><th>Ukuran</th><th>Durasi</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($state['history'] ?? [] as $record)
                            <tr>
                                <td>{{ $formatDate($record['at'] ?? null) }}</td>
                                <td>{{ $record['kind'] }}</td>
                                <td>{{ $formatSize($record['size'] ?? null) }}</td>
                                <td>{{ $record['duration'] ?? '—' }} detik</td>
                                <td>
                                    @if($record['status'] === 'success')
                                        <span class="badge badge-green">Berhasil</span>
                                    @else
                                        <span class="badge badge-red">Gagal ({{ $record['attempt'] }})</span>
                                        <div>{{ $record['message'] ?? '' }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">Belum ada riwayat backup.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
