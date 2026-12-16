/**
 * public/js/admin/hasilkan-surat.js
 * Controller untuk Halaman Hasilkan Surat Penempatan Unit INTERN ITPLN
 */

import { showAdminToast, showAdminAlert, showAdminConfirm } from '/js/admin/common.js';

let currentPeriodeId = null;
let currentConfig = null;
let currentUnits = [];
let allPeriodeList = [];
let csrfToken = null;
let currentSearchQuery = '';

export function escapeHtml(unsafe) {
    return (unsafe || '').toString()
         .replace(/&/g, "&amp;")
         .replace(/</g, "&lt;")
         .replace(/>/g, "&gt;")
         .replace(/"/g, "&quot;")
         .replace(/'/g, "&#039;");
}

document.addEventListener('DOMContentLoaded', () => {
    initEvents();
    loadSuratData();
});

function initEvents() {
    // Form submit / save button
    const btnSave = document.getElementById('btn-save-config');
    if (btnSave) {
        btnSave.addEventListener('click', saveSuratConfig);
    }

    const form = document.getElementById('form-surat-config');
    if (form) {
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            saveSuratConfig();
        });
    }

    // Toggle Section 2 Configuration Form Body
    const btnToggleConfig = document.getElementById('btn-toggle-config');
    const configBody = document.getElementById('config-form-body');
    const toggleText = document.getElementById('toggle-config-text');
    const toggleIcon = document.getElementById('toggle-config-icon');
    if (btnToggleConfig && configBody) {
        btnToggleConfig.addEventListener('click', () => {
            const isCollapsed = configBody.classList.toggle('collapsed');
            if (toggleText) {
                toggleText.innerText = isCollapsed ? 'Buka Formulir' : 'Tutup Formulir';
            }
            if (toggleIcon) {
                toggleIcon.style.transform = isCollapsed ? 'rotate(180deg)' : 'rotate(0deg)';
            }
        });
    }

    // Live update preview nomor surat di tabel saat input nomor template / start berubah
    const inputTemplate = document.getElementById('cfg-nomor-template');
    const inputStart = document.getElementById('cfg-nomor-start');
    if (inputTemplate && inputStart) {
        inputTemplate.addEventListener('input', updateTableNomorSuratPreview);
        inputStart.addEventListener('input', updateTableNomorSuratPreview);
    }

    // Copy link publik button
    const btnCopyLink = document.getElementById('btn-copy-link');
    if (btnCopyLink) {
        btnCopyLink.addEventListener('click', copyPublicLink);
    }

    // Download All ZIP button
    const btnZip = document.getElementById('btn-download-all-zip');
    if (btnZip) {
        btnZip.addEventListener('click', downloadAllZip);
    }

    // Filter search unit in real-time
    const filterUnitSearch = document.getElementById('filter-unit-search');
    if (filterUnitSearch) {
        filterUnitSearch.addEventListener('input', (e) => {
            currentSearchQuery = e.target.value.trim().toLowerCase();
            renderUnitsTable(currentUnits, currentConfig, currentSearchQuery);
        });
    }
}

/**
 * Memuat konfigurasi surat dan data unit untuk periode terpilih
 */
async function loadSuratData(periodeId = null) {
    try {
        // Fetch status & CSRF token jika belum ada
        if (!csrfToken) {
            try {
                const statusRes = await fetch('/api/admin/status.php');
                const statusData = await statusRes.json();
                if (statusData && statusData.csrf_token) {
                    csrfToken = statusData.csrf_token;
                }
            } catch (e) {
                console.warn('[hasilkan-surat.js] Gagal memuat CSRF token:', e);
            }
        }

        let url = '/api/admin/surat/config.php';
        if (periodeId) {
            url += `?periode_id=${encodeURIComponent(periodeId)}`;
        }

        const res = await fetch(url);
        const data = await res.json();

        if (!data.ok) {
            const errMsg = data.error || 'Terjadi kesalahan saat memuat data surat.';
            renderTableErrorState(errMsg);
            showAdminAlert(errMsg, 'error', 'Gagal Memuat Data');
            return;
        }

        allPeriodeList = data.all_periode || [];
        const periodeTerpilih = data.periode_terpilih;
        currentPeriodeId = periodeTerpilih ? periodeTerpilih.id : null;
        currentConfig = data.config;
        currentUnits = data.units || [];

        renderPeriodSelector(allPeriodeList, currentPeriodeId, currentUnits);
        populateConfigForm(currentConfig, currentPeriodeId);
        renderUnitsTable(currentUnits, currentConfig, currentSearchQuery);

    } catch (err) {
        console.error('[hasilkan-surat.js] Error:', err);
        renderTableErrorState('Gagal menghubungi server untuk memuat konfigurasi surat.');
        showAdminAlert('Gagal menghubungi server untuk memuat konfigurasi surat.', 'error', 'Koneksi Bermasalah');
    }
}

