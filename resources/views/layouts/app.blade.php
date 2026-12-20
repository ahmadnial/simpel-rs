<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <script>
        try {
            document.documentElement.classList.toggle('sidebar-collapsed', localStorage.getItem('simpel.sidebar') === 'collapsed');
        } catch {}
    </script>
    <title>@yield('title', 'Dashboard') — SIMPEL-RS</title>
    <meta name="description" content="Sistem Informasi Manajemen Persuratan Elektronik Rumah Sakit">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    @livewireStyles
    @stack('styles')
</head>
<body>

<div class="app-shell">

    {{-- ==================== SIDEBAR ==================== --}}
    <aside class="sidebar" id="sidebar">

        {{-- Brand --}}
        <div class="sidebar-brand">
            <img src="{{ asset('images/brand/simpel-rs-wordmark-v1.png') }}" alt="SIMPEL-RS" class="sidebar-brand-logo">
            <svg class="sidebar-brand-compact" width="38" height="38" viewBox="0 0 38 38" role="img" aria-label="SIMPEL-RS">
                <rect width="38" height="38" rx="10" fill="currentColor"/>
                <path d="M16 13h-4a3 3 0 0 0 0 6h1a3 3 0 0 1 0 6H9m11 0V13h4a3 3 0 0 1 0 6h-4m4 0 4 6"
                    fill="none" stroke="white" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </div>

        {{-- Navigation --}}
        <nav class="sidebar-nav">

            <div class="nav-section-label">Utama</div>

            <a href="{{ route('dashboard') }}" class="nav-item {{ request()->routeIs('dashboard') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                    <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                </svg>
                <span class="nav-item-label">Dashboard</span>
            </a>

            <a href="{{ route('dokumen.create') }}" class="nav-item {{ request()->routeIs('dokumen.create') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/>
                </svg>
                <span class="nav-item-label">Buat Dokumen</span>
            </a>

            <a href="{{ route('dokumen.index') }}" class="nav-item {{ request()->routeIs('dokumen.*') && !request()->routeIs('dokumen.create') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                </svg>
                <span class="nav-item-label">Dokumen Saya</span>
            </a>

            <div class="nav-section-label">Tindakan</div>

            @can('dokumen.verifikasi')
            <a href="{{ route('verifikasi.index') }}" class="nav-item {{ request()->routeIs('verifikasi.*') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="9 11 12 14 22 4"/>
                    <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>
                </svg>
                <span class="nav-item-label">Antrian Verifikasi</span>
                @php $antrian = \App\Models\DocumentVerification::where('verifikator_id', auth()->id())->where('status','menunggu')->count(); @endphp
                @if($antrian > 0)
                    <span class="nav-badge">{{ $antrian }}</span>
                @endif
            </a>
            @endcan

            @can('dokumen.tanda_tangan')
            <a href="{{ route('ttd.index') }}" class="nav-item {{ request()->routeIs('ttd.*') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 19l7-7 3 3-7 7-3-3z"/>
                    <path d="M18 13l-1.5-7.5L2 2l3.5 14.5L13 18l5-5z"/>
                    <path d="M2 2l7.586 7.586"/>
                    <circle cx="11" cy="11" r="2"/>
                </svg>
                <span class="nav-item-label">Antrian Pengesahan</span>
                @php
                    $badgeUser = auth()->user();
                    $badgeSignerRoles = $badgeUser->getRoleNames()->toArray();
                    if ($badgeDelegation = $badgeUser->activeDelegation()) {
                        $badgeSignerRoles = array_unique(array_merge($badgeSignerRoles, $badgeDelegation->pejabat?->getRoleNames()->toArray() ?? []));
                    }
                    $antrianTtdBadge = \App\Models\Document::where('status', \App\Models\Document::STATUS_MENUNGGU_TTD)
                        ->whereHas('workflowTemplate.steps', fn ($q) => $q->where('tipe', 'penandatangan')->whereIn('role_nama', $badgeSignerRoles))
                        ->count();
                @endphp
                @if($antrianTtdBadge > 0)
                    <span class="nav-badge">{{ $antrianTtdBadge > 99 ? '99+' : $antrianTtdBadge }}</span>
                @endif
            </a>
            @endcan

            @can('dokumen.publikasi')
            <a href="{{ route('publikasi.index') }}" class="nav-item {{ request()->routeIs('publikasi.*') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/>
                    <line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/>
                    <line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>
                </svg>
                <span class="nav-item-label">Publikasi</span>
            </a>
            @endcan

            <div class="nav-section-label">Arsip & Laporan</div>

            <a href="{{ route('arsip.index') }}" class="nav-item {{ request()->routeIs('arsip.*') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="21 8 21 21 3 21 3 8"/>
                    <rect x="1" y="3" width="22" height="5"/>
                    <line x1="10" y1="12" x2="14" y2="12"/>
                </svg>
                <span class="nav-item-label">Arsip Dokumen</span>
            </a>

            @can('laporan.lihat')
            <a href="{{ route('laporan.index') }}" class="nav-item {{ request()->routeIs('laporan.*') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="18" y1="20" x2="18" y2="10"/>
                    <line x1="12" y1="20" x2="12" y2="4"/>
                    <line x1="6" y1="20" x2="6" y2="14"/>
                </svg>
                <span class="nav-item-label">Laporan & Statistik</span>
            </a>
            @endcan

            @hasanyrole('super_admin|penandatangan|verifikator')
            <a href="{{ route('delegasi.index') }}" class="nav-item {{ request()->routeIs('delegasi.*') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
                <span class="nav-item-label">Delegasi / Plt</span>
            </a>
            @endhasanyrole

            @role('super_admin')
            <div class="nav-section-label">Administrasi</div>
            <a href="{{ route('admin.index') }}" class="nav-item {{ request()->routeIs('admin.index') ? 'active' : '' }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="3"/>
                    <path d="M19.07 4.93a10 10 0 0 1 0 14.14M4.93 4.93a10 10 0 0 0 0 14.14"/>
                </svg>
                <span class="nav-item-label">Dashboard Admin</span>
            </a>
            <a href="{{ route('admin.units.index') }}" class="nav-item {{ request()->routeIs('admin.units.*') ? 'active' : '' }}" data-sidebar-subitem>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4v18M12 10h7v11M8 9h1m-1 4h1m-1 4h1m6-3h1m-1 4h1"/></svg>
                <span class="nav-item-label">Master Unit & Instalasi</span>
            </a>
            <a href="{{ route('admin.users.index') }}" class="nav-item {{ request()->routeIs('admin.users.*') ? 'active' : '' }}" data-sidebar-subitem>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2"/></svg>
                <span class="nav-item-label">Master Pengguna</span>
            </a>
            <a href="{{ route('admin.jenis-naskah.index') }}" class="nav-item {{ request()->routeIs('admin.jenis-naskah.*') ? 'active' : '' }}" data-sidebar-subitem>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8m-8 4h8m-8 4h5"/></svg>
                <span class="nav-item-label">Klasifikasi Naskah</span>
            </a>
            <a href="{{ route('admin.workflows.index') }}" class="nav-item {{ request()->routeIs('admin.workflows.*') ? 'active' : '' }}" data-sidebar-subitem>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="3" width="6" height="5" rx="1"/><rect x="3" y="16" width="6" height="5" rx="1"/><rect x="15" y="16" width="6" height="5" rx="1"/><path d="M12 8v4m-6 4v-4h12v4"/></svg>
                <span class="nav-item-label">Template Alur Persetujuan</span>
            </a>
            <a href="{{ route('admin.backup.index') }}" class="nav-item {{ request()->routeIs('admin.backup.*') ? 'active' : '' }}" data-sidebar-subitem>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 4 16 4 16 0V5M4 12c0 4 16 4 16 0"/></svg>
                <span class="nav-item-label">Backup Database</span>
            </a>
            @endrole

        </nav>

        {{-- User Profile --}}
        <div class="sidebar-user">
            <img src="{{ auth()->user()->avatar_url }}" alt="{{ auth()->user()->name }}" class="user-avatar">
            <div class="user-info">
                <div class="user-name">{{ auth()->user()->name }}</div>
                <div class="user-role">{{ auth()->user()->unit?->singkatan ?? auth()->user()->getRoleNames()->first() }}</div>
            </div>
            <form method="POST" action="{{ route('logout') }}" class="sidebar-logout">
                @csrf
                <button type="submit" class="btn btn-icon btn-secondary" title="Keluar" style="flex-shrink:0">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                </button>
            </form>
        </div>

        <x-database-status />
    </aside>
    <div class="sidebar-backdrop" aria-hidden="true"></div>

    {{-- ==================== MAIN CONTENT ==================== --}}
    <div class="main-content">

        {{-- Topbar --}}
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="btn btn-icon btn-secondary" id="sidebar-toggle" aria-controls="sidebar" aria-label="Buka navigasi">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>
                    </svg>
                </button>
                <nav class="breadcrumb">
                    <a href="{{ route('dashboard') }}" style="color: var(--text-muted)">Home</a>
                    @yield('breadcrumb')
                </nav>
            </div>
            <div class="topbar-right">
                <button type="button" class="theme-toggle" id="theme-toggle" aria-label="Aktifkan mode gelap" title="Mode tampilan">
                    <svg class="theme-icon-sun" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.65 17.65l1.42 1.42M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.65 6.35l1.42-1.42"/></svg>
                    <svg class="theme-icon-moon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                    <span class="theme-toggle-label">Mode gelap</span>
                </button>
                {{-- Notifikasi --}}
                <div class="dropdown" style="position:relative">
                    <button class="notif-btn" id="notif-btn" aria-label="Notifikasi">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                            <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                        </svg>
                        <span class="notif-count" id="notif-badge" style="display:none">0</span>
                    </button>

                    <div class="dropdown-menu" id="notif-menu" style="display:none; width:360px; right:0; left:auto; top:calc(100% + 8px); padding:0; border-radius:12px; box-shadow:0 10px 25px rgba(0,0,0,0.15); border:1px solid #e2e8f0; overflow:hidden; z-index:1100;">
                        <div class="notif-menu-header" style="padding:12px 16px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; align-items:center; justify-content:space-between;">
                            <div style="font-weight:700; font-size:0.875rem; color:var(--text-primary);">Pemberitahuan</div>
                            <button type="button" id="btn-mark-all-read" style="background:none; border:none; color:var(--brand-600); font-size:0.75rem; font-weight:600; cursor:pointer;">
                                Tandai semua dibaca
                            </button>
                        </div>

                        {{-- Chrome Notification Permission Banner --}}
                        <div id="chrome-notif-banner" class="chrome-notif-banner" style="padding:8px 12px; background:#eff6ff; border-bottom:1px solid #dbeafe; display:none; align-items:center; justify-content:space-between; font-size:0.75rem; color:#1e40af;">
                            <span>🔔 Aktifkan notifikasi desktop Chrome</span>
                            <button type="button" id="btn-enable-chrome-notif" style="background:#2563eb; color:#fff; border:none; padding:4px 8px; border-radius:4px; font-weight:600; cursor:pointer;">Aktifkan</button>
                        </div>

                        <div id="notif-list-container" style="max-height:350px; overflow-y:auto;">
                            <div style="padding:20px; text-align:center; color:#94a3b8; font-size:0.8rem">Memuat notifikasi...</div>
                        </div>
                    </div>
                </div>

                {{-- User Dropdown --}}
                <div class="dropdown">
                    <button class="btn btn-secondary btn-sm" id="user-menu-btn" style="gap: 8px;">
                        <img src="{{ auth()->user()->avatar_url }}" alt="" style="width:22px;height:22px;border-radius:50%;object-fit:cover">
                        {{ Str::limit(auth()->user()->name, 20) }}
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div class="dropdown-menu" id="user-menu" style="display:none">
                        <div style="padding: 12px 16px; border-bottom: 1px solid var(--border-subtle)">
                            <div style="font-weight:600; font-size:0.85rem">{{ auth()->user()->name }}</div>
                            <div style="font-size:0.75rem; color:var(--text-muted)">{{ auth()->user()->email }}</div>
                        </div>
                        <a href="#" class="dropdown-item">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                            Profil Saya
                        </a>
                        <hr class="dropdown-divider">
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="dropdown-item danger">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                                Keluar
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        {{-- Flash Messages --}}
        @if(session('success'))
        <div style="padding: 0 var(--space-8); padding-top: var(--space-4)">
            <div class="alert alert-success fade-in">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                {{ session('success') }}
            </div>
        </div>
        @endif

        @if(session('error'))
        <div style="padding: 0 var(--space-8); padding-top: var(--space-4)">
            <div class="alert alert-error fade-in">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                {{ session('error') }}
            </div>
        </div>
        @endif

        {{-- Page Content --}}
        <main class="page-content">
            @yield('content')
        </main>

    </div>
