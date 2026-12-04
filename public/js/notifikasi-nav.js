/**
 * public/js/notifikasi-nav.js
 * Memasang ikon lonceng notifikasi (desktop & mobile), badge unread, item mobile drawer,
 * serta Banner Penting (khusus pengumuman kategori Penting yang di-Pin & belum dibaca)
 * pada seluruh halaman portal mahasiswa yang sudah login.
 */
(function () {
    'use strict';

    const BELL_SVG = `
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/>
            <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>
        </svg>
    `;

    let cachedCsrf = '';
    let isInitialized = false;

    function isNotifPage() {
        return window.location.pathname.toLowerCase().includes('notifikasi.html');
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

    function formatBadge(count) {
        const n = parseInt(count, 10) || 0;
        if (n <= 0) return '';
        return n > 99 ? '99+' : String(n);
    }

    function ensureNavElements() {
        const nav = document.querySelector('nav.navbar-component');
        if (!nav) return;

        const onNotifPage = isNotifPage();

        // 1. Desktop bell icon di sebelah kiri tombol Profil
        const profileWrap = nav.querySelector('.navbar-profile-wrapper');
        if (profileWrap && !document.getElementById('navNotifBtn')) {
            let group = profileWrap.closest('.navbar-right-group');
            if (!group) {
                group = document.createElement('div');
                group.className = 'navbar-right-group';
                profileWrap.parentNode.insertBefore(group, profileWrap);
                group.appendChild(profileWrap);
            }
            const bellLink = document.createElement('a');
            bellLink.id = 'navNotifBtn';
            bellLink.href = '/notifikasi.html';
            bellLink.className = 'nav-notif-btn' + (onNotifPage ? ' active' : '');
            bellLink.setAttribute('aria-label', 'Notifikasi Mahasiswa');
            bellLink.setAttribute('title', 'Notifikasi & Pengumuman');
            if (onNotifPage) bellLink.setAttribute('aria-current', 'page');
            bellLink.innerHTML = `${BELL_SVG}<span class="nav-notif-badge hidden tabular-nums" id="navNotifBadge">0</span>`;
            group.insertBefore(bellLink, profileWrap);
        }

        // 2. Mobile bell icon di sebelah tombol hamburger (tap target >= 44x44px)
        const navToggle = nav.querySelector('#navbar-toggle');
        if (navToggle && !document.getElementById('mobileNavNotifBtn')) {
            let mobileControls = navToggle.closest('.mobile-nav-controls');
            if (!mobileControls) {
                mobileControls = document.createElement('div');
                mobileControls.className = 'mobile-nav-controls';
                navToggle.parentNode.insertBefore(mobileControls, navToggle);
                mobileControls.appendChild(navToggle);
            }
            const mobileBell = document.createElement('a');
            mobileBell.id = 'mobileNavNotifBtn';
            mobileBell.href = '/notifikasi.html';
            mobileBell.className = 'mobile-notif-btn' + (onNotifPage ? ' active' : '');
            mobileBell.setAttribute('aria-label', 'Buka Notifikasi');
            if (onNotifPage) mobileBell.setAttribute('aria-current', 'page');
            mobileBell.innerHTML = `${BELL_SVG}<span class="nav-notif-badge hidden tabular-nums" id="mobileNavNotifBadge">0</span>`;
            mobileControls.insertBefore(mobileBell, navToggle);
        }

        // 3. Item Notifikasi di dalam Mobile Drawer
        const mobileLinks = document.querySelector('.mobile-menu-links');
        if (mobileLinks && !mobileLinks.querySelector('a[href="/notifikasi.html"]')) {
            const li = document.createElement('li');
            li.innerHTML = `
                <a href="/notifikasi.html" class="${onNotifPage ? 'active' : ''}" style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                    <span>Notifikasi</span>
                    <span class="mobile-drawer-notif-badge hidden tabular-nums" id="mobileDrawerNotifBadge">0</span>
                </a>
            `;
            mobileLinks.appendChild(li);
        }
    }

    function updateBadgeElements(unreadCount) {
        const text = formatBadge(unreadCount);
        const ids = ['navNotifBadge', 'mobileNavNotifBadge', 'mobileDrawerNotifBadge'];
        ids.forEach((id) => {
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

        const desktopBtn = document.getElementById('navNotifBtn');
        if (desktopBtn) {
            desktopBtn.setAttribute(
                'aria-label',
                unreadCount > 0
                    ? `Notifikasi Mahasiswa (${unreadCount} belum dibaca)`
                    : 'Notifikasi Mahasiswa'
            );
        }
    }

    function renderUrgentBanner(banner, extraCount) {
        const existing = document.getElementById('notifUrgentBanner');
        if (isNotifPage() || !banner) {
            if (existing) existing.remove();
            return;
        }

        const nav = document.querySelector('nav.navbar-component');
        if (!nav) return;

        let container = existing;
        if (!container) {
            container = document.createElement('div');
            container.id = 'notifUrgentBanner';
            container.className = 'notif-urgent-banner';
            container.setAttribute('role', 'region');
            container.setAttribute('aria-label', 'Pengumuman Penting');
            nav.insertAdjacentElement('afterend', container);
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
                    <button type="button" class="notif-urgent-close" id="btnDismissUrgentBanner" aria-label="Tandai pengumuman penting ini sudah dibaca" title="Tutup & tandai dibaca">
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
                            updateBadgeElements(data.unread_count || 0);
                            renderUrgentBanner(data.urgent_banner || null, data.urgent_extra_count || 0);
                            return;
                        }
                    }
                } catch (_) {}
                container.remove();
            });
        }
    }

    async function fetchAndSync() {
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
            ensureNavElements();
            updateBadgeElements(data.unread_count || 0);
            renderUrgentBanner(data.urgent_banner || null, data.urgent_extra_count || 0);
        } catch (_) {}
    }

    window.initNotifNav = function () {
        ensureNavElements();
        fetchAndSync();
        isInitialized = true;
    };

    window.refreshNotifNav = function (summary) {
        ensureNavElements();
        if (summary && typeof summary.unread_count !== 'undefined') {
            updateBadgeElements(summary.unread_count);
            if ('urgent_banner' in summary) {
                renderUrgentBanner(summary.urgent_banner || null, summary.urgent_extra_count || 0);
            }
            return;
        }
        fetchAndSync();
    };

    // Auto-init hanya pada halaman yang menandai data-auto-init="true" (halaman wajib login)
    const currentScript = document.currentScript;
    const autoInit = currentScript && currentScript.getAttribute('data-auto-init') === 'true';

    if (autoInit) {
        const boot = () => {
            if (!isInitialized) {
                window.initNotifNav();
            }
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', boot);
        } else {
            boot();
        }
    }
})();