function renderTableErrorState(message) {
    const tbody = document.getElementById('units-table-body');
    const infoCount = document.getElementById('units-count-info');
    if (infoCount) {
        infoCount.innerText = 'Gagal memuat daftar tujuan surat';
    }
    if (tbody) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" style="text-align: center; padding: 36px; color: #991b1b;">
                    <div style="display: flex; flex-direction: column; align-items: center; gap: 6px;">
                        <span style="font-weight: 700;">${escapeHtml(message)}</span>
                        <span style="font-size: 0.82rem; color: #475569;">Periksa koneksi atau muat ulang halaman ini.</span>
                    </div>
                </td>
            </tr>
        `;
    }
}

/**
 * Render Minimalist Period Selector Bar
 */
function renderPeriodSelector(periodes, selectedId, units = []) {
    const selectorContainer = document.getElementById('period-selector-container');
    const metaContainer = document.getElementById('period-meta-badges');
    if (!selectorContainer) return;

    if (!periodes || periodes.length === 0) {
        selectorContainer.innerHTML = `<span style="font-size: 0.85rem; color: #94a3b8; font-style: italic;">Belum ada data periode magang terdaftar.</span>`;
        if (metaContainer) metaContainer.innerHTML = '';
        return;
    }

    const selectedPeriod = periodes.find(p => p.id == selectedId) || periodes[0];
    const activeId = selectedPeriod ? selectedPeriod.id : null;

    // Hitung total mahasiswa diterima pada unit
    const totalMhsAccepted = (units || []).reduce((acc, u) => acc + (parseInt(u.total_mahasiswa, 10) || 0), 0);
    const totalUnitsCount = (units || []).length;

    // Jika jumlah periode <= 4, buat tampilan Pill buttons yang responsif & cepat di-klik
    // Jika > 4 periode, buat tampilan <select> dropdown yang rapi
    if (periodes.length <= 4) {
        let pillsHtml = `<div class="period-pills-list">`;
        periodes.forEach(p => {
            const isSelected = p.id == activeId;
            let dotStatus = 'ditutup';
            if (p.status === 'dibuka') {
                dotStatus = 'dibuka';
            } else if (p.status === 'persiapan') {
                dotStatus = 'persiapan';
            }

            pillsHtml += `
                <button type="button" class="period-pill-btn ${isSelected ? 'active' : ''}" data-periode-id="${escapeHtml(p.id)}">
                    <span class="status-indicator-dot ${dotStatus}"></span>
                    <span>${escapeHtml(p.nama)}</span>
                </button>
            `;
        });
        pillsHtml += `</div>`;
        selectorContainer.innerHTML = pillsHtml;

        // Attach click listeners to pill buttons
        selectorContainer.querySelectorAll('.period-pill-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const pid = btn.getAttribute('data-periode-id');
                if (pid && pid != currentPeriodeId) {
                    loadSuratData(pid);
                }
            });
        });
    } else {
        // Tampilan Dropdown Select jika banyak periode
        let selectHtml = `<select id="select-periode-surat" class="period-select-dropdown">`;
        periodes.forEach(p => {
            const isSelected = p.id == activeId;
            let statusShort = p.status === 'dibuka' ? 'Dibuka' : (p.status === 'persiapan' ? 'Persiapan' : 'Ditutup');
            selectHtml += `
                <option value="${escapeHtml(p.id)}" ${isSelected ? 'selected' : ''}>
                    ${escapeHtml(p.nama)} (${statusShort})
                </option>
            `;
        });
        selectHtml += `</select>`;
        selectorContainer.innerHTML = selectHtml;

        const selectEl = document.getElementById('select-periode-surat');
        if (selectEl) {
            selectEl.addEventListener('change', (e) => {
                const pid = e.target.value;
                if (pid && pid != currentPeriodeId) {
                    loadSuratData(pid);
                }
            });
        }
    }

    // Render metadata badges di sisi kanan bar
    if (metaContainer && selectedPeriod) {
        let statusBadgeClass = 'meta-chip-neutral';
        let statusDotClass = 'ditutup';
        let statusText = 'Pendaftaran Ditutup';
        if (selectedPeriod.status === 'dibuka') {
            statusBadgeClass = 'meta-chip-success';
            statusDotClass = 'dibuka';
            statusText = 'Pendaftaran Dibuka';
        } else if (selectedPeriod.status === 'persiapan') {
            statusBadgeClass = 'meta-chip-warning';
            statusDotClass = 'persiapan';
            statusText = 'Masa Persiapan';
        }

        const activeProgs = [];
        if (selectedPeriod.program_1_bulan) activeProgs.push('1 Bulan');
        if (selectedPeriod.program_3_bulan) activeProgs.push('3 Bulan');
        if (selectedPeriod.program_4_bulan) activeProgs.push('4 Bulan');
        if (selectedPeriod.program_5_bulan) activeProgs.push('5 Bulan');
        const progLabel = activeProgs.length > 0 ? activeProgs.join(' & ') : '-';

        const isAnnounced = selectedPeriod.pengumuman_dibuka == 1;
        const announcementChipClass = isAnnounced ? 'meta-chip-announcement-open' : 'meta-chip-announcement-closed';
        const announcementText = isAnnounced ? 'Pengumuman Dibuka' : 'Pengumuman Ditutup';
        const announcementIcon = isAnnounced
            ? `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>`
            : `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>`;

        metaContainer.innerHTML = `
            <span class="meta-chip ${statusBadgeClass}">
                <span class="status-indicator-dot ${statusDotClass}"></span>
                <span>${escapeHtml(statusText)}</span>
            </span>
            <span class="meta-chip meta-chip-info">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1-2.5-2.5Z"/><path d="M6 6h10"/><path d="M6 10h10"/></svg>
                <span>Program: ${escapeHtml(progLabel)}</span>
            </span>
            <span class="meta-chip ${announcementChipClass}">
                ${announcementIcon}
                <span>${escapeHtml(announcementText)}</span>
            </span>
            <span class="meta-chip meta-chip-stat tabular-nums">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect width="16" height="20" x="4" y="2" rx="2" ry="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M8 10h.01"/><path d="M16 10h.01"/><path d="M8 14h.01"/><path d="M16 14h.01"/></svg>
                <span>${totalUnitsCount} Surat Tujuan (${totalMhsAccepted} Mahasiswa)</span>
            </span>
        `;
    }
}

/**
 * Isi data ke dalam formulir kustomisasi
 */
function populateConfigForm(config, periodeId) {
    if (!config) return;

    document.getElementById('cfg-periode-id').value = periodeId || '';
    document.getElementById('cfg-nomor-template').value = (config.nomor_surat_template !== undefined && config.nomor_surat_template !== null) ? config.nomor_surat_template : '';
    document.getElementById('cfg-nomor-start').value = (config.nomor_surat_start !== undefined && config.nomor_surat_start !== null && config.nomor_surat_start !== '') ? config.nomor_surat_start : '';
    document.getElementById('cfg-tanggal-surat').value = config.tanggal_surat || '';
    document.getElementById('cfg-tahun-akademik').value = config.tahun_akademik || '';
    document.getElementById('cfg-perihal').value = config.perihal || '';
    const jabatanTujuanEl = document.getElementById('cfg-jabatan-tujuan');
    if (jabatanTujuanEl) {
        jabatanTujuanEl.value = (config.jabatan_tujuan !== undefined && config.jabatan_tujuan !== null) ? config.jabatan_tujuan : 'General Manager';
    }
    document.getElementById('cfg-jabatan-ttd').value = config.jabatan_penandatangan || '';
    document.getElementById('cfg-nama-ttd').value = config.nama_penandatangan || '';
    document.getElementById('cfg-tembusan').value = config.tembusan || '1.  HTD PLN Pusat';

    const publicUrl = config.link_data_publik || (config.public_token ? `https://intern.itpln.ac.id/penempatan.html?token=${encodeURIComponent(config.public_token)}` : '');
    const linkInput = document.getElementById('cfg-link-publik');
    if (linkInput) {
        linkInput.value = publicUrl;
    }

    const openLinkBtn = document.getElementById('btn-open-link');
    if (openLinkBtn) {
        openLinkBtn.href = publicUrl || '#';
    }
}

