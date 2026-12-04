/**
 * public/js/notifikasi.js
 * Halaman Pusat Notifikasi & Pengumuman Mahasiswa (/notifikasi.html)
 */

const state = {
    kategori: 'all',
    onlyUnread: false,
    search: '',
    page: 1,
    totalPages: 1,
    csrfToken: '',
    unreadCount: 0,
    focusId: 0,
    items: [],
};

let searchTimer = null;
let currentRequestId = 0;

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function formatDateWib(raw) {
    if (!raw) return '-';
    const iso = String(raw).replace(' ', 'T');
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(raw);
    return d.toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }) + ', ' + d.toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    }) + ' WIB';
}

function initNavbarInteractions() {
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

    const btnProfileLogout = document.getElementById('btnProfileLogout');
    const btnMobileLogout = document.getElementById('btnMobileLogout');
    if (btnProfileLogout) btnProfileLogout.addEventListener('click', handleLogout);
    if (btnMobileLogout) btnMobileLogout.addEventListener('click', handleLogout);
}

async function checkAuthAndFillProfile() {
    try {
        const res = await fetch('/api/auth/status.php', {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (!res.ok) {
            window.location.replace('/login.html?return_to=/notifikasi.html');
            return false;
        }
        const data = await res.json();
        if (!data.authenticated) {
            window.location.replace('/login.html?return_to=/notifikasi.html');
            return false;
        }
        if (data.role === 'admin') {
            window.location.replace(data.redirect_to || '/admin/index.html');
            return false;
        }
        if (data.csrf_token) {
            state.csrfToken = data.csrf_token;
        }

        const user = data.user || {};
        const nama = user.nama || 'Mahasiswa';
        const initial = nama.charAt(0).toUpperCase() || 'M';
        const shortName = nama.split(' ')[0] || 'Mahasiswa';

        const setTxt = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = val;
        };

        setTxt('profileAvatarCircle', initial);
        setTxt('profileShortName', shortName);
        setTxt('profileCardAvatar', initial);
        setTxt('profileCardName', nama);
        setTxt('profileCardNim', user.nim || '-');
        setTxt('profileCardJurusan', user.jurusan || '-');
        setTxt('profileCardAngkatan', user.angkatan ? String(user.angkatan) : '-');
        setTxt('profileCardEmail', user.email || '-');

        setTxt('mobileDrawerAvatar', initial);
        setTxt('mobileDrawerUserName', nama);
        setTxt('mobileDrawerUserMeta', (user.nim || '-') + (user.jurusan ? ' • ' + user.jurusan : ''));

        return true;
    } catch (_) {
        window.location.replace('/login.html?return_to=/notifikasi.html');
        return false;
    }
}

function renderLoading() {
    const feed = document.getElementById('notif-feed');
    if (!feed) return;
    feed.innerHTML = `
        <div class="notif-state-box">
            <p class="notif-state-title">Memuat pemberitahuan...</p>
            <p class="notif-state-desc">Sedang mengambil daftar pengumuman dan notifikasi terbaru Anda.</p>
        </div>
    `;
}

function renderError(message) {
    const feed = document.getElementById('notif-feed');
    if (!feed) return;
    feed.innerHTML = `
        <div class="notif-state-box">
            <p class="notif-state-title">Gagal Memuat Notifikasi</p>
            <p class="notif-state-desc">${escapeHtml(message || 'Terjadi gangguan saat menghubungi server.')}</p>
            <button type="button" class="btn-state-action" id="btn-retry-notif">Muat Ulang</button>
        </div>
    `;
    const retryBtn = document.getElementById('btn-retry-notif');
    if (retryBtn) retryBtn.addEventListener('click', () => loadNotifications(state.page));
}

function renderFeed() {
    const feed = document.getElementById('notif-feed');
    if (!feed) return;

    if (!state.items.length) {
        const hasFilter = state.kategori !== 'all' || state.onlyUnread || state.search !== '';
        feed.innerHTML = hasFilter
            ? `
                <div class="notif-state-box">
                    <p class="notif-state-title">Tidak ada notifikasi yang cocok</p>
                    <p class="notif-state-desc">Tidak ditemukan pemberitahuan untuk filter kategori, status baca, atau kata kunci yang dipilih.</p>
                    <button type="button" class="btn-state-action" id="btn-reset-notif-filter">Tampilkan Semua Notifikasi</button>
                </div>
            `
            : `
                <div class="notif-state-box">
                    <p class="notif-state-title">Belum ada notifikasi</p>
                    <p class="notif-state-desc">Pengumuman resmi dari BLKA ITPLN dan pembaruan status pendaftaran magang Anda akan tampil di halaman ini.</p>
                </div>
            `;

        const resetBtn = document.getElementById('btn-reset-notif-filter');
        if (resetBtn) {
            resetBtn.addEventListener('click', () => {
                state.kategori = 'all';
                state.onlyUnread = false;
                state.search = '';
                const searchEl = document.getElementById('notif-search-input');
                const unreadEl = document.getElementById('notif-only-unread');
                if (searchEl) searchEl.value = '';
                if (unreadEl) unreadEl.checked = false;
                syncActiveTab();
                loadNotifications(1);
            });
        }
        return;
    }

    feed.innerHTML = state.items.map((item) => {
        const isUnread = !item.is_read;
        const isFocused = state.focusId > 0 && item.id === state.focusId;
        const catClass = `cat-${escapeHtml(item.kategori)}`;
        const isExternal = item.tautan_url
            && /^https?:\/\//i.test(item.tautan_url)
            && !/^https?:\/\/intern\.itpln\.ac\.id(\/|$)/i.test(item.tautan_url);

        const pinHtml = item.is_pinned
            ? `<span class="notif-pin-pill">Disematkan</span>`
            : '';

        const unreadHtml = isUnread
            ? `<span class="notif-unread-pill"><span class="notif-unread-dot" aria-hidden="true"></span>Belum Dibaca</span>`
            : '';

        const actionLinkHtml = item.tautan_url
            ? `<a href="${escapeHtml(item.tautan_url)}" class="notif-action-link" data-notif-link="${item.id}" ${isExternal ? 'target="_blank" rel="noopener noreferrer"' : ''}>${escapeHtml(item.tautan_label || 'Buka Tautan')}</a>`
            : '<span></span>';

        const readCtrlHtml = isUnread
            ? `<button type="button" class="btn-mark-single" data-mark-read="${item.id}">Tandai Dibaca</button>`
            : `<span class="notif-read-stamp">Sudah dibaca</span>`;

        return `
            <article class="notif-item ${isUnread ? 'is-unread' : ''} ${isFocused ? 'is-focused' : ''}" data-notif-id="${item.id}">
                <div class="notif-item-top">
                    <div class="notif-badges">
                        <span class="notif-cat-pill ${catClass}">${escapeHtml(item.kategori_label)}</span>
                        ${pinHtml}
                        ${unreadHtml}
                    </div>
                    <div class="notif-meta-right tabular-nums">
                        <span class="notif-source">${escapeHtml(item.sumber_label)}</span>
                        <span>${escapeHtml(formatDateWib(item.waktu_tayang))}</span>
                    </div>
                </div>
                <h3 class="notif-item-title">${escapeHtml(item.judul)}</h3>
                <p class="notif-item-body">${escapeHtml(item.isi)}</p>
                <div class="notif-item-footer">
                    ${actionLinkHtml}
                    ${readCtrlHtml}
                </div>
            </article>
        `;
    }).join('');

    // Bind mark single read buttons
    feed.querySelectorAll('[data-mark-read]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const id = parseInt(btn.getAttribute('data-mark-read'), 10);
            if (id > 0) markSingleRead(id);
        });
    });

    // Klik tautan aksi sekaligus menandai dibaca tanpa menghalangi navigasi
    feed.querySelectorAll('[data-notif-link]').forEach((link) => {
        link.addEventListener('click', () => {
            const id = parseInt(link.getAttribute('data-notif-link'), 10);
            const target = state.items.find((x) => x.id === id);
            if (target && !target.is_read) {
                markSingleRead(id, true);
            }
        });
    });

    // Jika dibuka dari Banner Penting (?focus=id), scroll & tandai dibaca
    if (state.focusId > 0) {
        const focusedEl = feed.querySelector(`[data-notif-id="${state.focusId}"]`);
        if (focusedEl) {
            focusedEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            const focusedItem = state.items.find((x) => x.id === state.focusId);
            if (focusedItem && !focusedItem.is_read) {
                markSingleRead(state.focusId);
            }
            state.focusId = 0;
        }
    }
}

