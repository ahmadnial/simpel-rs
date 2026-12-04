<form id="{{ $prefix }}verification-filters" method="GET" action="{{ route('verifikasi.index') }}"
      @class(['verification-filters', 'verification-history-filters' => $prefix !== ''])
      data-live-filters aria-label="{{ $prefix === '' ? 'Filter antrean verifikasi' : 'Filter riwayat verifikasi' }}">
    <div>
        <label class="form-label" for="{{ $prefix }}verification-type">Jenis Naskah</label>
        <select id="{{ $prefix }}verification-type" name="{{ $prefix }}document_type_id" class="form-control" data-placeholder="Semua jenis naskah">
            <option value="">Semua jenis naskah</option>
            @foreach($documentTypes as $type)
                <option value="{{ $type->id }}" @selected($filters['type'] === $type->id)>{{ $type->nama }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="form-label" for="{{ $prefix }}verification-unit">Unit / Instalasi</label>
        <select id="{{ $prefix }}verification-unit" name="{{ $prefix }}unit_id" class="form-control"
                data-placeholder="Semua unit / instalasi" data-live-unit>
            <option value="">Semua unit / instalasi</option>
            @foreach($units as $unit)
                <option value="{{ $unit['id'] }}" @selected(($filters['params'][$prefix.'unit_id'] ?? null) === $unit['id'])>{{ $unit['name'] }}</option>
            @endforeach
        </select>
    </div>
    @if($prefix !== '')
        <div>
            <label class="form-label" for="verification-status">Keputusan</label>
            <select id="verification-status" name="riwayat_status" class="form-control" data-placeholder="Semua keputusan" data-live-no-search>
                <option value="">Semua keputusan</option>
                @foreach($historyStatuses as $status => $label)
                    <option value="{{ $status }}" @selected($historyStatus === $status)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    @endif
    <div>
        <label class="form-label" for="{{ $prefix }}verification-search">{{ $prefix === '' ? 'Cari di antrean' : 'Cari di riwayat' }}</label>
        <input id="{{ $prefix }}verification-search" type="search" name="{{ $prefix }}search" class="form-control"
               value="{{ $filters['search'] }}" maxlength="200" placeholder="Judul, nomor surat, atau pengusul">
    </div>
    <div class="verification-filter-actions">
        <a href="{{ route('verifikasi.index', $resetParams) }}" class="btn btn-secondary" data-live-reset @if(!$hasFilters) hidden @endif>Reset</a>
        <noscript><button type="submit" class="btn btn-secondary">Terapkan filter</button></noscript>
    </div>
</form>