/**
 * Format string nomor surat dengan nomor urut
 */
function formatNomorSuratJs(template, number) {
    if (!template || template.trim() === '') {
        return '(Tulis Tangan / Belum Diisi)';
    }
    const padded = String(number).padStart(3, '0');
    if (template.includes('{nomor}')) {
        return template.replace('{nomor}', padded);
    }
    if (template.includes('{00x}')) {
        return template.replace('{00x}', padded);
    }
    if (template.includes('{no}')) {
        return template.replace('{no}', String(number));
    }
    // Jika template tanpa placeholder (misal "      /Srt/1/D0/09/2026"),
    // jangan paksa prefix urutan nomor, kembalikan apa adanya.
    return template;
}

/**
 * Update preview nomor surat di tabel saat input berubah
 */
function updateTableNomorSuratPreview() {
    const templateInput = document.getElementById('cfg-nomor-template');
    const template = templateInput ? templateInput.value.replace(/[\r\n]+$/, '') : '';
    const startNum = parseInt(document.getElementById('cfg-nomor-start').value, 10) || 1;

    document.querySelectorAll('.preview-nomor-cell').forEach((cell, idx) => {
        const seqOffsetAttr = cell.getAttribute('data-seq-index');
        const seqOffset = seqOffsetAttr !== null ? parseInt(seqOffsetAttr, 10) : idx;
        const curNum = startNum + (Number.isNaN(seqOffset) ? idx : seqOffset);
        const formatted = formatNomorSuratJs(template, curNum);
        if (formatted === '(Tulis Tangan / Belum Diisi)') {
            cell.innerHTML = `<span style="font-style: italic; color: #64748b; font-weight: 500;">(Tulis Tangan / Belum Diisi)</span>`;
        } else {
            cell.innerText = formatted;
        }
    });
}

