/**
 * public/js/panduan-docs.js
 * Interaktivitas Dokumentasi Panduan Mahasiswa (/panduanmahasiswa)
 * Fitur: Drawer mobile, Scroll-Spy TOC + Sidebar, Ctrl+K Search, FAQ Accordion,
 * Copy helper, hidrasi live dokumen resmi, dan tombol Portal cerdas.
 */

(function () {
    'use strict';

    const yearEl = document.getElementById('docs-year');
    if (yearEl) yearEl.textContent = String(new Date().getFullYear());

    const sidebar = document.getElementById('docsSidebar');
    const menuBtn = document.getElementById('docsMenuBtn');
    const closeBtn = document.getElementById('docsDrawerClose');
    const backdrop = document.getElementById('docsBackdrop');

    const sections = Array.from(document.querySelectorAll('.docs-section[id]'));
    const navLinks = Array.from(document.querySelectorAll('.docs-nav-link[href^="#"]'));

    // 1. Mobile Sidebar Drawer
    function openDrawer() {
        if (!sidebar || !backdrop) return;
        sidebar.classList.add('open');
        backdrop.classList.add('open');
        document.body.classList.add('docs-drawer-open');
        if (menuBtn) menuBtn.setAttribute('aria-expanded', 'true');
    }

    function closeDrawer() {
        if (!sidebar || !backdrop) return;
        sidebar.classList.remove('open');
        backdrop.classList.remove('open');
        document.body.classList.remove('docs-drawer-open');
        if (menuBtn) menuBtn.setAttribute('aria-expanded', 'false');
    }

    if (menuBtn) menuBtn.addEventListener('click', openDrawer);
    if (closeBtn) closeBtn.addEventListener('click', closeDrawer);
    if (backdrop) backdrop.addEventListener('click', closeDrawer);

    navLinks.forEach((link) => {
        link.addEventListener('click', () => {
            if (window.innerWidth <= 1024) closeDrawer();
        });
    });

    // 2. Scroll-Spy (Active indicator on Left Nav)
    function setActiveSection(id) {
        navLinks.forEach((a) => {
            const active = a.getAttribute('href') === '#' + id;
            a.classList.toggle('active', active);
            if (active) a.setAttribute('aria-current', 'location');
            else a.removeAttribute('aria-current');
        });
    }

    if ('IntersectionObserver' in window && sections.length > 0) {
        const observer = new IntersectionObserver(
            (entries) => {
                const visible = entries
                    .filter((e) => e.isIntersecting)
                    .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
                if (visible.length > 0) {
                    setActiveSection(visible[0].target.id);
                }
            },
            { rootMargin: '-75px 0px -65% 0px', threshold: 0 }
        );
        sections.forEach((sec) => observer.observe(sec));
    }

    // 4. Interactive FAQ Accordions
    const faqItems = Array.from(document.querySelectorAll('.docs-faq-item'));
    faqItems.forEach((item) => {
        const btn = item.querySelector('.docs-faq-btn');
        if (!btn) return;
        btn.addEventListener('click', () => {
            const isOpen = item.classList.toggle('open');
            btn.setAttribute('aria-expanded', String(isOpen));
        });
    });

    // 5. Copy Example Buttons
    document.querySelectorAll('.docs-copy-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const text = btn.getAttribute('data-copy') || '';
            if (!text) return;
            const orig = btn.textContent;
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                }
                btn.textContent = 'Tersalin';
                setTimeout(() => { btn.textContent = orig; }, 1600);
            } catch (_) {
                btn.textContent = 'Gagal salin';
                setTimeout(() => { btn.textContent = orig; }, 1600);
            }
        });
    });

    // 6. Instant Search Modal (Ctrl+K or /)
    const searchTrigger = document.getElementById('docsSearchTrigger');
    const searchBackdrop = document.getElementById('docsSearchBackdrop');
    const searchInput = document.getElementById('docsSearchInput');
    const searchResults = document.getElementById('docsSearchResults');

    const searchIndex = [];
    sections.forEach((sec) => {
        const id = sec.id;
        const cat = sec.dataset.category || 'Panduan';
        const title = sec.dataset.title || id;
        const keywords = (sec.dataset.keywords || '').toLowerCase();
        const firstP = sec.querySelector('.docs-p')?.textContent?.trim() || '';
        const snip = firstP.length > 110 ? firstP.slice(0, 107) + '...' : firstP;
        searchIndex.push({
            id,
            cat,
            title,
            desc: snip,
            haystack: `${cat} ${title} ${keywords} ${firstP}`.toLowerCase(),
        });
    });

    faqItems.forEach((item, idx) => {
        const q = item.querySelector('.docs-faq-btn span')?.textContent?.trim() || '';
        const a = item.querySelector('.docs-faq-panel')?.textContent?.trim() || '';
        if (q) {
            searchIndex.push({
                id: 'faq',
                faqIndex: idx,
                cat: 'FAQ',
                title: q,
                desc: a.length > 105 ? a.slice(0, 102) + '...' : a,
                haystack: `faq ${q} ${a}`.toLowerCase(),
            });
        }
    });

    let selectedIdx = 0;
    let currentMatches = [];

    function renderSearchResults(query) {
        if (!searchResults) return;
        const q = (query || '').trim().toLowerCase();
        const tokens = q ? q.split(/\s+/).filter(Boolean) : [];
        currentMatches = tokens.length === 0
            ? searchIndex.slice(0, 8)
            : searchIndex.filter((item) => tokens.every((t) => item.haystack.includes(t))).slice(0, 12);

        selectedIdx = 0;

        if (currentMatches.length === 0) {
            searchResults.innerHTML = '<div class="docs-search-empty">Topik tidak ditemukan. Coba kata kunci lain seperti <strong>Google Drive</strong>, <strong>domisili</strong>, <strong>surat</strong>, atau <strong>ditolak</strong>.</div>';
            return;
        }

        searchResults.innerHTML = currentMatches.map((item, i) => `
            <a href="#${encodeURIComponent(item.id)}" class="docs-search-item ${i === 0 ? 'selected' : ''}" data-match-idx="${i}" role="option" aria-selected="${i === 0 ? 'true' : 'false'}">
                <div class="docs-search-item-cat">${escapeHtml(item.cat)}</div>
                <div class="docs-search-item-title">${escapeHtml(item.title)}</div>
                ${item.desc ? `<div class="docs-search-item-desc">${escapeHtml(item.desc)}</div>` : ''}
            </a>
        `).join('');

        searchResults.querySelectorAll('.docs-search-item').forEach((el) => {
            el.addEventListener('click', (e) => {
                e.preventDefault();
                const idx = parseInt(el.getAttribute('data-match-idx') || '0', 10);
                navigateToMatch(currentMatches[idx]);
            });
        });
    }

    function navigateToMatch(match) {
        if (!match) return;
        closeSearch();
        const target = document.getElementById(match.id);
        if (target) {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            setActiveSection(match.id);
        }
        if (typeof match.faqIndex === 'number' && faqItems[match.faqIndex]) {
            const faqEl = faqItems[match.faqIndex];
            faqEl.classList.add('open');
            faqEl.querySelector('.docs-faq-btn')?.setAttribute('aria-expanded', 'true');
        }
    }

    function updateSelectedResult() {
        if (!searchResults) return;
        const els = searchResults.querySelectorAll('.docs-search-item');
        els.forEach((el, i) => {
            const isSel = i === selectedIdx;
            el.classList.toggle('selected', isSel);
            el.setAttribute('aria-selected', String(isSel));
            if (isSel) el.scrollIntoView({ block: 'nearest' });
        });
    }

    function openSearch() {
        if (!searchBackdrop || !searchInput) return;
        closeDrawer();
        searchBackdrop.classList.add('open');
        document.body.classList.add('docs-search-open');
        renderSearchResults(searchInput.value);
        setTimeout(() => {
            searchInput.focus();
            searchInput.select();
        }, 20);
    }

    function closeSearch() {
        if (!searchBackdrop) return;
        searchBackdrop.classList.remove('open');
        document.body.classList.remove('docs-search-open');
    }

    if (searchTrigger) searchTrigger.addEventListener('click', openSearch);
    if (searchBackdrop) {
        searchBackdrop.addEventListener('click', (e) => {
            if (e.target === searchBackdrop) closeSearch();
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', () => renderSearchResults(searchInput.value));
        searchInput.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (currentMatches.length > 0) {
                    selectedIdx = (selectedIdx + 1) % currentMatches.length;
                    updateSelectedResult();
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (currentMatches.length > 0) {
                    selectedIdx = (selectedIdx - 1 + currentMatches.length) % currentMatches.length;
                    updateSelectedResult();
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (currentMatches[selectedIdx]) {
                    navigateToMatch(currentMatches[selectedIdx]);
                }
            }
        });
    }

    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            if (searchBackdrop?.classList.contains('open')) closeSearch();
            else openSearch();
            return;
        }
        if (e.key === '/' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName || '')) {
            e.preventDefault();
            openSearch();
            return;
        }
        if (e.key === 'Escape') {
            if (searchBackdrop?.classList.contains('open')) closeSearch();
            if (sidebar?.classList.contains('open')) closeDrawer();
        }
    });

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // 7. Hydrate Live Official Docs (Pedoman & Log Book) without requiring login
    async function loadOfficialDocuments() {
        try {
            const res = await fetch('/api/public/dokumen.php', { method: 'GET' });
            if (!res.ok) return;
            const json = await res.json();
            if (!json || !json.ok || !json.data) return;

            const p = json.data.pedoman;
            if (p) {
                const setTxt = (id, v) => { const el = document.getElementById(id); if (el && v) el.textContent = v; };
                setTxt('doc-pedoman-title', p.judul);
                setTxt('doc-pedoman-badge', p.badge);
                setTxt('doc-pedoman-desc', p.deskripsi);
                const link = document.getElementById('doc-pedoman-link');
                if (link && p.download_url) {
                    link.href = p.download_url;
                    if (p.btn_text) link.textContent = p.btn_text;
                }
            }

            const l = json.data.logbook;
            if (l) {
                const setTxt = (id, v) => { const el = document.getElementById(id); if (el && v) el.textContent = v; };
                setTxt('doc-logbook-title', l.judul);
                setTxt('doc-logbook-badge', l.badge);
                setTxt('doc-logbook-desc', l.deskripsi);
                const link = document.getElementById('doc-logbook-link');
                if (link && l.download_url) {
                    link.href = l.download_url;
                    if (l.btn_text) link.textContent = l.btn_text;
                }
            }
        } catch (_) {}
    }

    // 8. Smart Portal CTA (if already logged in as student, point to Dashboard)
    async function syncPortalCta() {
        try {
            const res = await fetch('/api/auth/status.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!res.ok) return;
            const data = await res.json();
            const btn = document.getElementById('docsPortalBtn');
            const lbl = document.getElementById('docsPortalBtnLabel');
            if (data && data.authenticated && btn && lbl) {
                if (data.role === 'admin') {
                    btn.href = data.redirect_to || '/admin/index.html';
                    lbl.textContent = 'Panel Admin';
                } else {
                    btn.href = '/dashboard.html';
                    lbl.textContent = 'Buka Dashboard';
                }
            }
        } catch (_) {}
    }

    loadOfficialDocuments();
    syncPortalCta();
})();
