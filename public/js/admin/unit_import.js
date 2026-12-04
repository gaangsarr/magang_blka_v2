/**
 * public/js/admin/unit_import.js
 * Alur 2-tahap Download Template & Import Kuota Excel BLKA (termasuk inline pembuatan entitas baru + peta Leaflet).
 */

import { showAdminAlert } from './common.js';

const TIPE_LABELS = {
    holding: 'Holding',
    subholding: 'Subholding',
    anak_perusahaan: 'Anak Perusahaan',
    unit_induk: 'Unit Induk',
    unit_pelaksana: 'Unit Pelaksana',
    unit_layanan: 'Unit Layanan',
};

const PARENT_RULES = {
    holding: [],
    subholding: ['holding'],
    anak_perusahaan: ['holding', 'subholding'],
    unit_induk: ['holding', 'subholding', 'anak_perusahaan'],
    unit_pelaksana: ['unit_induk'],
    unit_layanan: ['unit_pelaksana'],
};

function esc(val) {
    return (val ?? '').toString()
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

export function initUnitImport({ getPeriode, getCsrfToken, onImportSuccess }) {
    let selectedFile = null;
    let previewData = null;
    let previewRows = [];
    let activeTab = 'all';
    let allActiveEntities = null;

    // Instance Leaflet tunggal untuk sub-modal entitas baru
    let resolveMap = null;
    let resolveMarker = null;

    const cardKuotaMain = document.getElementById('card-kuota-main');
    const panelPreview = document.getElementById('panel-import-preview');
    const modalImport = document.getElementById('modal-import-kuota');
    const modalResolve = document.getElementById('modal-resolve-entity');
    const commitOverlay = document.getElementById('import-commit-overlay');
    const fileInput = document.getElementById('import-file-input');
    const dropzone = document.getElementById('import-dropzone');
    const btnAnalyze = document.getElementById('btn-import-analyze');
    const btnBack = document.getElementById('btn-import-back');
    const btnCommit = document.getElementById('btn-import-commit');

    if (!modalImport || !modalResolve || !panelPreview) return;

    // ── Download Template ────────────────────────────────────────────────────
    document.getElementById('btn-download-template')?.addEventListener('click', () => {
        window.location.href = '/api/admin/unit/template_excel.php';
    });

    // ── Buka & Tutup Modal Import ────────────────────────────────────────────
    document.getElementById('btn-open-import')?.addEventListener('click', openImportModal);
    document.getElementById('btn-close-import-modal')?.addEventListener('click', closeImportModal);
    document.getElementById('btn-import-cancel')?.addEventListener('click', closeImportModal);

    // ── Tutup Sub-Modal Entitas Baru ─────────────────────────────────────────
    document.getElementById('btn-close-resolve-entity')?.addEventListener('click', closeResolveModal);
    document.getElementById('btn-cancel-resolve-entity')?.addEventListener('click', closeResolveModal);

    // Keyboard Escape menutup modal paling atas (nonaktif saat commit sedang berjalan)
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (commitOverlay && !commitOverlay.classList.contains('hidden')) return;
        if (!modalResolve.classList.contains('hidden')) {
            closeResolveModal();
        } else if (!modalImport.classList.contains('hidden')) {
            closeImportModal();
        }
    });

    // ── Dropzone Interaksi (Mouse, Drag & Keyboard) ──────────────────────────
    dropzone?.addEventListener('click', () => fileInput?.click());
    dropzone?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            fileInput?.click();
        }
    });
    dropzone?.addEventListener('dragover', (e) => {
        e.preventDefault();
        dropzone.classList.add('is-dragover');
    });
    dropzone?.addEventListener('dragleave', () => dropzone.classList.remove('is-dragover'));
    dropzone?.addEventListener('drop', (e) => {
        e.preventDefault();
        dropzone.classList.remove('is-dragover');
        const file = e.dataTransfer?.files?.[0];
        if (file) setSelectedFile(file);
    });
    fileInput?.addEventListener('change', () => {
        const file = fileInput.files?.[0];
        if (file) setSelectedFile(file);
    });

    // ── Tombol Tahap 1 -> Workspace Preview Penuh & Commit ───────────────────
    btnAnalyze?.addEventListener('click', handleAnalyzeExcel);
    btnBack?.addEventListener('click', openImportModal);
    document.getElementById('btn-import-close-panel')?.addEventListener('click', closePreviewWorkspace);
    document.getElementById('btn-import-cancel-preview')?.addEventListener('click', closePreviewWorkspace);
    btnCommit?.addEventListener('click', handleCommitImport);

    // ── Filter Tab Bar ───────────────────────────────────────────────────────
    document.querySelectorAll('.import-tab').forEach((btn) => {
        btn.addEventListener('click', () => {
            activeTab = btn.dataset.tab || 'all';
            document.querySelectorAll('.import-tab').forEach((t) => {
                const isAct = t === btn;
                t.classList.toggle('active', isAct);
                t.setAttribute('aria-selected', isAct ? 'true' : 'false');
            });
            renderPreviewTable();
        });
    });

    // ── Select All Checkbox ──────────────────────────────────────────────────
    document.getElementById('chk-import-select-all')?.addEventListener('change', (e) => {
        const checked = e.target.checked;
        getFilteredRows().forEach((row) => {
            row.selected = checked;
        });
        renderPreviewTable();
    });

    // ── Sub-Modal Entitas Baru Controls ──────────────────────────────────────
    const reTipe = document.getElementById('re-tipe');
    const reParentSearch = document.getElementById('re-parent-search');
    const reLat = document.getElementById('re-lat');
    const reLng = document.getElementById('re-lng');

    reTipe?.addEventListener('change', () => populateParentOptions(reTipe.value, '', reParentSearch?.value || ''));
    reParentSearch?.addEventListener('input', () => {
        const curVal = document.getElementById('re-parent-id')?.value || '';
        populateParentOptions(reTipe?.value || '', curVal, reParentSearch.value);
    });

    document.getElementById('btn-re-geocode')?.addEventListener('click', handleGeocodeSearch);
    document.getElementById('re-geo-query')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleGeocodeSearch();
        }
    });

    [reLat, reLng].forEach((inp) => {
        inp?.addEventListener('change', () => {
            const lat = parseFloat(reLat.value);
            const lng = parseFloat(reLng.value);
            if (!Number.isNaN(lat) && !Number.isNaN(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180) {
                placeResolveMarker(lat, lng, true);
            }
        });
    });

    document.getElementById('form-resolve-entity')?.addEventListener('submit', handleSaveResolveEntity);

    // ── Functions ────────────────────────────────────────────────────────────
    function openImportModal() {
        const periode = getPeriode();
        if (!periode || !periode.id) {
            showAdminAlert('Pilih atau buat periode magang terlebih dahulu sebelum mengimpor kuota.', 'warning');
            return;
        }
        selectedFile = null;
        if (fileInput) fileInput.value = '';
        updateFileLabel();
        hideError('import-upload-error');
        if (btnAnalyze) btnAnalyze.disabled = true;
        setUploadFooterStatus('Pilih file Excel terlebih dahulu.');
        renderPeriodeBanner(periode, 'import-periode-banner');
        modalImport.classList.remove('hidden');
        dropzone?.focus();
    }

    function closeImportModal() {
        modalImport.classList.add('hidden');
    }

    function closeResolveModal() {
        modalResolve.classList.add('hidden');
    }

    function openPreviewWorkspace(periode, fileName) {
        closeImportModal();
        hideError('import-commit-error');
        activeTab = 'all';
        document.querySelectorAll('.import-tab').forEach((t) => {
            const isAll = t.dataset.tab === 'all';
            t.classList.toggle('active', isAll);
            t.setAttribute('aria-selected', isAll ? 'true' : 'false');
        });

        const metaEl = document.getElementById('import-preview-meta');
        if (metaEl) {
            metaEl.textContent = `File: ${fileName} · Periode: ${periode.nama} (${(periode.status || '').toUpperCase()})`;
        }
        renderPeriodeBanner(periode, 'import-preview-periode-banner');
        document.getElementById('import-preview-periode-banner')?.classList.remove('hidden');

        cardKuotaMain?.classList.add('hidden');
        panelPreview?.classList.remove('hidden');
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function closePreviewWorkspace() {
        panelPreview?.classList.add('hidden');
        cardKuotaMain?.classList.remove('hidden');
        previewData = null;
        previewRows = [];
        hideError('import-commit-error');
    }

    function renderPeriodeBanner(periode, targetId) {
        const banner = document.getElementById(targetId);
        if (!banner) return;
        const st = (periode.status || '').toLowerCase();
        if (st === 'dibuka') {
            banner.className = 'import-context-banner banner-warning';
            banner.innerHTML = `<strong>Periode target: ${esc(periode.nama)} (DIBUKA).</strong> Aturan pengamanan aktif: kuota unit yang sudah terisi hanya boleh ditambah, metode kuota tidak dapat diubah, dan unit aktif tidak dapat dinonaktifkan.`;
        } else {
            banner.className = 'import-context-banner banner-info';
            banner.innerHTML = `<strong>Periode target: ${esc(periode.nama)} (${esc(st.toUpperCase())}).</strong> Mode Merge/Upsert aktif: hanya unit yang diisi kuotanya di Excel yang diperbarui.`;
        }
    }

    function setSelectedFile(file) {
        hideError('import-upload-error');
        const ext = (file.name.split('.').pop() || '').toLowerCase();
        if (!['xlsx', 'xls', 'csv'].includes(ext)) {
            showError('import-upload-error', 'Format file harus .xlsx, .xls, atau .csv.');
            return;
        }
        if (file.size > 10 * 1024 * 1024) {
            showError('import-upload-error', 'Ukuran file melebihi batas maksimal 10 MB.');
            return;
        }
        selectedFile = file;
        updateFileLabel();
        if (btnAnalyze) btnAnalyze.disabled = false;
        setUploadFooterStatus(`File siap dianalisis: ${file.name}`);
    }

    function updateFileLabel() {
        const lbl = document.getElementById('import-file-label');
        const meta = document.getElementById('import-file-meta');
        if (!lbl || !meta) return;
        if (selectedFile) {
            const kb = (selectedFile.size / 1024).toFixed(1);
            lbl.textContent = selectedFile.name;
            meta.textContent = `Ukuran ${kb} KB. Klik lagi untuk mengganti file.`;
            dropzone?.classList.add('has-file');
        } else {
            lbl.textContent = 'Klik untuk memilih file atau seret file ke sini';
            meta.textContent = 'Format yang didukung: .xlsx, .xls, atau .csv (maksimal 10 MB)';
            dropzone?.classList.remove('has-file');
        }
    }

    async function ensureEntitiesLoaded() {
        if (allActiveEntities !== null) return allActiveEntities;
        try {
            const res = await fetch('/api/admin/entitas/list.php?aktif=1&all=1');
            const data = await res.json();
            allActiveEntities = (data.ok && Array.isArray(data.data)) ? data.data : [];
        } catch {
            allActiveEntities = [];
        }
        return allActiveEntities;
    }

    async function handleAnalyzeExcel() {
        const periode = getPeriode();
        if (!selectedFile || !periode?.id) return;

        hideError('import-upload-error');
        btnAnalyze.disabled = true;
        btnAnalyze.textContent = 'Menganalisis file...';
        setUploadFooterStatus('Membaca sheet Excel dan mencocokkan nama perusahaan dengan database...');

        try {
            const fd = new FormData();
            fd.append('periode_id', String(periode.id));
            fd.append('file', selectedFile);

            const [res] = await Promise.all([
                fetch('/api/admin/unit/import_preview.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': getCsrfToken() || '' },
                    body: fd,
                }),
                ensureEntitiesLoaded(),
            ]);
            const data = await res.json();

            if (!res.ok || !data.ok) {
                showError('import-upload-error', data.error || 'Gagal menganalisis file Excel.');
                setUploadFooterStatus('Perbaiki file lalu coba analisis ulang.', true);
                return;
            }

            previewData = data;
            previewRows = (data.rows || []).map((r, idx) => {
                const hasErrors = Array.isArray(r.errors) && r.errors.length > 0;
                const resolvedAction = r.match_status === 'new' ? 'new_entity' : 'existing';
                const sugParent = r.suggested_parent || null;
                return {
                    ...r,
                    _idx: idx,
                    selected: !hasErrors,
                    resolved_action: resolvedAction,
                    resolved_entitas_id: r.match_status === 'matched' ? r.entitas_id : null,
                    show_all_picker: false,
                    new_entity: {
                        nama: r.raw_nama || '',
                        singkatan: '',
                        tipe: r.suggested_tipe || '',
                        parent_id: sugParent && sugParent.id ? String(sugParent.id) : '',
                        parent_nama: sugParent && sugParent.nama ? sugParent.nama : '',
                        alamat: '',
                        latitude: '',
                        longitude: '',
                    },
                };
            });

            const skippedNote = document.getElementById('import-skipped-note');
            if (skippedNote) {
                const skip = data.summary?.skipped_empty || 0;
                skippedNote.textContent = skip > 0 ? `${skip} baris kosong dilewati` : '';
            }

            openPreviewWorkspace(periode, selectedFile.name);
            renderPreviewTable();
        } catch {
            showError('import-upload-error', 'Terjadi kesalahan jaringan saat mengunggah file Excel.');
            setUploadFooterStatus('Gagal menghubungi server.', true);
        } finally {
            btnAnalyze.disabled = !selectedFile;
            btnAnalyze.textContent = 'Analisis File Excel';
        }
    }

    function isNewEntityComplete(ent) {
        if (!ent) return false;
        const namaOk = (ent.nama || '').trim() !== '';
        const tipeOk = Boolean(ent.tipe && PARENT_RULES[ent.tipe]);
        const parentOk = ent.tipe === 'holding' ? true : Boolean(ent.parent_id);
        const alamatOk = (ent.alamat || '').trim() !== '';
        const lat = parseFloat(ent.latitude);
        const lng = parseFloat(ent.longitude);
        const coordOk = !Number.isNaN(lat) && !Number.isNaN(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180;
        return namaOk && tipeOk && parentOk && alamatOk && coordOk;
    }

    function getDuplicateEntityIdSet() {
        const counts = new Map();
        previewRows.forEach((r) => {
            if (r.selected && r.resolved_action === 'existing' && r.resolved_entitas_id) {
                const id = Number(r.resolved_entitas_id);
                counts.set(id, (counts.get(id) || 0) + 1);
            }
        });
        const dupes = new Set();
        counts.forEach((cnt, id) => {
            if (cnt > 1) dupes.add(id);
        });
        return dupes;
    }

    function getRowCategory(row) {
        if (row.resolved_action === 'new_entity') return 'new';
        if (row.match_status === 'matched' || row.resolved_entitas_id) return 'matched';
        return 'confirm';
    }

    function getRowIssues(row, dupes) {
        const issues = [...(row.errors || [])];
        if (row.resolved_action === 'existing') {
            if (!row.resolved_entitas_id) {
                issues.push('Pilih entitas DB tujuan atau ubah menjadi Entitas Baru.');
            } else if (dupes.has(Number(row.resolved_entitas_id))) {
                issues.push('Entitas DB yang sama dipilih di lebih dari 1 baris.');
            }
        } else if (!isNewEntityComplete(row.new_entity)) {
            issues.push('Data entitas baru belum lengkap (Tipe, Parent, Alamat, & Koordinat wajib diisi).');
        } else if (typeof row.new_entity.parent_id === 'string' && row.new_entity.parent_id.startsWith('batch:')) {
            const refRowNum = parseInt(row.new_entity.parent_id.slice(6), 10);
            const parentRow = previewRows.find((r) => Number(r.row_number) === refRowNum);
            if (!parentRow || !parentRow.selected || parentRow.resolved_action !== 'new_entity') {
                issues.push(`Parent dari baris #${refRowNum} tidak dicentang atau batal menjadi Entitas Baru.`);
            }
        }
        return issues;
    }

    function getFilteredRows() {
        const dupes = getDuplicateEntityIdSet();
        return previewRows.filter((row) => {
            const cat = getRowCategory(row);
            const hasHardError = (row.errors && row.errors.length > 0) ||
                (row.selected && row.resolved_action === 'existing' && row.resolved_entitas_id && dupes.has(Number(row.resolved_entitas_id)));
            if (activeTab === 'all') return true;
            if (activeTab === 'matched') return cat === 'matched';
            if (activeTab === 'confirm') return cat === 'confirm';
            if (activeTab === 'new') return cat === 'new';
            if (activeTab === 'error') return hasHardError || (row.selected && getRowIssues(row, dupes).length > 0);
            return true;
        });
    }

    function updateSummaryCounters(dupes) {
        let matched = 0;
        let confirm = 0;
        let newEnt = 0;
        let errCount = 0;
        let selectedCount = 0;
        let blockingSelected = 0;

        previewRows.forEach((r) => {
            const cat = getRowCategory(r);
            if (cat === 'matched') matched++;
            else if (cat === 'confirm') confirm++;
            else newEnt++;

            const issues = getRowIssues(r, dupes);
            if ((r.errors && r.errors.length > 0) || (r.selected && issues.length > 0)) {
                errCount++;
            }
            if (r.selected) {
                selectedCount++;
                if (issues.length > 0) blockingSelected++;
            }
        });

        const setText = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = String(val);
        };

        setText('kpi-import-matched', matched);
        setText('kpi-import-confirm', confirm);
        setText('kpi-import-new', newEnt);
        setText('kpi-import-error', errCount);
        setText('tab-count-all', previewRows.length);
        setText('tab-count-matched', matched);
        setText('tab-count-confirm', confirm);
        setText('tab-count-new', newEnt);
        setText('tab-count-error', errCount);

        if (btnCommit) {
            btnCommit.disabled = (selectedCount === 0 || blockingSelected > 0);
            btnCommit.textContent = selectedCount > 0 ? `Terapkan Alokasi (${selectedCount} Unit)` : 'Terapkan Alokasi';
        }

        if (selectedCount === 0) {
            setFooterStatus('Centang minimal 1 baris untuk menerapkan alokasi.');
        } else if (blockingSelected > 0) {
            setFooterStatus(`${blockingSelected} baris tercentang belum siap (lengkapi data atau hapus centangnya untuk dilewati).`, true);
        } else {
            setFooterStatus(`${selectedCount} baris siap diterapkan dalam satu transaksi.`);
        }
    }

    function renderPreviewTable() {
        const tbody = document.getElementById('import-preview-tbody');
        if (!tbody) return;

        const dupes = getDuplicateEntityIdSet();
        updateSummaryCounters(dupes);

        const rows = getFilteredRows();
        const selectAll = document.getElementById('chk-import-select-all');
        if (selectAll) {
            selectAll.checked = rows.length > 0 && rows.every((r) => r.selected);
        }

        if (rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="import-empty-cell">Tidak ada baris pada kategori ini.</td></tr>';
            return;
        }

        tbody.innerHTML = '';
        rows.forEach((row) => {
            const issues = getRowIssues(row, dupes);
            const tr = document.createElement('tr');
            if (!row.selected) tr.classList.add('import-row-skipped');
            else if (issues.length > 0) tr.classList.add('import-row-issue');

            const kuotaDiff = buildKuotaCellHtml(row);
            const prodiHtml = buildProdiCellHtml(row);
            const mappingHtml = buildMappingCellHtml(row);
            const statusHtml = buildStatusCellHtml(row, issues);

            tr.innerHTML = `
                <td style="text-align: center;">
                    <input type="checkbox" class="chk-import-row" ${row.selected ? 'checked' : ''} aria-label="Ikutkan baris ${row.row_number}">
                </td>
                <td class="tabular-cell" style="color: #475569; font-weight: 600;">#${row.row_number}</td>
                <td>
                    <div class="import-excel-name">${esc(row.raw_nama)}</div>
                    ${row.raw_parent ? `<div class="import-entity-meta">Parent Excel: ${esc(row.raw_parent)}</div>` : ''}
                </td>
                <td>${mappingHtml}</td>
                <td>${kuotaDiff}</td>
                <td>${prodiHtml}</td>
                <td>${statusHtml}</td>
            `;

            // Bind checkbox
            tr.querySelector('.chk-import-row')?.addEventListener('change', (e) => {
                row.selected = e.target.checked;
                renderPreviewTable();
            });

            // Bind candidate dropdown
            tr.querySelector('.sel-import-candidate')?.addEventListener('change', (e) => {
                const val = e.target.value;
                if (val === '__ALL__') {
                    row.show_all_picker = true;
                    renderPreviewTable();
                } else {
                    row.resolved_entitas_id = val ? parseInt(val, 10) : null;
                    renderPreviewTable();
                }
            });

            // Bind tombol "Jadikan Entitas Baru"
            tr.querySelector('.btn-switch-new')?.addEventListener('click', () => {
                row.resolved_action = 'new_entity';
                row.resolved_entitas_id = null;
                renderPreviewTable();
                openResolveModal(row._idx);
            });

            // Bind tombol "Cocokkan ke DB" (dari mode entitas baru)
            tr.querySelector('.btn-switch-existing')?.addEventListener('click', () => {
                row.resolved_action = 'existing';
                row.show_all_picker = true;
                renderPreviewTable();
            });

            // Bind tombol "Lengkapi / Ubah Data & Peta"
            tr.querySelector('.btn-open-resolve')?.addEventListener('click', () => {
                openResolveModal(row._idx);
            });

            tbody.appendChild(tr);
        });
    }

    function buildMappingCellHtml(row) {
        if (row.resolved_action === 'new_entity') {
            const complete = isNewEntityComplete(row.new_entity);
            const ent = row.new_entity;
            const detail = complete
                ? `<div class="import-entity-meta">${esc(TIPE_LABELS[ent.tipe] || ent.tipe)}${ent.parent_nama ? ' · ' + esc(ent.parent_nama) : ''}</div>
                   <div class="import-entity-coords">${Number(ent.latitude).toFixed(5)}, ${Number(ent.longitude).toFixed(5)}</div>`
                : `<div class="import-entity-meta">Belum terdaftar di database. Lengkapi hierarki, alamat, & peta.</div>`;

            return `
                <div class="import-mapping-box">
                    <div class="import-mapping-actions">
                        <button type="button" class="btn-inline-resolve btn-open-resolve ${complete ? 'is-complete' : ''}">
                            ${complete ? 'Ubah Data & Peta' : 'Lengkapi Data & Peta'}
                        </button>
                        <button type="button" class="btn-inline-link btn-switch-existing">Cocokkan ke DB</button>
                    </div>
                    ${detail}
                </div>
            `;
        }

        // Exact matched
        if (row.match_status === 'matched' && row.matched_entity && !row.show_all_picker) {
            return `
                <div class="import-entity-name">${esc(row.matched_entity.nama)}</div>
                <div class="import-entity-meta">${esc(TIPE_LABELS[row.matched_entity.tipe] || row.matched_entity.tipe)}${row.matched_entity.nama_parent ? ' · ' + esc(row.matched_entity.nama_parent) : ''}</div>
            `;
        }

        // Fuzzy / Ambiguous / Manual DB picker
        const options = row.show_all_picker
            ? (allActiveEntities || []).map((e) => ({
                entitas_id: Number(e.id),
                nama: e.nama,
                tipe: e.tipe,
                nama_parent: e.nama_parent || '',
                score: null,
            }))
            : (row.candidates || []);

        const optsHtml = options.map((c) => {
            const sel = Number(row.resolved_entitas_id) === Number(c.entitas_id) ? 'selected' : '';
            const suffix = [TIPE_LABELS[c.tipe] || c.tipe, c.nama_parent, c.score ? `${c.score}%` : ''].filter(Boolean).join(' · ');
            return `<option value="${c.entitas_id}" ${sel}>${esc(c.nama)} (${esc(suffix)})</option>`;
        }).join('');

        const moreOpt = !row.show_all_picker ? '<option value="__ALL__">Cari dari semua entitas DB...</option>' : '';

        return `
            <div class="import-mapping-box">
                <select class="import-inline-select sel-import-candidate" aria-label="Pilih entitas DB untuk ${esc(row.raw_nama)}">
                    <option value="">-- Pilih entitas DB --</option>
                    ${optsHtml}
                    ${moreOpt}
                </select>
                <div class="import-mapping-actions">
                    <button type="button" class="btn-inline-link btn-switch-new">Jadikan Entitas Baru</button>
                </div>
            </div>
        `;
    }

    function buildKuotaCellHtml(row) {
        const modeLabel = row.tipe_kuota === 'breakdown'
            ? '<span class="import-mode-pill mode-breakdown">Breakdown</span>'
            : '<span class="import-mode-pill mode-pool">Keseluruhan</span>';

        let quotaLine = `<strong class="tabular-cell">${row.kuota_total} slot</strong>`;
        if (row.existing_kuota && row.resolved_action === 'existing') {
            quotaLine = `<span class="tabular-cell" style="color: #475569;">${row.existing_kuota.kuota_total} &rarr;</span> <strong class="tabular-cell">${row.kuota_total} slot</strong>`;
        } else if (row.kuota_total === 0) {
            quotaLine = '<strong class="tabular-cell" style="color: #991B1B;">0 (Nonaktif)</strong>';
        }

        return `<div>${quotaLine}</div><div style="margin-top: 4px;">${modeLabel}</div>`;
    }

    function buildProdiCellHtml(row) {
        const labels = Array.isArray(row.prodi_labels) ? row.prodi_labels : [];
        const shown = labels.slice(0, 2).map((l) => `<span class="import-mini-tag">${esc(l)}</span>`).join('');
        const extra = labels.length > 2 ? `<span class="import-mini-tag">+${labels.length - 2} prodi</span>` : '';
        const pemText = row.peminatan_is_auto
            ? `${row.peminatan_count} peminatan (otomatis)`
            : `${row.peminatan_count} peminatan`;

        return `
            <div class="import-tag-wrap">${shown}${extra}</div>
            <div class="import-entity-meta" style="margin-top: 3px;">${esc(pemText)}</div>
        `;
    }

    function buildStatusCellHtml(row, issues) {
        if (!row.selected) {
            return '<span class="import-pill pill-muted">Dilewati</span>';
        }
        if (issues.length > 0) {
            const list = issues.map((msg) => `<li>${esc(msg)}</li>`).join('');
            return `<span class="import-pill pill-danger">Perlu Aksi</span><ul class="import-issue-list">${list}</ul>`;
        }
        if (row.resolved_action === 'new_entity') {
            return '<span class="import-pill pill-info">Entitas Baru Siap</span>';
        }
        return '<span class="import-pill pill-success">Siap Disimpan</span>';
    }

    function normalizeSimple(str) {
        return (str || '').toString().toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
    }

    function findBatchParentRow(rawParent, excludeRowIdx) {
        const normP = normalizeSimple(rawParent);
        if (!normP) return null;
        return previewRows.find((r) => {
            if (r._idx === excludeRowIdx || r.resolved_action !== 'new_entity') return false;
            const n1 = normalizeSimple(r.new_entity?.nama || '');
            const n2 = normalizeSimple(r.raw_nama || '');
            return (n1 && n1 === normP) || (n2 && n2 === normP);
        }) || null;
    }

    // ── Sub-Modal Resolve Entitas Baru + Leaflet Map ─────────────────────────
    async function openResolveModal(rowIdx) {
        const row = previewRows[rowIdx];
        if (!row) return;

        await ensureEntitiesLoaded();
        hideError('re-form-error');

        const ent = row.new_entity;
        // Fallback prefill dari suggested_parent (DB) atau sesama Entitas Baru di batch Excel ini
        if (!ent.tipe && row.suggested_tipe) {
            ent.tipe = row.suggested_tipe;
        }
        if (!ent.parent_id && row.suggested_parent && row.suggested_parent.id) {
            ent.parent_id = String(row.suggested_parent.id);
            ent.parent_nama = row.suggested_parent.nama || '';
        }
        if (!ent.parent_id && row.raw_parent) {
            const batchParent = findBatchParentRow(row.raw_parent, rowIdx);
            if (batchParent) {
                const bpTipe = batchParent.new_entity?.tipe || batchParent.suggested_tipe || '';
                if (!ent.tipe) {
                    if (bpTipe === 'unit_pelaksana') ent.tipe = 'unit_layanan';
                    else if (bpTipe === 'unit_induk') ent.tipe = 'unit_pelaksana';
                    else if (bpTipe === 'anak_perusahaan') ent.tipe = 'unit_induk';
                }
                const allowed = PARENT_RULES[ent.tipe] || [];
                if (!bpTipe || allowed.includes(bpTipe)) {
                    ent.parent_id = `batch:${batchParent.row_number}`;
                    ent.parent_nama = `[Baru di Excel] ${batchParent.new_entity?.nama || batchParent.raw_nama}`;
                }
            }
        }

        document.getElementById('re-row-index').value = String(rowIdx);
        document.getElementById('re-nama').value = ent.nama || row.raw_nama || '';
        document.getElementById('re-singkatan').value = ent.singkatan || '';
        document.getElementById('re-tipe').value = ent.tipe || '';
        const prefillSearch = (!ent.parent_id && row.raw_parent) ? row.raw_parent : '';
        document.getElementById('re-parent-search').value = prefillSearch;
        populateParentOptions(ent.tipe || '', ent.parent_id || '', prefillSearch);
        document.getElementById('re-alamat').value = ent.alamat || '';
        document.getElementById('re-geo-query').value = ent.alamat || ent.nama || row.raw_nama || '';
        document.getElementById('re-lat').value = ent.latitude !== '' ? String(ent.latitude) : '';
        document.getElementById('re-lng').value = ent.longitude !== '' ? String(ent.longitude) : '';
        setGeoStatus('Klik peta, geser pin, atau gunakan tombol Cari di Peta untuk menentukan koordinat.');

        modalResolve.classList.remove('hidden');

        // Init atau refresh peta Leaflet
        initOrResetResolveMap(ent.latitude, ent.longitude);
        document.getElementById('re-nama')?.focus();
    }

    function populateParentOptions(tipe, selectedParentId, searchQuery) {
        const group = document.getElementById('re-parent-group');
        const sel = document.getElementById('re-parent-id');
        if (!sel || !group) return;

        if (tipe === 'holding') {
            group.style.opacity = '0.5';
            sel.required = false;
            sel.disabled = true;
            sel.innerHTML = '<option value="">Holding tidak memiliki parent</option>';
            return;
        }

        group.style.opacity = '1';
        sel.required = true;
        sel.disabled = false;

        const allowed = PARENT_RULES[tipe] || [];
        if (!tipe || allowed.length === 0) {
            sel.innerHTML = '<option value="">Pilih tingkat hierarki terlebih dahulu</option>';
            return;
        }

        const q = (searchQuery || '').trim().toLowerCase();
        const activeRowIdx = parseInt(document.getElementById('re-row-index')?.value || '-1', 10);

        // 1. Kandidat sesama Entitas Baru pada file Excel yang sama
        const batchParents = (previewRows || []).filter((r) => {
            if (r._idx === activeRowIdx || r.resolved_action !== 'new_entity') return false;
            const rTipe = r.new_entity?.tipe || r.suggested_tipe || '';
            if (!allowed.includes(rTipe)) return false;
            const rNama = (r.new_entity?.nama || r.raw_nama || '').toLowerCase();
            return !q || rNama.includes(q);
        });

        // 2. Kandidat dari master DB
        const filtered = (allActiveEntities || []).filter((e) => {
            if (!allowed.includes(e.tipe)) return false;
            if (!q) return true;
            return (e.nama || '').toLowerCase().includes(q) || (e.singkatan || '').toLowerCase().includes(q);
        });

        sel.innerHTML = '<option value="">-- Pilih Parent Entitas --</option>';

        batchParents.forEach((bp) => {
            const val = `batch:${bp.row_number}`;
            const bpTipe = bp.new_entity?.tipe || bp.suggested_tipe || '';
            const opt = document.createElement('option');
            opt.value = val;
            opt.textContent = `[Baru di Excel #${bp.row_number}] ${bp.new_entity?.nama || bp.raw_nama} (${TIPE_LABELS[bpTipe] || bpTipe})`;
            if (String(selectedParentId) === val) {
                opt.selected = true;
            }
            sel.appendChild(opt);
        });

        filtered.forEach((p) => {
            const opt = document.createElement('option');
            opt.value = String(p.id);
            opt.textContent = `${p.nama} (${TIPE_LABELS[p.tipe] || p.tipe})`;
            if (String(selectedParentId) === String(p.id)) {
                opt.selected = true;
            }
            sel.appendChild(opt);
        });
    }

    function initOrResetResolveMap(latVal, lngVal) {
        if (typeof window.L === 'undefined') {
            setGeoStatus('Library peta Leaflet tidak termuat. Masukkan Latitude dan Longitude secara manual.', true);
            return;
        }

        const defaultCoords = [-6.1751, 106.8272];
        const hasCoords = latVal !== '' && lngVal !== '' && !Number.isNaN(parseFloat(latVal)) && !Number.isNaN(parseFloat(lngVal));
        const target = hasCoords ? [parseFloat(latVal), parseFloat(lngVal)] : defaultCoords;

        if (!resolveMap) {
            resolveMap = window.L.map('re-map').setView(target, hasCoords ? 15 : 11);
            window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors',
            }).addTo(resolveMap);

            resolveMap.on('click', (e) => {
                placeResolveMarker(e.latlng.lat, e.latlng.lng, false);
                syncLatLngInputs(e.latlng.lat, e.latlng.lng);
            });
        } else {
            resolveMap.setView(target, hasCoords ? 15 : 11);
        }

        if (hasCoords) {
            placeResolveMarker(target[0], target[1], false);
        } else if (resolveMarker) {
            resolveMap.removeLayer(resolveMarker);
            resolveMarker = null;
        }

        setTimeout(() => resolveMap?.invalidateSize(), 120);
    }

    function placeResolveMarker(lat, lng, pan) {
        if (!resolveMap || typeof window.L === 'undefined') return;
        if (resolveMarker) {
            resolveMarker.setLatLng([lat, lng]);
        } else {
            resolveMarker = window.L.marker([lat, lng], { draggable: true }).addTo(resolveMap);
            resolveMarker.on('dragend', () => {
                const pos = resolveMarker.getLatLng();
                syncLatLngInputs(pos.lat, pos.lng);
            });
        }
        if (pan) {
            resolveMap.setView([lat, lng], 16);
        }
    }

    function syncLatLngInputs(lat, lng) {
        const latInp = document.getElementById('re-lat');
        const lngInp = document.getElementById('re-lng');
        if (latInp) latInp.value = Number(lat).toFixed(7);
        if (lngInp) lngInp.value = Number(lng).toFixed(7);
    }

    async function handleGeocodeSearch() {
        const query = (document.getElementById('re-geo-query')?.value || '').trim();
        const btn = document.getElementById('btn-re-geocode');
        if (!query) {
            setGeoStatus('Masukkan nama kantor atau alamat untuk dicari di peta.', true);
            return;
        }

        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Mencari...';
        }
        setGeoStatus('Mencari lokasi di OpenStreetMap (Nominatim)...');

        try {
            let res = await fetch(`https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=id&q=${encodeURIComponent(query)}`);
            let data = await res.json();

            if (!Array.isArray(data) || data.length === 0) {
                res = await fetch(`https://nominatim.openstreetmap.org/search?format=json&limit=1&q=${encodeURIComponent(query)}`);
                data = await res.json();
            }

            if (Array.isArray(data) && data.length > 0) {
                const hit = data[0];
                const lat = parseFloat(hit.lat);
                const lng = parseFloat(hit.lon);
                placeResolveMarker(lat, lng, true);
                syncLatLngInputs(lat, lng);

                const alamatEl = document.getElementById('re-alamat');
                if (alamatEl && !alamatEl.value.trim() && hit.display_name) {
                    alamatEl.value = hit.display_name;
                }
                setGeoStatus(`Lokasi ditemukan: ${hit.display_name}`);
            } else {
                setGeoStatus('Lokasi tidak ditemukan. Coba tambahkan nama kota/kecamatan atau klik langsung pada peta.', true);
            }
        } catch {
            setGeoStatus('Gagal menghubungi layanan Nominatim. Klik langsung pada peta atau isi koordinat manual.', true);
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Cari di Peta';
            }
        }
    }

    function handleSaveResolveEntity(e) {
        e.preventDefault();
        hideError('re-form-error');

        const rowIdx = parseInt(document.getElementById('re-row-index').value, 10);
        const row = previewRows[rowIdx];
        if (!row) return;

        const nama = (document.getElementById('re-nama').value || '').trim();
        const singkatan = (document.getElementById('re-singkatan').value || '').trim();
        const tipe = document.getElementById('re-tipe').value || '';
        const parentSel = document.getElementById('re-parent-id');
        const parentId = tipe === 'holding' ? '' : (parentSel?.value || '');
        const parentNama = tipe === 'holding' ? '' : (parentSel?.selectedOptions?.[0]?.textContent || '');
        const alamat = (document.getElementById('re-alamat').value || '').trim();
        const lat = parseFloat(document.getElementById('re-lat').value);
        const lng = parseFloat(document.getElementById('re-lng').value);

        if (!nama || !tipe || (tipe !== 'holding' && !parentId) || !alamat) {
            showError('re-form-error', 'Nama entitas, tingkat hierarki, parent, dan alamat lengkap wajib diisi.');
            return;
        }
        if (Number.isNaN(lat) || Number.isNaN(lng) || lat < -90 || lat > 90 || lng < -180 || lng > 180) {
            showError('re-form-error', 'Koordinat Latitude (-90 s.d. 90) dan Longitude (-180 s.d. 180) wajib diisi valid.');
            return;
        }

        row.new_entity = {
            nama,
            singkatan,
            tipe,
            parent_id: !parentId ? null : (parentId.startsWith('batch:') ? parentId : parseInt(parentId, 10)),
            parent_nama: parentNama,
            alamat,
            latitude: Number(lat.toFixed(7)),
            longitude: Number(lng.toFixed(7)),
        };

        closeResolveModal();
        renderPreviewTable();
    }

    // ── Commit ke Backend ────────────────────────────────────────────────────
    async function handleCommitImport() {
        const periode = getPeriode();
        if (!periode?.id) return;

        hideError('import-commit-error');
        const dupes = getDuplicateEntityIdSet();
        const selectedRows = previewRows.filter((r) => r.selected);

        if (selectedRows.length === 0) {
            showError('import-commit-error', 'Pilih minimal 1 baris untuk diterapkan.');
            return;
        }

        const invalid = selectedRows.find((r) => getRowIssues(r, dupes).length > 0);
        if (invalid) {
            showError('import-commit-error', `Baris #${invalid.row_number} (${invalid.raw_nama}) masih memiliki masalah yang perlu diselesaikan.`);
            return;
        }

        const payloadItems = selectedRows.map((r) => ({
            row_number: r.row_number,
            action: r.resolved_action,
            entitas_id: r.resolved_action === 'existing' ? r.resolved_entitas_id : null,
            new_entity: r.resolved_action === 'new_entity' ? r.new_entity : null,
            kuota_total: r.kuota_total,
            tipe_kuota: r.tipe_kuota,
            prodi_ids: r.prodi_ids,
            prodi_allocations: r.prodi_allocations,
            peminatan_ids: r.peminatan_ids,
        }));

        let loadingTimerId = null;
        const onBeforeUnload = (ev) => {
            ev.preventDefault();
            ev.returnValue = '';
        };

        const showCommitLoading = (count, newCount) => {
            const titleEl = document.getElementById('import-loading-title');
            const descEl = document.getElementById('import-loading-desc');
            const countEl = document.getElementById('import-loading-count');
            const timerEl = document.getElementById('import-loading-timer');
            const startedAt = Date.now();

            if (titleEl) titleEl.textContent = 'Menyimpan Alokasi ke Database...';
            if (descEl) {
                descEl.textContent = newCount > 0
                    ? `Membuat ${newCount} entitas baru dan menyimpan kuota ${count} unit secara atomik.`
                    : `Menyimpan alokasi kuota, prodi, dan peminatan untuk ${count} unit secara atomik.`;
            }
            if (countEl) countEl.textContent = `${count} unit`;
            if (timerEl) timerEl.textContent = '0 dtk';

            commitOverlay?.classList.remove('hidden');
            window.addEventListener('beforeunload', onBeforeUnload);
            loadingTimerId = window.setInterval(() => {
                if (timerEl) {
                    const sec = Math.floor((Date.now() - startedAt) / 1000);
                    timerEl.textContent = `${sec} dtk`;
                }
            }, 500);
        };

        const hideCommitLoading = () => {
            if (loadingTimerId !== null) {
                clearInterval(loadingTimerId);
                loadingTimerId = null;
            }
            window.removeEventListener('beforeunload', onBeforeUnload);
            commitOverlay?.classList.add('hidden');
        };

        const newEntityCount = payloadItems.filter((it) => it.action === 'new_entity').length;
        btnCommit.disabled = true;
        btnCommit.textContent = 'Menyimpan alokasi...';
        setFooterStatus('Menyimpan entitas baru dan alokasi kuota dalam satu transaksi database...');
        showCommitLoading(payloadItems.length, newEntityCount);

        try {
            const res = await fetch('/api/admin/unit/import_commit.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': getCsrfToken() || '',
                },
                body: JSON.stringify({
                    periode_id: periode.id,
                    items: payloadItems,
                }),
            });
            const data = await res.json();

            if (!res.ok || !data.ok) {
                showError('import-commit-error', data.error || 'Gagal menyimpan hasil import.');
                setFooterStatus('Import dibatalkan secara otomatis karena ada error validasi.', true);
                return;
            }

            // Reset cache entitas aktif jika ada entitas baru dibuat
            if (data.stats?.entities_created > 0) {
                allActiveEntities = null;
            }

            closePreviewWorkspace();
            const titleEl = document.getElementById('import-loading-title');
            if (titleEl) titleEl.textContent = 'Memuat Ulang Daftar Kuota...';
            if (typeof onImportSuccess === 'function') {
                await onImportSuccess(periode.id);
            }
            hideCommitLoading();
            showAdminAlert(data.message || 'Import kuota berhasil disimpan.', 'success');
        } catch {
            showError('import-commit-error', 'Kesalahan jaringan saat menyimpan hasil import.');
            setFooterStatus('Gagal menghubungi server.', true);
        } finally {
            hideCommitLoading();
            if (!panelPreview.classList.contains('hidden')) {
                renderPreviewTable();
            }
        }
    }

    function setUploadFooterStatus(msg, isDanger = false) {
        const el = document.getElementById('import-footer-status');
        if (!el) return;
        el.textContent = msg;
        el.classList.toggle('is-danger', Boolean(isDanger));
    }

    function setFooterStatus(msg, isDanger = false) {
        const el = document.getElementById('import-preview-status');
        if (!el) return;
        el.textContent = msg;
        el.classList.toggle('is-danger', Boolean(isDanger));
    }

    function setGeoStatus(msg, isError = false) {
        const el = document.getElementById('re-geo-status');
        if (!el) return;
        el.textContent = msg;
        el.classList.toggle('is-error', Boolean(isError));
    }

    function showError(id, msg) {
        const el = document.getElementById(id);
        if (!el) return;
        el.textContent = msg;
        el.classList.remove('hidden');
    }

    function hideError(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.textContent = '';
        el.classList.add('hidden');
    }
}
