@extends('layouts.app')

@section('title', 'Publikasi & Distribusi')

@push('styles')
    @vite('resources/js/publication.js')
@endpush

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Publikasi</span>
@endsection

@section('content')
<div class="publication-page" data-publication>
    <header class="page-header">
        <h1 class="page-title">Publikasi & Distribusi Naskah / Dokumen</h1>
        <p class="page-subtitle">Kelola dan publikasikan naskah dinas yang telah disahkan ke portal internal / unit kerja</p>
    </header>

    @if($errors->any())
        <div class="publication-notice" role="alert">
            <strong>Periksa kembali pilihan Anda</strong>
            <ul>
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form id="publication-search-form" method="GET" action="{{ route('publikasi.index') }}" class="card publication-search" data-live-filters>
        <div>
            <label for="publication-search" class="form-label">Cari dokumen</label>
            <input id="publication-search" name="search" type="search" class="form-control" value="{{ $search }}" maxlength="200"
                   placeholder="Judul, nomor surat, atau unit pengusul">
        </div>
        <a class="btn btn-secondary" href="{{ route('publikasi.index') }}" data-live-reset @if($search === '' && $publishedSearch === '') hidden @endif>Hapus pencarian</a>
        <noscript><button type="submit" class="btn btn-primary">Cari</button></noscript>
    </form>
    <p class="publication-feedback" role="status" data-live-feedback></p>

    @include('publikasi.results')
    @include('publikasi.dialogs')
</div>
@endsection
