@extends('layouts.app')

@section('title', 'Pengesahan Dokumen')

@push('styles')
    @vite('resources/js/signing-queue.js')
@endpush

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Pengesahan Dokumen</span>
@endsection

@section('content')

<div class="page-header signature-queue-header">
    <h1 class="page-title">Pengesahan Dokumen</h1>
    <p class="page-subtitle">Proses dokumen yang menunggu pengesahan dan telusuri keputusan yang pernah Anda buat.</p>
</div>

<div data-signing-queue>
    <div class="card signature-filter-card">
        <form method="GET" action="{{ route('ttd.index') }}" class="signature-filter-form" data-live-filters>
            <input type="hidden" name="tab" value="{{ $activeTab }}">
            <div>
                <label for="signing-type" class="form-label">Klasifikasi / Jenis Naskah</label>
                <select id="signing-type" name="document_type_id" class="form-control" data-placeholder="Semua jenis naskah">
                    <option value="">Semua jenis naskah</option>
                    @foreach($documentTypes as $type)
                        <option value="{{ $type->id }}" @selected(($filters['document_type_id'] ?? null) === $type->id)>{{ $type->nama }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="signing-unit" class="form-label">Unit / Instalasi</label>
                <select id="signing-unit" name="unit_id" class="form-control" data-placeholder="Semua unit / instalasi">
                    <option value="">Semua unit / instalasi</option>
                    @foreach($units as $unit)
                        <option value="{{ $unit['id'] }}" @selected(($filters['unit_id'] ?? null) === $unit['id'])>{{ $unit['name'] }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="signing-search" class="form-label">Kata kunci</label>
                <input id="signing-search" type="search" name="search" class="form-control"
                       placeholder="Judul, nomor surat, atau pengusul" value="{{ $filters['search'] ?? '' }}" maxlength="200">
            </div>

            <div class="signature-filter-actions">
                <a href="{{ route('ttd.index', ['tab' => $activeTab]) }}" class="btn btn-secondary" data-live-reset
                   @if(! $hasFilters) hidden @endif>Reset</a>
                <noscript><button type="submit" class="btn btn-primary">Terapkan Filter</button></noscript>
            </div>
        </form>
    </div>

    <p class="signature-filter-feedback" data-live-feedback role="status"></p>

    @include('tanda-tangan.results')
</div>

@endsection