function updateSummaryAndCounts(data) {
    state.unreadCount = data.unread_count || 0;
    const totalAll = data.total_all || 0;

    const summaryEl = document.getElementById('notif-summary-text');
    if (summaryEl) {
        summaryEl.textContent = state.unreadCount > 0
            ? `${state.unreadCount} belum dibaca dari total ${totalAll} pemberitahuan.`
            : `Semua pemberitahuan sudah dibaca (total ${totalAll}).`;
    }

    const markAllBtn = document.getElementById('btn-mark-all-read');
    if (markAllBtn) {
        markAllBtn.disabled = state.unreadCount <= 0;
    }

    const counts = data.category_counts || {};
    ['all', 'penting', 'pendaftaran', 'pengumuman', 'dokumen', 'umum'].forEach((k) => {
        const el = document.getElementById(`cnt-${k}`);
        if (el) el.textContent = String(counts[k] || 0);
    });

    if (typeof window.refreshNotifNav === 'function') {
        window.refreshNotifNav({ unread_count: state.unreadCount });
    }
}

function updatePagination(pg) {
    const pageInfo = document.getElementById('notif-page-info');
    const pageNum = document.getElementById('notif-page-num');
    const prevBtn = document.getElementById('btn-notif-prev');
    const nextBtn = document.getElementById('btn-notif-next');

    state.page = pg.current_page || 1;
    state.totalPages = pg.total_pages || 1;
    const totalItems = pg.total_items || 0;

    if (pageInfo) {
        pageInfo.textContent = `Menampilkan ${state.items.length} dari ${totalItems} pemberitahuan`;
    }
    if (pageNum) {
        pageNum.textContent = `Halaman ${state.page} / ${state.totalPages}`;
    }
    if (prevBtn) prevBtn.disabled = state.page <= 1;
    if (nextBtn) nextBtn.disabled = state.page >= state.totalPages;
}

