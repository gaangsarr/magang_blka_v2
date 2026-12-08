/**
 * public/js/student-shell.js
 * Komponen Shell Terpadu Portal Mahasiswa (Sidebar Light Desktop + Topbar + Slide-Out Drawer Tablet/Mobile)
 * plus sinkronisasi profil, badge notifikasi belum dibaca, dan Banner Penting.
 */
(function () {
    'use strict';

    const NAV_ITEMS = [
        {
            id: 'dashboard',
            label: 'Dashboard',
            href: '/dashboard.html',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>',
        },
        {
            id: 'profil',
            label: 'Profil & Berkas',
            href: '/profil.html',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
        },
        {
            id: 'unit',
            label: 'Unit PLN',
            href: '/unit.html',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="16" height="20" x="4" y="2" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/></svg>',
        },
        {
            id: 'daftar',
            label: 'Pendaftaran',
            href: '/daftar.html',
            badgeId: 'spSidebarDaftarBadge',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>',
        },
        {
            id: 'pengajuan',
            label: 'Pengajuan Mandiri',
            href: '/pengajuan.html',
            badgeId: 'spSidebarPengajuanBadge',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="m9 14 2 2 4-4"/></svg>',
        },
        {
            id: 'status',
            label: 'Riwayat',
            href: '/status.html',
            badgeId: 'spSidebarStatusBadge',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        },
        {
            id: 'notifikasi',
            label: 'Notifikasi',
            href: '/notifikasi.html',
            badgeId: 'spSidebarNotifBadge',
            icon: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
        },
    ];

    let cachedCsrf = '';
    let latestStatusMeta = null;

    function getSeenHasilStorageKey(nim) {
        return `sp_seen_hasil_${nim || 'mhs'}`;
    }

    function markHasilAsSeen(meta = latestStatusMeta) {
        if (!meta || !meta.pengumuman_hasil_key) return;
        const nim = meta.user?.nim || 'mhs';
        try {
            localStorage.setItem(getSeenHasilStorageKey(nim), String(meta.pengumuman_hasil_key));
        } catch (_) {}
        const statusBadge = document.getElementById('spSidebarStatusBadge');
        if (statusBadge) {
            statusBadge.textContent = '';
            statusBadge.className = 'sp-nav-badge hidden';
        }
    }

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function detectActivePage() {
        const p = window.location.pathname.toLowerCase();
        if (p.includes('dashboard')) return 'dashboard';
        if (p.includes('profil')) return 'profil';
        if (p.includes('unit')) return 'unit';
        if (p.includes('daftar')) return 'daftar';
        if (p.includes('pengajuan')) return 'pengajuan';
        if (p.includes('status')) return 'status';
        if (p.includes('notifikasi')) return 'notifikasi';
        return 'dashboard';
    }

    function formatBadge(count) {
        const n = parseInt(count, 10) || 0;
        if (n <= 0) return '';
        return n > 99 ? '99+' : String(n);
    }

    async function doLogout() {
        try {
            await fetch('/api/auth/logout.php', { method: 'POST', credentials: 'same-origin' });
        } catch (_) {}
        sessionStorage.clear();
        localStorage.clear();
        window.location.replace('/login.html');
    }

    function renderShell() {
        const sidebarEl = document.getElementById('student-sidebar');
        const topbarEl = document.getElementById('student-topbar');
        if (!sidebarEl || !topbarEl) return;

        const activeId = detectActivePage();
        const pageTitle = document.body.getAttribute('data-page-title') || 'Portal Mahasiswa';
        const pageSub = document.body.getAttribute('data-page-subtitle') || 'Sistem Informasi Magang ITPLN x PT PLN (Persero)';

        // 1. Sidebar markup
        sidebarEl.innerHTML = `
            <div class="sp-sidebar-header">
                <a href="/dashboard.html" class="sp-brand-link">
                    <img src="/assets/img/logo_itpln.png" alt="Logo ITPLN" class="sp-brand-logo">
                    <div class="sp-brand-text">
                        <span class="sp-brand-name">INTERN ITPLN</span>
                        <span class="sp-brand-sub">Portal Mahasiswa</span>
                    </div>
                </a>
                <button type="button" class="sp-drawer-close" id="spDrawerClose" aria-label="Tutup Menu Navigasi">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
                    </svg>
                </button>
            </div>

            <nav class="sp-sidebar-nav" aria-label="Navigasi Portal Mahasiswa">
                <div>
                    <div class="sp-nav-group-label">Menu Utama</div>
                    <ul class="sp-nav-list">
                        ${NAV_ITEMS.map((item) => {
                            const active = item.id === activeId;
                            const badge = item.badgeId
                                ? `<span class="sp-nav-badge hidden tabular-nums" id="${item.badgeId}"></span>`
                                : '';
                            return `
                                <li>
                                    <a href="${item.href}" class="sp-nav-item ${active ? 'active' : ''}" ${active ? 'aria-current="page"' : ''}>
                                        <span class="sp-nav-item-left">
                                            ${item.icon}
                                            <span>${item.label}</span>
                                        </span>
                                        ${badge}
                                    </a>
                                </li>
                            `;
                        }).join('')}
                    </ul>
                </div>
            </nav>

            <div class="sp-sidebar-footer">
                <a href="/profil.html" class="sp-user-mini" title="Buka Profil &amp; Berkas">
                    <div class="sp-user-avatar" id="spSidebarAvatar">M</div>
                    <div class="sp-user-meta">
                        <div class="sp-user-name" id="spSidebarUserName">Mahasiswa</div>
                        <div class="sp-user-nim tabular-nums" id="spSidebarUserNim">-</div>
                    </div>
                </a>
                <button type="button" class="sp-btn-logout" id="spSidebarLogout">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    <span>Keluar (Logout)</span>
                </button>
            </div>
        `;

        // 2. Topbar markup
        topbarEl.innerHTML = `
            <div class="sp-topbar-left">
                <button type="button" class="sp-menu-btn" id="spMenuToggle" aria-label="Buka Menu Navigasi" aria-expanded="false" aria-controls="student-sidebar">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/>
                    </svg>
                    <span>Menu</span>
                </button>

                <div class="sp-topbar-title-wrap">
                    <h1 class="sp-topbar-title">${escapeHtml(pageTitle)}</h1>
                    <p class="sp-topbar-sub">${escapeHtml(pageSub)}</p>
                </div>
            </div>

            <div class="sp-topbar-right">
                <a href="/notifikasi.html" class="sp-bell-btn ${activeId === 'notifikasi' ? 'active' : ''}" id="spTopbarNotifBtn" aria-label="Notifikasi Mahasiswa" title="Notifikasi &amp; Pengumuman" ${activeId === 'notifikasi' ? 'aria-current="page"' : ''}>
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>
                    </svg>
                    <span class="nav-notif-badge hidden tabular-nums" id="spTopbarNotifBadge">0</span>
                </a>

                <a href="/profil.html" class="sp-topbar-profile-pill" title="Kelola Profil &amp; Berkas">
                    <span class="sp-topbar-avatar" id="spTopbarAvatar">M</span>
                    <span id="spTopbarShortName">Mahasiswa</span>
                </a>
            </div>

            <a href="/dashboard.html" class="sp-topbar-brand-mobile">
                <img src="/assets/img/logo_itpln.png" alt="Logo ITPLN" width="28" height="28" style="object-fit:contain;">
                <span>INTERN ITPLN</span>
            </a>
        `;

        // 3. Backdrop drawer
        let backdrop = document.getElementById('spDrawerBackdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.id = 'spDrawerBackdrop';
            backdrop.className = 'sp-backdrop';
            document.body.appendChild(backdrop);
        }

        // Drawer open/close handlers
        const menuBtn = document.getElementById('spMenuToggle');
        const closeBtn = document.getElementById('spDrawerClose');

        const openDrawer = () => {
            sidebarEl.classList.add('open');
            backdrop.classList.add('open');
            document.body.classList.add('sp-drawer-open');
            if (menuBtn) menuBtn.setAttribute('aria-expanded', 'true');
        };

        const closeDrawer = () => {
            sidebarEl.classList.remove('open');
            backdrop.classList.remove('open');
            document.body.classList.remove('sp-drawer-open');
            if (menuBtn) menuBtn.setAttribute('aria-expanded', 'false');
        };

        if (menuBtn) {
            menuBtn.addEventListener('click', () => {
                if (sidebarEl.classList.contains('open')) closeDrawer();
                else openDrawer();
            });
        }
        if (closeBtn) closeBtn.addEventListener('click', closeDrawer);
        backdrop.addEventListener('click', closeDrawer);
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && sidebarEl.classList.contains('open')) {
                closeDrawer();
            }
        });

        const logoutBtn = document.getElementById('spSidebarLogout');
        if (logoutBtn) logoutBtn.addEventListener('click', doLogout);

        const yearEl = document.getElementById('sp-footer-year');
        if (yearEl) yearEl.textContent = String(new Date().getFullYear());
    }

    function applyUserProfile(user) {
        if (!user) return;
        const nama = user.nama || 'Mahasiswa';
        const initial = nama.trim().charAt(0).toUpperCase() || 'M';
        const shortName = nama.trim().split(' ')[0] || 'Mahasiswa';

        const setTxt = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = val;
        };

        setTxt('spSidebarAvatar', initial);
        setTxt('spSidebarUserName', nama);
        setTxt('spSidebarUserNim', user.nim ? `${user.nim}` : (user.email || '-'));
        setTxt('spTopbarAvatar', initial);
        setTxt('spTopbarShortName', shortName);
    }

    function updateBadges(unreadCount) {
        const text = formatBadge(unreadCount);
        ['spTopbarNotifBadge', 'spSidebarNotifBadge'].forEach((id) => {
            const el = document.getElementById(id);
            if (!el) return;
            if (text) {
                el.textContent = text;
                el.classList.remove('hidden');
            } else {
                el.textContent = '0';
                el.classList.add('hidden');
            }
        });
    }

    function renderUrgentBanner(banner, extraCount) {
        const existing = document.getElementById('notifUrgentBanner');
        const onNotifPage = detectActivePage() === 'notifikasi';
        if (onNotifPage || !banner) {
            if (existing) existing.remove();
            return;
        }

        const topbarEl = document.getElementById('student-topbar');
        if (!topbarEl) return;

        let container = existing;
        if (!container) {
            container = document.createElement('div');
            container.id = 'notifUrgentBanner';
            container.className = 'notif-urgent-banner';
            container.setAttribute('role', 'region');
            container.setAttribute('aria-label', 'Pengumuman Penting');
            topbarEl.insertAdjacentElement('afterend', container);
        }

        const extraNote = extraCount > 0
            ? ` <span class="notif-urgent-extra">(+${extraCount} pengumuman penting lainnya)</span>`
            : '';

        container.innerHTML = `
            <div class="notif-urgent-inner">
                <div class="notif-urgent-body">
                    <span class="notif-urgent-tag">Penting</span>
                    <div class="notif-urgent-text">
                        <strong>${escapeHtml(banner.judul)}</strong>${extraNote}
                        <span class="notif-urgent-snippet">${escapeHtml(banner.ringkasan || '')}</span>
                    </div>
                </div>
                <div class="notif-urgent-actions">
                    <a href="/notifikasi.html?focus=${encodeURIComponent(banner.id)}" class="notif-urgent-cta">Baca Pengumuman</a>
                    <button type="button" class="notif-urgent-close" id="btnDismissUrgentBanner" aria-label="Tandai pengumuman penting sudah dibaca" title="Tutup & tandai dibaca">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
                        </svg>
                    </button>
                </div>
            </div>
        `;

        const closeBtn = document.getElementById('btnDismissUrgentBanner');
        if (closeBtn) {
            closeBtn.addEventListener('click', async () => {
                closeBtn.disabled = true;
                try {
                    const res = await fetch('/api/mahasiswa/notifikasi/mark_read.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': cachedCsrf,
                        },
                        body: JSON.stringify({ id: banner.id }),
                    });
                    if (res.ok) {
                        const data = await res.json();
                        if (data.ok) {
                            updateBadges(data.unread_count || 0);
                            renderUrgentBanner(data.urgent_banner || null, data.urgent_extra_count || 0);
                            return;
                        }
                    }
                } catch (_) {}
                container.remove();
            });
        }
    }

    async function fetchNotifSummary() {
        try {
            const res = await fetch('/api/mahasiswa/notifikasi/summary.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!res.ok) return;
            const data = await res.json();
            if (!data.ok) return;

            if (data.csrf_token) cachedCsrf = data.csrf_token;
            updateBadges(data.unread_count || 0);
            renderUrgentBanner(data.urgent_banner || null, data.urgent_extra_count || 0);
        } catch (_) {}
    }

    function updatePortalStatusBadges(statusData) {
        if (!statusData) return;

        // Badge di menu Pendaftaran: tampil "Buka" (atau "Ulang" bila bisa daftar ulang) saat periode dibuka & eligible & belum daftar
        const daftarBadge = document.getElementById('spSidebarDaftarBadge');
        if (daftarBadge) {
            const canRegister = statusData.ada_periode_dibuka === true
                && statusData.is_eligible_pendaftaran_aktif !== false
                && statusData.sudah_mendaftar !== true;

            if (canRegister) {
                if (statusData.bisa_daftar_ulang === true) {
                    daftarBadge.textContent = 'Ulang';
                    daftarBadge.className = 'sp-nav-badge badge-warn';
                } else {
                    daftarBadge.textContent = 'Buka';
                    daftarBadge.className = 'sp-nav-badge badge-open';
                }
            } else {
                daftarBadge.textContent = '';
                daftarBadge.className = 'sp-nav-badge hidden';
            }
        }

        // Badge di menu Pengajuan Mandiri: tampil "Buka" (atau "Ulang") saat periode dibuka, eligible, fitur pengajuan aktif, & belum terdaftar aktif
        const pengajuanBadge = document.getElementById('spSidebarPengajuanBadge');
        if (pengajuanBadge) {
            const canSubmitPengajuan = statusData.ada_periode_dibuka === true
                && statusData.is_eligible_pendaftaran_aktif !== false
                && statusData.sudah_mendaftar !== true
                && statusData.pengajuan_aktif !== false;

            if (canSubmitPengajuan) {
                if (statusData.bisa_daftar_ulang === true) {
                    pengajuanBadge.textContent = 'Ulang';
                    pengajuanBadge.className = 'sp-nav-badge badge-warn';
                } else {
                    pengajuanBadge.textContent = 'Buka';
                    pengajuanBadge.className = 'sp-nav-badge badge-open';
                }
            } else {
                pengajuanBadge.textContent = '';
                pengajuanBadge.className = 'sp-nav-badge hidden';
            }
        }

        // Badge di menu Riwayat & Pengumuman: tampil "Hasil" / "Info" sampai mahasiswa membuka halaman Riwayat & Pengumuman / Lihat Hasil
        const statusBadge = document.getElementById('spSidebarStatusBadge');
        if (statusBadge) {
            const hasilKey = statusData.pengumuman_hasil_key ? String(statusData.pengumuman_hasil_key) : '';
            const nim = statusData.user?.nim || 'mhs';

            if (statusData.ada_pengumuman_hasil === true && hasilKey) {
                if (detectActivePage() === 'status') {
                    markHasilAsSeen(statusData);
                    return;
                }
                let seenKey = '';
                try {
                    seenKey = localStorage.getItem(getSeenHasilStorageKey(nim)) || '';
                } catch (_) {}

                if (seenKey === hasilKey) {
                    statusBadge.textContent = '';
                    statusBadge.className = 'sp-nav-badge hidden';
                } else if (statusData.is_ditolak_periode_aktif === true) {
                    statusBadge.textContent = 'Info';
                    statusBadge.className = 'sp-nav-badge';
                } else {
                    statusBadge.textContent = 'Hasil';
                    statusBadge.className = 'sp-nav-badge badge-info';
                }
            } else {
                statusBadge.textContent = '';
                statusBadge.className = 'sp-nav-badge hidden';
            }
        }
    }

    async function fetchStudentIdentity() {
        try {
            const res = await fetch('/api/auth/status.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!res.ok) return;
            const data = await res.json();
            if (!data.authenticated) {
                const ret = encodeURIComponent(window.location.pathname + window.location.search);
                window.location.replace(`/login.html?return_to=${ret}`);
                return;
            }
            if (data.role === 'admin') {
                window.location.replace(data.redirect_to || '/admin/index.html');
                return;
            }
            latestStatusMeta = data;
            if (data.csrf_token) cachedCsrf = data.csrf_token;
            if (data.user) applyUserProfile(data.user);
            updatePortalStatusBadges(data);
        } catch (_) {}
    }

    window.StudentShell = {
        setProfile: applyUserProfile,
        refreshIdentity: fetchStudentIdentity,
        markHasilSeen: function () {
            markHasilAsSeen(latestStatusMeta);
        },
        refreshNotif: function (summary) {
            if (summary && typeof summary.unread_count !== 'undefined') {
                updateBadges(summary.unread_count);
                if ('urgent_banner' in summary) {
                    renderUrgentBanner(summary.urgent_banner || null, summary.urgent_extra_count || 0);
                }
                return;
            }
            fetchNotifSummary();
        },
        logout: doLogout,
    };

    // Kompatibilitas dengan notifikasi.js yang memanggil window.refreshNotifNav
    window.refreshNotifNav = window.StudentShell.refreshNotif;

    function boot() {
        renderShell();
        fetchStudentIdentity();
        fetchNotifSummary();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
