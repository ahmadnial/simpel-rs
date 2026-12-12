@extends('layouts.app')

@section('title', 'Arsip Digital')

@push('styles')
    @vite('resources/js/archive.js')
@endpush

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Arsip Digital</span>
@endsection

@section('content')
<div class="archive-page" data-archive>
    <header class="page-header">
        <h1 class="page-title">Portal Arsip Dokumen RS Nur Rohmah</h1>
        <p class="page-subtitle">Pencarian dan repositori seluruh dokumen resmi rumah sakit</p>
    </header>

    <details class="card archive-filter-panel">
        <summary>
            <span class="archive-filter-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                    <path d="M3 7h4m6 0h8M3 17h8m6 0h4"/><circle cx="10" cy="7" r="3"/><circle cx="14" cy="17" r="3"/>
                </svg>
            </span>
            <strong>Filter arsip</strong>
            <span class="archive-filter-count" data-archive-count @if(!$filters) hidden @endif>{{ count($filters) }} aktif</span>
            <span class="archive-filter-preview" data-archive-preview></span>
            <svg class="archive-filter-arrow" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="m6 9 6 6 6-6"/>
            </svg>
        </summary>
        <form method="GET" action="{{ route('arsip.index') }}" class="archive-filters" data-live-filters aria-label="Filter arsip">
            <input type="hidden" name="tab" value="{{ $folderMode ? 'folder' : 'list' }}" data-live-default="list">
            <div class="archive-search">
                <label class="form-label" for="archive-search">Cari dokumen</label>
                <div class="archive-search-input">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <circle cx="11" cy="11" r="7"/><path d="m16 16 4 4"/>
                    </svg>
                    <input id="archive-search" type="search" name="search" class="form-control"
                           value="{{ $filters['search'] ?? '' }}" maxlength="200" placeholder="Judul, nomor surat, atau perihal">
                </div>
            </div>

            <div>
                <label class="form-label" for="archive-unit">Unit / Instalasi</label>
                <select id="archive-unit" name="unit_id" class="form-control" data-placeholder="Semua unit / instalasi">
                    <option value="">Semua unit / instalasi</option>
                    @foreach($units as $unitOption)
                        <option value="{{ $unitOption['id'] }}" @selected(($filters['unit_id'] ?? null) === $unitOption['id'])>{{ $unitOption['name'] }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="form-label" for="archive-type">Jenis naskah</label>
                <select id="archive-type" name="document_type_id" class="form-control" data-placeholder="Semua jenis naskah">
                    <option value="">Semua jenis naskah</option>
                    @foreach($documentTypes as $type)
                        <option value="{{ $type->id }}" @selected(($filters['document_type_id'] ?? null) === $type->id)>{{ $type->nama }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="form-label" for="archive-year">Tahun surat</label>
                <input id="archive-year" type="search" name="tahun" inputmode="numeric" class="form-control"
                       maxlength="4" placeholder="Semua tahun" value="{{ $filters['tahun'] ?? '' }}">
            </div>
            <div class="archive-filter-actions">
                <a href="{{ route('arsip.index', $folderMode ? ['tab' => 'folder'] : []) }}" class="btn btn-secondary" data-live-reset @if($filters === []) hidden @endif>Reset filter</a>
                <noscript><button type="submit" class="btn btn-primary">Terapkan filter</button></noscript>
            </div>
        </form>
    </details>

    <p class="archive-feedback" data-live-feedback role="status"></p>
    @include('arsip.results')
</div>
@endsection