</div>

@livewireScripts
@stack('scripts')
<script>
    const storedTheme = localStorage.getItem('simpel-theme');
    if (storedTheme === 'dark' || (!storedTheme && window.matchMedia('(prefers-color-scheme: dark)').matches)) document.body.classList.add('dark-mode');
    const themeToggle = document.getElementById('theme-toggle');
    if (themeToggle) {
        const syncThemeLabel = () => {
            const dark = document.body.classList.contains('dark-mode');
            themeToggle.setAttribute('aria-label', dark ? 'Aktifkan mode terang' : 'Aktifkan mode gelap');
            themeToggle.title = dark ? 'Gunakan mode terang' : 'Gunakan mode gelap';
        };
        syncThemeLabel();
        themeToggle.addEventListener('click', () => {
            document.body.classList.toggle('dark-mode');
            localStorage.setItem('simpel-theme', document.body.classList.contains('dark-mode') ? 'dark' : 'light');
            syncThemeLabel();
        });
    }

    const toast = window.Swal ? Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 3600, timerProgressBar: true, background: '#ffffff', color: '#1e293b' }) : null;
    @if(session('success')) toast?.fire({ icon: 'success', title: @json(session('success')) }); @endif
    @if(session('error')) toast?.fire({ icon: 'error', title: @json(session('error')) }); @endif
    document.querySelectorAll('form[data-confirm]').forEach(form => form.addEventListener('submit', event => {
        if (form.dataset.confirmed === '1') return;
        event.preventDefault();
        // SweetAlert hides the application shell from assistive technology while
        // it is open. Move focus out of the shell first so the focused submit
        // button does not remain inside an aria-hidden ancestor.
        if (document.activeElement instanceof HTMLElement && form.contains(document.activeElement)) {
            document.activeElement.blur();
        }
        const proceed = () => { form.dataset.confirmed = '1'; form.submit(); };
        if (!window.Swal) { if (window.confirm(form.dataset.confirm)) proceed(); return; }
        Swal.fire({ icon: 'warning', title: 'Konfirmasi tindakan', text: form.dataset.confirm, showCancelButton: true, confirmButtonText: 'Lanjutkan', cancelButtonText: 'Batal', reverseButtons: true }).then(result => { if (result.isConfirmed) proceed(); });
    }));

    // User menu dropdown
    const menuBtn = document.getElementById('user-menu-btn');
    const menu = document.getElementById('user-menu');
    if (menuBtn && menu) {
        menuBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            if (notifMenu) notifMenu.style.display = 'none';
            menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
        });
        document.addEventListener('click', () => { menu.style.display = 'none'; });
    }

    const sidebar = document.getElementById('sidebar');
    const sidebarToggle = document.getElementById('sidebar-toggle');
    const sidebarBrand = sidebar.querySelector('.sidebar-brand');
    const toggleHome = sidebarToggle.parentElement;
    const content = document.querySelector('.main-content');
    const root = document.documentElement;
    const drawerViewport = window.matchMedia('(max-width: 1024px)');

    function syncNavigation() {
        const drawerOpen = drawerViewport.matches && root.classList.contains('sidebar-open');
        const toggleParent = drawerOpen ? sidebarBrand : toggleHome;
        if (sidebarToggle.parentElement !== toggleParent) toggleParent.prepend(sidebarToggle);
        const expanded = drawerViewport.matches ? drawerOpen : !root.classList.contains('sidebar-collapsed');
        sidebar.inert = drawerViewport.matches && !drawerOpen;
        content.inert = drawerOpen;
        sidebarToggle.setAttribute('aria-expanded', String(expanded));
        const label = drawerViewport.matches
            ? (drawerOpen ? 'Tutup navigasi' : 'Buka navigasi')
            : (expanded ? 'Ringkas navigasi' : 'Perluas navigasi');
        sidebarToggle.setAttribute('aria-label', label);
        sidebarToggle.title = label;
    }

    sidebar.querySelectorAll('.nav-item-label').forEach((label) => {
        label.closest('.nav-item').title = label.textContent.trim();
    });

    function closeDrawer() {
        root.classList.remove('sidebar-open');
        syncNavigation();
        sidebarToggle.focus();
    }

    sidebarToggle.addEventListener('click', () => {
        if (drawerViewport.matches) {
            root.classList.toggle('sidebar-open');
            syncNavigation();
            sidebarToggle.focus();
            return;
        }

        const collapsed = root.classList.toggle('sidebar-collapsed');
        try {
            localStorage.setItem('simpel.sidebar', collapsed ? 'collapsed' : 'expanded');
        } catch {}
        syncNavigation();
    });
    document.querySelector('.sidebar-backdrop').addEventListener('click', closeDrawer);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && root.classList.contains('sidebar-open')) closeDrawer();
    });
    drawerViewport.addEventListener('change', () => {
        const hadSidebarFocus = sidebar.contains(document.activeElement);
        root.classList.remove('sidebar-open');
        syncNavigation();
        if (hadSidebarFocus) sidebarToggle.focus();
    });
    syncNavigation();

    // ================= NOTIFICATION CENTER & WEBPUSH =================
    const notifBtn = document.getElementById('notif-btn');
    const notifMenu = document.getElementById('notif-menu');
    const notifBadge = document.getElementById('notif-badge');
    const notifContainer = document.getElementById('notif-list-container');
    const btnMarkAllRead = document.getElementById('btn-mark-all-read');
    const chromeNotifBanner = document.getElementById('chrome-notif-banner');
    const btnEnableChromeNotif = document.getElementById('btn-enable-chrome-notif');

    let knownUnreadIds = new Set();
    let initialLoadDone = false;
    let notifLastFetchedAt = 0;
    let notifFetchInProgress = false;
    const NOTIF_CACHE_MS = 30000;

    // Toggle Notif Dropdown
    if (notifBtn && notifMenu) {
        notifBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            if (menu) menu.style.display = 'none';
            notifMenu.style.display = notifMenu.style.display === 'none' ? 'block' : 'none';
            if (notifMenu.style.display === 'block') fetchNotifications();
        });
        document.addEventListener('click', (e) => {
            if (notifMenu && !notifMenu.contains(e.target) && !notifBtn.contains(e.target)) {
                notifMenu.style.display = 'none';
            }
        });
    }

    // Chrome Notification Permission Check
    if ('Notification' in window) {
        if (Notification.permission === 'default') {
            if (chromeNotifBanner) chromeNotifBanner.style.display = 'flex';
        }
        if (btnEnableChromeNotif) {
            btnEnableChromeNotif.addEventListener('click', () => {
                Notification.requestPermission().then((perm) => {
                    if (perm === 'granted' || perm === 'denied') {
                        if (chromeNotifBanner) chromeNotifBanner.style.display = 'none';
                    }
                });
            });
        }
    }

    // Fetch Notifications function
    function fetchNotifications(force = false) {
        const now = Date.now();
        if (!force && (notifFetchInProgress || now - notifLastFetchedAt < NOTIF_CACHE_MS)) return;
        notifFetchInProgress = true;
        fetch('/notifications', {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        })
        .then(res => res.json())
        .then(data => {
            // Endpoint notifikasi harus tetap aman saat respons kosong/tidak sesuai
            // format (mis. sesi habis atau server mengembalikan payload parsial).
            const items = Array.isArray(data?.notifications) ? data.notifications : [];
            updateBadge(data.unread_count);
            renderNotificationList(items);
            checkAndTriggerDesktopNotif(items);
        })
        .catch(err => console.error('Error fetching notifications:', err))
        .finally(() => {
            notifLastFetchedAt = Date.now();
            notifFetchInProgress = false;
        });
    }

    function updateBadge(count) {
        if (!notifBadge) return;
        if (count > 0) {
            notifBadge.innerText = count > 9 ? '9+' : count;
            notifBadge.style.display = 'inline-flex';
        } else {
            notifBadge.style.display = 'none';
        }
    }

    function renderNotificationList(items) {
        if (!notifContainer) return;
        if (!items || items.length === 0) {
            notifContainer.innerHTML = '<div style="padding:24px; text-align:center; color:#94a3b8; font-size:0.8rem">Tidak ada pemberitahuan baru.</div>';
            return;
        }

        const iconMap = {
            'diajukan': '📋',
            'revisi': '⚠️',
            'menunggu_ttd': '✍️',
            'ditandatangani': '🔏',
            'dipublikasikan': '🌐',
            'info': '🔔'
        };

        let html = '';
        items.forEach(item => {
            const isUnread = !item.read_at;
            const bg = isUnread ? '#f0f9ff' : '#ffffff';
            const icon = iconMap[item.type] || '🔔';

            html += `
                <div class="notification-row ${isUnread ? 'is-unread' : ''}" onclick="handleNotifClick('${item.id}', '${item.url}')">
                    <span style="font-size:1.2rem; line-height:1">${icon}</span>
                    <div style="flex:1;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:2px;">
                            <strong class="notification-title">${item.title}</strong>
                            <span class="notification-time">${item.created_at}</span>
                        </div>
                        <div class="notification-message">${item.message}</div>
                    </div>
                </div>
            `;
        });
        notifContainer.innerHTML = html;
    }

    function handleNotifClick(id, url) {
        fetch(`/notifications/${id}/read`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                'Accept': 'application/json'
            }
        })
        .then(() => {
            window.location.href = url;
        })
        .catch(() => {
            window.location.href = url;
        });
    }

    if (btnMarkAllRead) {
        btnMarkAllRead.addEventListener('click', () => {
            fetch('/notifications/read-all', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                    'Accept': 'application/json'
                }
            })
            .then(() => {
                fetchNotifications(true);
            });
        });
    }

    // Trigger Chrome Desktop Notification for new unread items
    function checkAndTriggerDesktopNotif(items) {
        if (!('Notification' in window) || Notification.permission !== 'granted') return;
        if (!Array.isArray(items)) return;

        items.forEach(item => {
            if (!item.read_at && !knownUnreadIds.has(item.id)) {
                knownUnreadIds.add(item.id);

                if (initialLoadDone) {
                    const notif = new Notification(item.title, {
                        body: item.message,
                        icon: '/favicon.ico',
                    });
                    notif.onclick = function() {
                        window.focus();
                        handleNotifClick(item.id, item.url);
                    };
                }
            }
        });
        initialLoadDone = true;
    }

    // Notifikasi dimuat on-demand saat menu dibuka. Tidak ada polling otomatis
    // agar setiap halaman tidak terus-menerus membebani server/database.

    // Form verifikasi dan editor dokumen bisa terbuka cukup lama tanpa request
    // lain ke Laravel. Perbarui sesi tiap lima menit selama tab terlihat agar
    // token CSRF tidak kedaluwarsa di tengah pekerjaan. Kegagalan jaringan tidak
    // dianggap logout; hanya respons redirect/unauthorized yang mengarahkan user
    // kembali ke login.
    const SESSION_KEEP_ALIVE_MS = 5 * 60 * 1000;
    const sessionKeepAliveUrl = @json(route('session.keep-alive'));

    function keepSessionAlive() {
        if (document.visibilityState !== 'visible') return;

        fetch(sessionKeepAliveUrl, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        }).then(response => {
            if (response.redirected) {
                // Request ini benar-benar di-redirect server (mis. ke halaman login);
                // response.url sudah menjadi tujuan yang tepat.
                window.location.assign(response.url);
            } else if (response.status === 401 || response.status === 419) {
                // Bukan redirect HTTP — response.url masih menunjuk ke endpoint
                // keep-alive itu sendiri. Muat ulang halaman saat ini supaya
                // middleware auth mengarahkan ke login dengan tujuan-setelah-login
                // yang benar (halaman ini), bukan endpoint JSON keep-alive.
                window.location.reload();
            }
        }).catch(() => {
            // Jangan mengeluarkan pengguna karena gangguan jaringan sementara.
        });
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') keepSessionAlive();
    });
    window.setInterval(keepSessionAlive, SESSION_KEEP_ALIVE_MS);
</script>
</body>
</html>