let currentPageSurat = 1;
const pageSizeSurat = 25;
let filteredUnitsList = [];
let cachedSuratConfig = null;

/**
 * Render tabel daftar kantor unit dengan dukungan pencarian real-time & pagination
 */
function renderUnitsTable(units, config, filterText = '') {
    cachedSuratConfig = config;
    const tbody = document.getElementById('units-table-body');
    const infoCount = document.getElementById('units-count-info');
    if (!tbody) return;

    if (!units || units.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" style="text-align: center; padding: 40px; color: #94a3b8;">
                    <div style="display: flex; flex-direction: column; align-items: center; gap: 8px;">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <span style="font-weight: 600; font-size: 0.95rem;">Belum ada mahasiswa berstatus 'diterima' pada unit-unit di periode ini.</span>
                        <span style="font-size: 0.825rem; color: #64748b;">Silakan lakukan penetapan mahasiswa terlebih dahulu pada menu <strong>Penetapan Unit</strong>.</span>
                    </div>
                </td>
            </tr>
        `;
        if (infoCount) infoCount.innerText = '0 Surat Tujuan PLN Group ditemukan';
        renderPaginationNavSurat('pagination-nav-surat', 'pagination-info-surat', 0, 1, pageSizeSurat, (p) => renderUnitsTablePage(p, config));
        return;
    }

    // Filter daftar surat tujuan termasuk pencarian nama unit bawahan & lokasi yang tercakup
    let displayUnits = units;
    if (filterText) {
        displayUnits = units.filter(u => {
            const nama = (u.unit_nama || '').toLowerCase();
            const singkatan = (u.unit_singkatan || '').toLowerCase();
            const alamat = (u.unit_alamat || '').toLowerCase();
            const kategori = (u.kategori_label || '').toLowerCase();
            if (nama.includes(filterText) || singkatan.includes(filterText) || alamat.includes(filterText) || kategori.includes(filterText)) {
                return true;
            }
            const cakupan = Array.isArray(u.cakupan_unit) ? u.cakupan_unit : [];
            return cakupan.some(c => {
                if ((c.nama || '').toLowerCase().includes(filterText) || (c.singkatan || '').toLowerCase().includes(filterText)) {
                    return true;
                }
                const lokasiList = Array.isArray(c.lokasi_list) ? c.lokasi_list : [];
                return lokasiList.some(loc => (loc || '').toLowerCase().includes(filterText));
            });
        });
    }

    filteredUnitsList = displayUnits;
    currentPageSurat = 1;

    let totalMhsDisplay = 0;
    let totalLokasiDisplay = 0;
    displayUnits.forEach(u => {
        totalMhsDisplay += parseInt(u.total_mahasiswa, 10) || 0;
        totalLokasiDisplay += parseInt(u.total_lokasi, 10) || 0;
    });

    if (infoCount) {
        if (filterText) {
            infoCount.innerText = `Menampilkan ${displayUnits.length} dari ${units.length} Surat Tujuan PLN Group (${totalMhsDisplay} Mahasiswa di ${totalLokasiDisplay} Lokasi)`;
        } else {
            infoCount.innerText = `Menampilkan ${units.length} Surat Tujuan PLN Group (${totalMhsDisplay} Total Mahasiswa di ${totalLokasiDisplay} Lokasi Magang)`;
        }
    }

    renderUnitsTablePage(1, config);
}

function renderUnitsTablePage(page = 1, config = null) {
    if (!config) config = cachedSuratConfig;
    currentPageSurat = page;
    const tbody = document.getElementById('units-table-body');
    if (!tbody) return;

    const totalItems = filteredUnitsList.length;

    if (totalItems === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" style="text-align: center; padding: 32px; color: #64748b;">
                    <div style="display: flex; flex-direction: column; align-items: center; gap: 6px;">
                        <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="1.8"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                        <span style="font-weight: 600; color: #334155;">Tidak ditemukan tujuan surat yang cocok dengan pencarian</span>
                        <span style="font-size: 0.8rem; color: #475569;">Coba kata kunci nama perusahaan (mis. Indonesia Power) atau unit bawahan (mis. Pusdiklat, UID, UP3).</span>
                    </div>
                </td>
            </tr>
        `;
        renderPaginationNavSurat('pagination-nav-surat', 'pagination-info-surat', 0, 1, pageSizeSurat, (p) => renderUnitsTablePage(p, config));
        return;
    }

    const template = (config?.nomor_surat_template !== undefined && config?.nomor_surat_template !== null) ? config.nomor_surat_template : '';
    const startNum = parseInt(config?.nomor_surat_start || 1, 10);

    const totalPages = Math.ceil(totalItems / pageSizeSurat) || 1;
    const safePage = Math.min(Math.max(1, page), totalPages);
    currentPageSurat = safePage;

    const startIdx = (safePage - 1) * pageSizeSurat;
    const pageItems = filteredUnitsList.slice(startIdx, startIdx + pageSizeSurat);

    let rowsHtml = '';
    pageItems.forEach((u, idx) => {
        const rowNumber = startIdx + idx + 1;
        const origIdx = currentUnits.findIndex(orig => orig.unit_id === u.unit_id);
        const seqOffset = origIdx >= 0 ? origIdx : (startIdx + idx);
        const seq = startNum + seqOffset;
        const noSurat = formatNomorSuratJs(template, seq);
        const isTulisTangan = noSurat === '(Tulis Tangan / Belum Diisi)';
        const noSuratHtml = isTulisTangan
            ? `<span class="preview-nomor-cell" data-seq-index="${seqOffset}" style="font-style: italic; color: #64748b; font-weight: 500; font-size: 0.85rem;">(Tulis Tangan / Belum Diisi)</span>`
            : `<code class="preview-nomor-cell tabular-nums" data-seq-index="${seqOffset}" style="background: #f1f5f9; padding: 4px 8px; border-radius: 6px; font-weight: 700; font-size: 0.85rem; color: #0f172a; white-space: pre;">${escapeHtml(noSurat)}</code>`;
        const mhsCount = parseInt(u.total_mahasiswa, 10) || 0;
        const lokasiCount = parseInt(u.total_lokasi, 10) || 0;
        const cakupan = Array.isArray(u.cakupan_unit) ? u.cakupan_unit : [];

        const tipeKey = u.target_tipe || 'other';
        const catClass = ['holding', 'subholding', 'anak_perusahaan'].includes(tipeKey)
            ? `surat-cat-${tipeKey}`
            : 'surat-cat-other';
        const catLabel = u.kategori_label || 'PLN Group';

        const panelId = `coverage-panel-${escapeHtml(u.unit_id)}`;
        let coverageHtml = '';
        if (cakupan.length > 0) {
            const hasSubUnits = !(cakupan.length === 1 && cakupan[0].is_direct_target);
            const summaryLabel = hasSubUnits
                ? `${cakupan.length} Sub-Tabel Induk &middot; ${lokasiCount} Lokasi`
                : 'Penempatan langsung di kantor induk';

            let itemsHtml = '';
            cakupan.forEach((cg) => {
                const label = cg.is_direct_target ? `${cg.nama} (Kantor Pusat)` : cg.nama;
                const subLocs = Array.isArray(cg.lokasi_list) ? cg.lokasi_list : [];
                const showSubLocs = subLocs.length > 1 || (subLocs.length === 1 && subLocs[0] !== cg.nama);
                const subLocsHtml = showSubLocs
                    ? `<div class="surat-coverage-sublocs">Lokasi: ${escapeHtml(subLocs.join(', '))}</div>`
                    : '';
                itemsHtml += `
                    <li class="surat-coverage-item">
                        <div class="surat-coverage-item-head">
                            <strong>${escapeHtml(label)}</strong>
                            <span class="tabular-nums" style="color: #065f46; font-weight: 700; white-space: nowrap;">${parseInt(cg.jumlah_mahasiswa, 10) || 0} Mhs</span>
                        </div>
                        ${subLocsHtml}
                    </li>
                `;
            });

            coverageHtml = `
                <div class="surat-coverage-meta">
                    <span class="tabular-nums">${summaryLabel}</span>
                    ${hasSubUnits ? `
                        <button type="button" class="surat-coverage-toggle" data-coverage-target="${panelId}" aria-expanded="false" aria-controls="${panelId}">
                            <span>Lihat rincian</span>
                        </button>
                    ` : ''}
                </div>
                ${hasSubUnits ? `
                    <div id="${panelId}" class="surat-coverage-panel" hidden>
                        <ul class="surat-coverage-list">${itemsHtml}</ul>
                    </div>
                ` : ''}
            `;
        }

        const alamat = u.unit_alamat ? escapeHtml(u.unit_alamat) : '<span style="color: #64748b; font-style: italic;">Alamat belum diatur di Master Unit</span>';

        rowsHtml += `
            <tr>
                <td class="tabular-nums" style="text-align: center; font-weight: 600; color: #475569; vertical-align: top;">${rowNumber}</td>
                <td style="vertical-align: top;">
                    ${noSuratHtml}
                </td>
                <td style="vertical-align: top;">
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <span class="surat-cat-badge ${catClass}">${escapeHtml(catLabel)}</span>
                        <strong style="color: #0b3d6b; font-size: 0.925rem;">${escapeHtml(u.unit_nama)}</strong>
                    </div>
                    ${coverageHtml}
                </td>
                <td style="font-size: 0.825rem; color: #475569; max-width: 300px; vertical-align: top;">
                    ${alamat}
                </td>
                <td style="text-align: center; vertical-align: top;">
                    <span class="tabular-nums" style="display: inline-block; background: #ecfdf5; color: #065f46; font-weight: 700; padding: 4px 12px; border-radius: 8px; font-size: 0.85rem;">
                        ${mhsCount} Mahasiswa
                    </span>
                </td>
                <td style="text-align: center; vertical-align: top;">
                    <a href="/api/admin/surat/download.php?periode_id=${encodeURIComponent(currentPeriodeId)}&unit_id=${encodeURIComponent(u.unit_id)}" class="btn-download-docx">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        <span>Download DOCX</span>
                    </a>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = rowsHtml;

    tbody.querySelectorAll('.surat-coverage-toggle').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-coverage-target');
            const panel = targetId ? document.getElementById(targetId) : null;
            if (!panel) return;
            const willOpen = panel.hasAttribute('hidden');
            if (willOpen) {
                panel.removeAttribute('hidden');
                btn.setAttribute('aria-expanded', 'true');
                btn.querySelector('span').innerText = 'Sembunyikan rincian';
            } else {
                panel.setAttribute('hidden', '');
                btn.setAttribute('aria-expanded', 'false');
                btn.querySelector('span').innerText = 'Lihat rincian';
            }
        });
    });

    renderPaginationNavSurat('pagination-nav-surat', 'pagination-info-surat', totalItems, safePage, pageSizeSurat, (p) => renderUnitsTablePage(p, config));
}

function renderPaginationNavSurat(containerId, infoId, totalItems, currentPage, pageSize, onPageChange) {
    const container = document.getElementById(containerId);
    const info = document.getElementById(infoId);
    if (!container || !info) return;

    const totalPages = Math.ceil(totalItems / pageSize) || 1;
    const safePage = Math.min(Math.max(1, currentPage), totalPages);

    const startIdx = totalItems === 0 ? 0 : (safePage - 1) * pageSize + 1;
    const endIdx = Math.min(safePage * pageSize, totalItems);

    info.innerText = `Menampilkan ${startIdx} - ${endIdx} dari ${totalItems} surat tujuan`;
    container.innerHTML = '';

    if (totalPages <= 1) return;

    const prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.className = 'btn-action-sm';
    prevBtn.style.cssText = 'padding: 6px 12px; font-size: 0.8rem; background: #fff; border: 1px solid #cbd5e1; color: #475569; border-radius: 6px; cursor: pointer;';
    prevBtn.innerHTML = '&larr; Sebelumnya';
    prevBtn.disabled = safePage <= 1;
    if (safePage <= 1) {
        prevBtn.style.opacity = '0.5';
        prevBtn.style.cursor = 'not-allowed';
    } else {
        prevBtn.addEventListener('click', () => onPageChange(safePage - 1));
    }
    container.appendChild(prevBtn);

    const startPage = Math.max(1, safePage - 2);
    const endPage = Math.min(totalPages, safePage + 2);

    if (startPage > 1) {
        container.appendChild(createSuratPageButton(1, safePage === 1, onPageChange));
        if (startPage > 2) {
            const dots = document.createElement('span');
            dots.innerText = '...';
            dots.style.cssText = 'padding: 0 4px; color: #94a3b8; font-size: 0.8rem;';
            container.appendChild(dots);
        }
    }

    for (let p = startPage; p <= endPage; p++) {
        container.appendChild(createSuratPageButton(p, p === safePage, onPageChange));
    }

    if (endPage < totalPages) {
        if (endPage < totalPages - 1) {
            const dots = document.createElement('span');
            dots.innerText = '...';
            dots.style.cssText = 'padding: 0 4px; color: #94a3b8; font-size: 0.8rem;';
            container.appendChild(dots);
        }
        container.appendChild(createSuratPageButton(totalPages, safePage === totalPages, onPageChange));
    }

    const nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.className = 'btn-action-sm';
    nextBtn.style.cssText = 'padding: 6px 12px; font-size: 0.8rem; background: #fff; border: 1px solid #cbd5e1; color: #475569; border-radius: 6px; cursor: pointer;';
    nextBtn.innerHTML = 'Berikutnya &rarr;';
    nextBtn.disabled = safePage >= totalPages;
    if (safePage >= totalPages) {
        nextBtn.style.opacity = '0.5';
        nextBtn.style.cursor = 'not-allowed';
    } else {
        nextBtn.addEventListener('click', () => onPageChange(safePage + 1));
    }
    container.appendChild(nextBtn);
}

function createSuratPageButton(pageNum, isActive, onClick) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn-action-sm';
    btn.innerText = pageNum;
    if (isActive) {
        btn.style.cssText = 'padding: 6px 11px; font-size: 0.8rem; font-weight: 700; background: #004687; border: 1px solid #004687; color: #fff; border-radius: 6px; cursor: default;';
    } else {
        btn.style.cssText = 'padding: 6px 11px; font-size: 0.8rem; background: #fff; border: 1px solid #cbd5e1; color: #475569; border-radius: 6px; cursor: pointer;';
        btn.addEventListener('click', () => onClick(pageNum));
    }
    return btn;
}

/**
 * Simpan konfigurasi surat ke server
 */
async function saveSuratConfig() {
    if (!currentPeriodeId) {
        showAdminToast('Silakan pilih periode magang terlebih dahulu.', 'warning');
        return;
    }

    const rawTemplate = document.getElementById('cfg-nomor-template').value;
    const nomorTemplate = rawTemplate ? rawTemplate.replace(/[\r\n]+$/, '') : '';
    const rawStart = document.getElementById('cfg-nomor-start').value;
    const nomorStart = rawStart !== '' ? (parseInt(rawStart, 10) || 1) : 1;

    const payload = {
        periode_id: currentPeriodeId,
        nomor_surat_template: nomorTemplate,
        nomor_surat_start: nomorStart,
        tanggal_surat: document.getElementById('cfg-tanggal-surat').value.trim(),
        tahun_akademik: document.getElementById('cfg-tahun-akademik').value.trim(),
        perihal: document.getElementById('cfg-perihal').value.trim(),
        jabatan_tujuan: (document.getElementById('cfg-jabatan-tujuan')?.value ?? '').trim(),
        jabatan_penandatangan: document.getElementById('cfg-jabatan-ttd').value.trim(),
        nama_penandatangan: document.getElementById('cfg-nama-ttd').value.trim(),
        tembusan: document.getElementById('cfg-tembusan').value.trim(),
        link_data_publik: document.getElementById('cfg-link-publik').value.trim()
    };

    if (!payload.tanggal_surat || !payload.perihal || !payload.jabatan_penandatangan || !payload.nama_penandatangan) {
        showAdminToast('Mohon lengkapi seluruh isian bertanda bintang (*).', 'warning');
        return;
    }

    const btnSave = document.getElementById('btn-save-config');
    const originalText = btnSave.innerHTML;
    btnSave.disabled = true;
    btnSave.innerHTML = `<span>Menyimpan...</span>`;

    try {
        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) {
            headers['X-CSRF-Token'] = csrfToken;
        }

        const res = await fetch('/api/admin/surat/save_config.php', {
            method: 'POST',
            headers: headers,
            body: JSON.stringify(payload)
        });

        const data = await res.json();
        if (data.ok) {
            showAdminToast('Konfigurasi surat berhasil disimpan ke database!', 'success');
            currentConfig = data.config;
            updateTableNomorSuratPreview();
            
            const savedLink = (data.config && data.config.link_data_publik) ? data.config.link_data_publik : payload.link_data_publik;
            const linkInput = document.getElementById('cfg-link-publik');
            if (linkInput && savedLink) {
                linkInput.value = savedLink;
            }

            const openLinkBtn = document.getElementById('btn-open-link');
            if (openLinkBtn) {
                openLinkBtn.href = savedLink || '#';
            }
        } else {
            showAdminAlert(data.error || 'Terjadi kesalahan saat menyimpan konfigurasi surat.', 'error', 'Gagal Menyimpan');
        }
    } catch (err) {
        console.error('[hasilkan-surat.js] Error saving config:', err);
        showAdminAlert('Gagal terhubung ke server untuk menyimpan konfigurasi.', 'error', 'Kesalahan Sistem');
    } finally {
        btnSave.disabled = false;
        btnSave.innerHTML = originalText;
    }
}

/**
 * Salin link data publik ke clipboard
 */
function copyPublicLink() {
    const linkInput = document.getElementById('cfg-link-publik');
    if (!linkInput || !linkInput.value) {
        showAdminToast('Link publik belum tersedia.', 'warning');
        return;
    }

    navigator.clipboard.writeText(linkInput.value).then(() => {
        showAdminToast('Tautan publik berhasil disalin ke clipboard!', 'success');
    }).catch(() => {
        linkInput.select();
        document.execCommand('copy');
        showAdminToast('Tautan publik disalin!', 'success');
    });
}

/**
 * Download semua surat dalam satu file ZIP
 */
function downloadAllZip() {
    if (!currentPeriodeId) {
        showAdminToast('Pilih periode magang terlebih dahulu.', 'warning');
        return;
    }

    if (!currentUnits || currentUnits.length === 0) {
        showAdminAlert('Tidak ada unit dengan mahasiswa berstatus diterima pada periode ini.', 'info', 'Belum Ada Surat');
        return;
    }

    window.location.href = `/api/admin/surat/download_all.php?periode_id=${currentPeriodeId}`;
}

