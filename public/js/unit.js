let currentPage = 1;
let totalPages = 1;
let wilayahLoaded = false;
let searchTimer = null;
let latestRequestId = 0;
let authUserState = null;
let hasOpenPeriode = false;
let directoryPollTimer = null;

const TIPE_LABELS = {
    holding: 'Holding / Pusat',
    subholding: 'Subholding',
    anak_perusahaan: 'Anak Perusahaan',
    unit_induk: 'Unit Induk',
    unit_pelaksana: 'Unit Pelaksana',
    unit_layanan: 'Unit Layanan'
};

const WILAYAH_GROUPS = [
    { key: 'unit_induk', label: 'Unit Induk (UID / UIW / UIP)' },
    { key: 'subholding', label: 'Subholding PLN' },
    { key: 'anak_perusahaan', label: 'Anak Perusahaan' },
    { key: 'holding', label: 'Holding / Pusat' }
];

function escapeHtml(str) {
    if (!str && str !== 0) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function setupNavbarAndFooter() {
    const yearEl = document.getElementById('current-year');
    if (yearEl) yearEl.textContent = String(new Date().getFullYear());

    const navToggle = document.getElementById('navbar-toggle');
    const navDrawer = document.getElementById('mobile-menu-drawer');
    if (navToggle && navDrawer) {
        navToggle.addEventListener('click', () => {
            const expanded = navToggle.getAttribute('aria-expanded') === 'true';
            navToggle.setAttribute('aria-expanded', String(!expanded));
            navDrawer.classList.toggle('open');
        });

        document.addEventListener('click', (e) => {
            if (!navToggle.contains(e.target) && !navDrawer.contains(e.target)) {
                navDrawer.classList.remove('open');
                navToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    const navProfileBtn = document.getElementById('navProfileBtn');
    const profileDropdownCard = document.getElementById('profileDropdownCard');
    if (navProfileBtn && profileDropdownCard) {
        navProfileBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const expanded = navProfileBtn.getAttribute('aria-expanded') === 'true';
            navProfileBtn.setAttribute('aria-expanded', String(!expanded));
            profileDropdownCard.classList.toggle('show');
        });

        document.addEventListener('click', (e) => {
            if (!navProfileBtn.contains(e.target) && !profileDropdownCard.contains(e.target)) {
                profileDropdownCard.classList.remove('show');
                navProfileBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    const handleLogout = async () => {
        try {
            await fetch('/api/auth/logout.php', { method: 'POST', credentials: 'same-origin' });
        } catch (_) {}
        sessionStorage.clear();
        localStorage.clear();
        window.location.replace('/login.html');
    };

    document.getElementById('btnProfileLogout')?.addEventListener('click', handleLogout);
    document.getElementById('btnMobileLogout')?.addEventListener('click', handleLogout);
}

function fillProfileCard(user) {
    if (!user) return;
    const shortName = user.nama ? user.nama.split(' ')[0] : 'Mahasiswa';
    const initial = user.nama ? user.nama.charAt(0).toUpperCase() : 'M';

    const setText = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = val || '-';
    };

    setText('profileAvatarCircle', initial);
    setText('profileShortName', shortName);
    setText('profileCardAvatar', initial);
    setText('profileCardName', user.nama);
    setText('profileCardNim', user.nim);
    setText('profileCardJurusan', user.jurusan);
    setText('profileCardAngkatan', user.angkatan);
    setText('profileCardEmail', user.email);

    setText('mobileDrawerAvatar', initial);
    setText('mobileDrawerUserName', user.nama);
    setText('mobileDrawerUserMeta', (user.nim || '-') + (user.jurusan ? ` • ${user.jurusan}` : ''));
}

function getFilterValues() {
    return {
        search: (document.getElementById('search-unit')?.value || '').trim(),
        wilayah_id: document.getElementById('filter-wilayah')?.value || '',
        tipe: document.getElementById('filter-tipe')?.value || '',
        status_periode: document.getElementById('filter-status-periode')?.value || 'all'
    };
}

function updateResetButtonState() {
    const f = getFilterValues();
    const hasFilter = Boolean(f.search || f.wilayah_id || f.tipe || (f.status_periode && f.status_periode !== 'all'));
    const btnReset = document.getElementById('btn-reset-filter');
    if (btnReset) btnReset.disabled = !hasFilter;
}

function populateWilayahDropdown(options) {
    const selectEl = document.getElementById('filter-wilayah');
    if (!selectEl || !Array.isArray(options)) return;

    const currentVal = selectEl.value;
    let html = '<option value="">Semua Wilayah / Unit Induk</option>';

    WILAYAH_GROUPS.forEach(group => {
        const items = options.filter(o => o.tipe === group.key);
        if (!items.length) return;
        html += `<optgroup label="${escapeHtml(group.label)}">`;
        items.forEach(item => {
            const label = item.singkatan ? `${item.nama} (${item.singkatan})` : item.nama;
            html += `<option value="${item.id}">${escapeHtml(label)}</option>`;
        });
        html += '</optgroup>';
    });

    selectEl.innerHTML = html;
    if (currentVal) selectEl.value = currentVal;
    wilayahLoaded = true;
}

function renderPeriodeBanner(periodeAktif) {
    const banner = document.getElementById('unit-periode-banner');
    const pageSubtitle = document.getElementById('unit-page-subtitle');
    const statusFilterEl = document.getElementById('filter-status-periode');
    if (!banner) return;

    if (periodeAktif) {
        if (pageSubtitle) {
            pageSubtitle.textContent = `Daftar kantor PT PLN (Persero) beserta status penerimaan pada ${periodeAktif.nama}.`;
        }
        if (statusFilterEl) statusFilterEl.disabled = false;

        const canRegister = authUserState && !authUserState.sudah_mendaftar && authUserState.is_eligible_pendaftaran_aktif !== false;
        const mhsProdi = authUserState?.user?.jurusan ? ` untuk Program Studi <strong>${escapeHtml(authUserState.user.jurusan)}</strong>` : '';
        banner.innerHTML = `
            <div style="flex: 1; min-width: 240px;">
                <div style="font-size: 0.9rem; font-weight: 700; color: #0B192C;">Periode Aktif: ${escapeHtml(periodeAktif.nama)}</div>
                <p style="margin: 3px 0 0; font-size: 0.825rem; color: #475569; line-height: 1.45;">
                    Sisa kuota ditampilkan secara live${mhsProdi} dan disinkronkan otomatis setiap 10 detik, mengikuti kondisi di halaman pendaftaran.
                </p>
            </div>
            ${canRegister ? '<a href="/daftar.html" class="btn-cta-daftar">Lanjut ke Pendaftaran &rarr;</a>' : ''}
        `;
        banner.classList.remove('hidden');
    } else {
        if (pageSubtitle) {
            pageSubtitle.textContent = 'Direktori master kantor dan unit pelaksana PT PLN (Persero) seluruh Indonesia.';
        }
        if (statusFilterEl) {
            statusFilterEl.value = 'all';
            statusFilterEl.disabled = true;
        }
        banner.innerHTML = `
            <div style="flex: 1;">
                <div style="font-size: 0.9rem; font-weight: 700; color: #0B192C;">Belum Ada Periode Pendaftaran Aktif</div>
                <p style="margin: 3px 0 0; font-size: 0.825rem; color: #475569; line-height: 1.45;">
                    Saat ini belum ada gelombang pendaftaran yang dibuka. Anda tetap dapat menelusuri seluruh direktori kantor dan wilayah kerja PLN di bawah ini.
                </p>
            </div>
        `;
        banner.classList.remove('hidden');
    }
}

function renderKuotaCell(u) {
    const statusKuota = u.status_kuota || u.status_periode || 'tidak_menerima';

    if (statusKuota === 'belum_ada_periode') {
        return '<div style="text-align: right;"><span class="badge-result netral">Belum Ada Periode</span></div>';
    }

    const sisaEfektif = parseInt(u.sisa_kuota_efektif, 10) || 0;
    const totalEfektif = parseInt(u.total_kuota_efektif, 10) || 0;
    const unitMenerima = u.unit_menerima !== false;

    if (statusKuota === 'tersedia') {
        return `
            <div style="text-align: right;">
                <span class="tabular-nums" style="font-weight: 700; color: #047857; font-family: var(--font-mono, monospace); font-size: 0.95rem;">
                    ${String(sisaEfektif).padStart(2, '0')} / ${String(totalEfektif).padStart(2, '0')}
                </span>
                <div style="font-size: 0.7rem; color: #047857; font-weight: 600; margin-top: 1px;">Tersedia</div>
            </div>
        `;
    }

    if (statusKuota === 'ditolak_sebelumnya' || u.is_rejected_before) {
        const sisaText = u.is_prodi_luar ? '-' : String(sisaEfektif).padStart(2, '0');
        return `
            <div style="text-align: right;">
                <span class="tabular-nums" style="font-weight: 700; color: #64748b; font-family: var(--font-mono, monospace); font-size: 0.95rem;">
                    ${sisaText} / ${String(totalEfektif).padStart(2, '0')}
                </span>
                <div style="font-size: 0.7rem; color: #991b1b; font-weight: 600; margin-top: 1px;">Ditolak Sebelumnya</div>
            </div>
        `;
    }

    if (statusKuota === 'tidak_menerima' || !unitMenerima) {
        return `
            <div style="text-align: right;">
                <span class="tabular-nums" style="font-weight: 700; color: #64748b; font-family: var(--font-mono, monospace); font-size: 0.9rem;">00 / 00</span>
                <div style="font-size: 0.7rem; color: #64748b; font-weight: 600; margin-top: 1px;">Tidak Menerima Magang</div>
            </div>
        `;
    }

    if (statusKuota === 'penuh') {
        return `
            <div style="text-align: right;">
                <span class="tabular-nums" style="font-weight: 700; color: #991b1b; font-family: var(--font-mono, monospace); font-size: 0.95rem;">
                    00 / ${String(totalEfektif).padStart(2, '0')}
                </span>
                <div style="font-size: 0.7rem; color: #991b1b; font-weight: 600; margin-top: 1px;">Kuota Penuh</div>
            </div>
        `;
    }

    return `
        <div style="text-align: right;">
            <span class="tabular-nums" style="font-weight: 700; color: #64748b; font-family: var(--font-mono, monospace); font-size: 0.95rem;">
                - / ${String(totalEfektif).padStart(2, '0')}
            </span>
            <div style="font-size: 0.7rem; color: #64748b; font-weight: 500; margin-top: 1px;">Prodi Tidak Buka</div>
        </div>
    `;
}

function formatEstimasiJarak(km) {
    if (km === null || km === undefined || Number.isNaN(Number(km))) return null;
    const val = Number(km);
    if (val < 2) return '< 2 km';
    return `~${Math.round(val)} km`;
}

function renderJarakCell(u, hasDomisili) {
    if (!hasDomisili) {
        return '<span class="unit-jarak-empty">-</span>';
    }
    const label = formatEstimasiJarak(u.jarak_km);
    if (!label) {
        return '<span class="unit-jarak-empty">-</span>';
    }
    return `<span class="unit-jarak-val tabular-nums">${label}</span>`;
}

function renderTableRows(rows, hasDomisili = false) {
    const tbody = document.getElementById('tbody-unit-directory');
    if (!tbody) return;

    if (!rows.length) {
        tbody.innerHTML = `
            <tr class="state-row">
                <td colspan="5" style="text-align: center; padding: 36px 20px; color: #475569;">
                    <div style="font-weight: 700; color: #0B192C; margin-bottom: 4px;">Tidak ada unit PLN yang sesuai filter</div>
                    <div style="font-size: 0.84rem; color: #64748b; margin-bottom: 12px;">Coba ubah kata kunci pencarian atau reset filter wilayah dan hierarki.</div>
                    <button type="button" class="btn-reset-filter" id="btn-empty-reset">Reset Semua Filter</button>
                </td>
            </tr>
        `;
        document.getElementById('btn-empty-reset')?.addEventListener('click', resetAllFilters);
        return;
    }

    tbody.innerHTML = rows.map(u => {
        const tipeLabel = TIPE_LABELS[u.tipe] || u.tipe || '-';
        const parentHtml = u.parent_nama
            ? `<div class="unit-parent-name">${escapeHtml(u.parent_nama)}</div>`
              + (u.naungan_nama ? `<div class="unit-naungan-sub">${escapeHtml(u.naungan_nama)}</div>` : '')
            : '<span style="color: #64748b;">Kantor Pusat / Mandiri</span>';

        return `
            <tr>
                <td data-label="Unit Kantor">
                    <div class="history-cell-value">
                        <div class="unit-name-main">${escapeHtml(u.nama)}</div>
                        <div class="unit-meta-row">
                            <span class="badge-hierarki">${escapeHtml(tipeLabel)}</span>
                            ${u.singkatan ? `<span class="unit-singkatan">${escapeHtml(u.singkatan)}</span>` : ''}
                        </div>
                    </div>
                </td>
                <td data-label="Induk / Parent">
                    <div class="history-cell-value">${parentHtml}</div>
                </td>
                <td data-label="Alamat">
                    <div class="history-cell-value">
                        <div class="unit-alamat-text">${escapeHtml(u.alamat || 'Alamat belum tercatat')}</div>
                    </div>
                </td>
                <td data-label="Estimasi Jarak">
                    <div class="history-cell-value">${renderJarakCell(u, hasDomisili)}</div>
                </td>
                <td data-label="Sisa Kuota">
                    <div class="history-cell-value">${renderKuotaCell(u)}</div>
                </td>
            </tr>
        `;
    }).join('');
}

function startDirectoryPolling() {
    stopDirectoryPolling();
    if (!hasOpenPeriode) return;
    directoryPollTimer = setInterval(() => {
        if (hasOpenPeriode && !document.hidden) {
            loadDirectory(currentPage, false, true);
        }
    }, 10000);
}

function stopDirectoryPolling() {
    if (directoryPollTimer) {
        clearInterval(directoryPollTimer);
        directoryPollTimer = null;
    }
}

async function loadDirectory(page = 1, shouldScroll = false, isSilent = false) {
    currentPage = page;
    const reqId = ++latestRequestId;
    updateResetButtonState();

    const tbody = document.getElementById('tbody-unit-directory');
    if (tbody && !isSilent) {
        tbody.innerHTML = '<tr class="state-row"><td colspan="5" style="text-align: center; color: #64748b; padding: 36px 16px;">Memuat data unit PLN...</td></tr>';
    }

    const f = getFilterValues();
    const qs = new URLSearchParams({
        page: String(page),
        per_page: '20',
        include_wilayah: wilayahLoaded ? '0' : '1'
    });
    if (f.search) qs.set('search', f.search);
    if (f.wilayah_id) qs.set('wilayah_id', f.wilayah_id);
    if (f.tipe) qs.set('tipe', f.tipe);
    if (f.status_periode && f.status_periode !== 'all') qs.set('status_periode', f.status_periode);

    try {
        const res = await fetch(`/api/unit/direktori.php?${qs.toString()}`);
        if (res.status === 401) {
            window.location.replace('/login.html?return_to=' + encodeURIComponent(window.location.pathname + window.location.search));
            return;
        }
        const json = await res.json();
        if (reqId !== latestRequestId) return;

        if (!res.ok || !json.ok) {
            throw new Error(json.error || 'Gagal memuat direktori unit PLN.');
        }

        const prevOpenPeriode = hasOpenPeriode;
        hasOpenPeriode = Boolean(json.periode_aktif);

        if (!wilayahLoaded && Array.isArray(json.wilayah_options)) {
            populateWilayahDropdown(json.wilayah_options);
            renderPeriodeBanner(json.periode_aktif);
        } else if (prevOpenPeriode !== hasOpenPeriode) {
            renderPeriodeBanner(json.periode_aktif);
        }

        if (hasOpenPeriode && !directoryPollTimer) {
            startDirectoryPolling();
        } else if (!hasOpenPeriode && directoryPollTimer) {
            stopDirectoryPolling();
        }

        const hasDomisili = Boolean(json.has_domisili);
        const domisiliCta = document.getElementById('domisili-cta-wrap');
        if (domisiliCta) {
            domisiliCta.classList.toggle('hidden', hasDomisili);
        }

        const rows = json.data || [];
        renderTableRows(rows, hasDomisili);

        const pag = json.pagination || { page: 1, per_page: 20, total_items: 0, total_pages: 1 };
        totalPages = pag.total_pages || 1;
        const start = pag.total_items === 0 ? 0 : (pag.page - 1) * pag.per_page + 1;
        const end = Math.min(pag.page * pag.per_page, pag.total_items);

        const subtitleEl = document.getElementById('directory-subtitle');
        if (subtitleEl) {
            if (pag.total_items === 0) {
                subtitleEl.textContent = 'Tidak ada unit yang cocok dengan filter saat ini.';
            } else {
                const sortNote = hasDomisili
                    ? ' • Diurutkan dari unit tersedia & jarak terdekat'
                    : (hasOpenPeriode ? ' • Diurutkan dari unit tersedia' : '');
                subtitleEl.textContent = `Menampilkan ${start}-${end} dari ${pag.total_items.toLocaleString('id-ID')} kantor PLN${sortNote}`;
            }
        }

        const pageInfoEl = document.getElementById('directory-page-info');
        const pageIndEl = document.getElementById('directory-page-indicator');
        const btnPrev = document.getElementById('btn-dir-prev');
        const btnNext = document.getElementById('btn-dir-next');

        if (pageInfoEl) {
            pageInfoEl.textContent = pag.total_items === 0
                ? 'Menampilkan 0 unit'
                : `Menampilkan ${start}-${end} dari ${pag.total_items.toLocaleString('id-ID')} unit`;
        }
        if (pageIndEl) pageIndEl.textContent = `Hal ${pag.page} / ${totalPages}`;
        if (btnPrev) btnPrev.disabled = pag.page <= 1;
        if (btnNext) btnNext.disabled = pag.page >= totalPages;

        if (shouldScroll) {
            document.getElementById('unit-directory-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    } catch (err) {
        if (reqId !== latestRequestId || isSilent) return;
        if (tbody) {
            tbody.innerHTML = `
                <tr class="state-row">
                    <td colspan="5" style="text-align: center; padding: 36px 20px; color: #991b1b;">
                        <div style="font-weight: 700; margin-bottom: 6px;">${escapeHtml(err.message || 'Gagal memuat data.')}</div>
                        <button type="button" class="btn-reset-filter" id="btn-retry-dir">Muat Ulang</button>
                    </td>
                </tr>
            `;
            document.getElementById('btn-retry-dir')?.addEventListener('click', () => loadDirectory(currentPage));
        }
    }
}

function resetAllFilters() {
    const searchEl = document.getElementById('search-unit');
    const wilEl = document.getElementById('filter-wilayah');
    const tipeEl = document.getElementById('filter-tipe');
    const stEl = document.getElementById('filter-status-periode');

    if (searchEl) searchEl.value = '';
    if (wilEl) wilEl.value = '';
    if (tipeEl) tipeEl.value = '';
    if (stEl) stEl.value = 'all';

    loadDirectory(1);
}

function bindFilterEvents() {
    document.getElementById('search-unit')?.addEventListener('input', () => {
        updateResetButtonState();
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => loadDirectory(1), 350);
    });

    document.getElementById('filter-wilayah')?.addEventListener('change', () => loadDirectory(1));
    document.getElementById('filter-tipe')?.addEventListener('change', () => loadDirectory(1));
    document.getElementById('filter-status-periode')?.addEventListener('change', () => loadDirectory(1));
    document.getElementById('btn-reset-filter')?.addEventListener('click', resetAllFilters);

    document.getElementById('btn-dir-prev')?.addEventListener('click', () => {
        if (currentPage > 1) loadDirectory(currentPage - 1, true);
    });
    document.getElementById('btn-dir-next')?.addEventListener('click', () => {
        if (currentPage < totalPages) loadDirectory(currentPage + 1, true);
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && hasOpenPeriode) {
            loadDirectory(currentPage, false, true);
        }
    });
}

document.addEventListener('DOMContentLoaded', async () => {
    setupNavbarAndFooter();
    bindFilterEvents();

    const returnUrl = window.location.pathname + window.location.search;
    try {
        const authRes = await fetch('/api/auth/status.php');
        if (!authRes.ok) {
            window.location.replace('/login.html?return_to=' + encodeURIComponent(returnUrl));
            return;
        }
        const authData = await authRes.json();
        if (!authData || !authData.authenticated) {
            window.location.replace('/login.html?return_to=' + encodeURIComponent(returnUrl));
            return;
        }
        if (authData.role === 'admin') {
            const target = authData.redirect_to || (authData.admin_role === 'admin_perusahaan' ? '/perusahaan/index.html' : '/admin/index.html');
            window.location.replace(target);
            return;
        }

        authUserState = authData;
        fillProfileCard(authData.user);
        await loadDirectory(1);
    } catch (_) {
        window.location.replace('/login.html?return_to=' + encodeURIComponent(returnUrl));
    }
});
