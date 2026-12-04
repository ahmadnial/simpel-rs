@extends('layouts.app')

@section('title', 'Antrian Verifikasi')

@push('styles')
    @vite('resources/js/verification.js')
@endpush

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Antrian Verifikasi</span>
@endsection

@section('content')

<div class="page-header">
    <h1 class="page-title">Antrian Verifikasi Saya</h1>
    <p class="page-subtitle">Daftar naskah dinas yang membutuhkan peninjauan dan persetujuan Anda</p>
</div>

<div data-verification-queue>
    <div class="card verification-filter-card">
        @include('verifikasi.filters', [
            'prefix' => '',
            'filters' => $queueFilters,
            'hasFilters' => $queueParams !== [],
            'resetParams' => $historyParams + ($historyPage > 1 ? ['riwayat_page' => $historyPage] : []),
        ])
    </div>
    <p class="verification-feedback" role="status" data-live-feedback></p>

    <section class="card verification-list-card" aria-labelledby="verification-queue-title">
        <header class="card-header verification-list-header">
            <h2 class="card-title" id="verification-queue-title">Menunggu Verifikasi (<span data-live-total>{{ $antrian->total() }}</span>)</h2>
            <div class="verification-sort">
                <label for="verification-sort">Urutkan</label>
                <select id="verification-sort" name="sort" form="verification-filters" class="form-control"
                        data-live-default="terbaru" data-live-width="12rem" data-live-no-search>
                    <option value="terbaru" @selected($sort === 'terbaru')>Pengajuan terbaru</option>
                    <option value="terdahulu" @selected($sort === 'terdahulu')>Pengajuan terdahulu</option>
                </select>
            </div>
        </header>

        @include('verifikasi.queue-results')
    </section>
</div>

<section class="card verification-list-card" data-verification-history aria-labelledby="verification-history-title">
    <div class="card-header">
        <h2 class="card-title" id="verification-history-title">Riwayat Verifikasi Saya</h2>
    </div>
    @include('verifikasi.filters', [
        'prefix' => 'riwayat_',
        'filters' => $historyFilters,
        'hasFilters' => $historyParams !== [],
        'resetParams' => $queueParams + ($queuePage > 1 ? ['page' => $queuePage] : []),
    ])
    <p class="verification-feedback" role="status" data-live-feedback></p>
    @include('verifikasi.history-results')
</section>

@endsection