async function loadNotifications(page = 1) {
    const reqId = ++currentRequestId;
    renderLoading();

    const params = new URLSearchParams({
        kategori: state.kategori,
        only_unread: state.onlyUnread ? '1' : '0',
        search: state.search,
        page: String(page),
    });

    try {
        const res = await fetch(`/api/mahasiswa/notifikasi/list.php?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
        });

        if (reqId !== currentRequestId) return;

        if (res.status === 401) {
            window.location.replace('/login.html?return_to=/notifikasi.html');
            return;
        }

        const data = await res.json();
        if (!res.ok || !data.ok) {
            renderError(data.error || 'Gagal memuat daftar notifikasi.');
            return;
        }

        if (data.csrf_token) state.csrfToken = data.csrf_token;
        state.items = data.data || [];

        updateSummaryAndCounts(data);
        updatePagination(data.pagination || {});
        renderFeed();
    } catch (_) {
        if (reqId !== currentRequestId) return;
        renderError('Koneksi ke server terputus. Periksa jaringan Anda lalu coba muat ulang.');
    }
}

async function markSingleRead(id, keepalive = false) {
    try {
        const res = await fetch('/api/mahasiswa/notifikasi/mark_read.php', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive,
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': state.csrfToken,
            },
            body: JSON.stringify({ id }),
        });
        if (!res.ok) return;
        const data = await res.json();
        if (!data.ok) return;

        const target = state.items.find((x) => x.id === id);
        if (target) target.is_read = true;

        if (state.onlyUnread) {
            state.items = state.items.filter((x) => x.id !== id);
        }

        state.unreadCount = data.unread_count || 0;
        const summaryEl = document.getElementById('notif-summary-text');
        const totalEl = document.getElementById('cnt-all');
        const totalAll = totalEl ? parseInt(totalEl.textContent, 10) || 0 : state.items.length;
        if (summaryEl) {
            summaryEl.textContent = state.unreadCount > 0
                ? `${state.unreadCount} belum dibaca dari total ${totalAll} pemberitahuan.`
                : `Semua pemberitahuan sudah dibaca (total ${totalAll}).`;
        }

        const markAllBtn = document.getElementById('btn-mark-all-read');
        if (markAllBtn) markAllBtn.disabled = state.unreadCount <= 0;

        if (typeof window.refreshNotifNav === 'function') {
            window.refreshNotifNav({ unread_count: state.unreadCount });
        }

        if (!keepalive) renderFeed();
    } catch (_) {}
}

async function markAllRead() {
    const btn = document.getElementById('btn-mark-all-read');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Memproses...';
    }
    try {
        const res = await fetch('/api/mahasiswa/notifikasi/mark_read.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': state.csrfToken,
            },
            body: JSON.stringify({ all: true }),
        });
        if (res.ok) {
            await loadNotifications(1);
        }
    } catch (_) {} finally {
        if (btn) {
            btn.textContent = 'Tandai Semua Dibaca';
            btn.disabled = state.unreadCount <= 0;
        }
    }
}

function syncActiveTab() {
    document.querySelectorAll('#notif-category-tabs .notif-cat-tab').forEach((btn) => {
        const active = btn.getAttribute('data-kategori') === state.kategori;
        btn.classList.toggle('active', active);
        btn.setAttribute('aria-selected', String(active));
    });
}

function bindControls() {
    document.querySelectorAll('#notif-category-tabs .notif-cat-tab').forEach((btn) => {
        btn.addEventListener('click', () => {
            const kat = btn.getAttribute('data-kategori') || 'all';
            if (kat === state.kategori) return;
            state.kategori = kat;
            syncActiveTab();
            loadNotifications(1);
        });
    });

    const unreadCheck = document.getElementById('notif-only-unread');
    if (unreadCheck) {
        unreadCheck.addEventListener('change', () => {
            state.onlyUnread = unreadCheck.checked;
            loadNotifications(1);
        });
    }

    const searchInput = document.getElementById('notif-search-input');
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                state.search = searchInput.value.trim();
                loadNotifications(1);
            }, 300);
        });
    }

    const markAllBtn = document.getElementById('btn-mark-all-read');
    if (markAllBtn) {
        markAllBtn.addEventListener('click', markAllRead);
    }

    const prevBtn = document.getElementById('btn-notif-prev');
    const nextBtn = document.getElementById('btn-notif-next');
    if (prevBtn) {
        prevBtn.addEventListener('click', () => {
            if (state.page > 1) loadNotifications(state.page - 1);
        });
    }
    if (nextBtn) {
        nextBtn.addEventListener('click', () => {
            if (state.page < state.totalPages) loadNotifications(state.page + 1);
        });
    }
}

async function init() {
    initNavbarInteractions();
    bindControls();

    const params = new URLSearchParams(window.location.search);
    const focusParam = parseInt(params.get('focus') || '0', 10);
    if (focusParam > 0) state.focusId = focusParam;

    const authed = await checkAuthAndFillProfile();
    if (!authed) return;

    await loadNotifications(1);
}

init();
