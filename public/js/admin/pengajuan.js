import { showAdminAlert, showAdminConfirm, showAdminToast } from './common.js';

let csrfToken = null;
let selectedPeriodeId = '';
let selectedStatus = 'pengajuan';
let searchQuery = '';
let currentPage = 1;
let totalPages = 1;
let currentRows = [];
let currentReviewRow = null;
let allActiveEntities = null;
let searchTimer = null;

const PARENT_RULES = {
    holding: [],
    subholding: ['holding'],
    anak_perusahaan: ['holding', 'subholding'],
    unit_induk: ['holding', 'subholding', 'anak_perusahaan'],
    unit_pelaksana: ['unit_induk'],
    unit_layanan: ['unit_pelaksana']
};

function escapeHtml(str) {
    if (!str && str !== 0) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function formatProgram(prog) {
    const map = {
        '1_bulan': '1 Bulan',
        '3_bulan': '3 Bulan',
        '4_bulan': '4 Bulan',
        '5_bulan': '5 Bulan (KRS)'
    };
    return map[prog] || prog || '-';
}

function buildDocLinkHtml(path, label, downloadEndpoint, pendaftaranId, pillClass) {
    if (!path) return '';
    const isUrl = typeof path === 'string' && (path.startsWith('http://') || path.startsWith('https://'));
    const href = isUrl ? path : `${downloadEndpoint}?pendaftaran_id=${pendaftaranId}`;
    return `<a href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer" class="btn-doc-pill ${pillClass}">${escapeHtml(label)}</a>`;
}

document.addEventListener('DOMContentLoaded', async () => {
    try {
        const authRes = await fetch('/api/admin/status.php');
        const authData = await authRes.json();
        if (!authRes.ok || !authData.authenticated) {
            window.location.href = '/admin/login.html';
            return;
        }
        csrfToken = authData.csrf_token || null;

        const admin = authData.admin || authData;
        const role = admin.role || authData.role || '';
        if (!['super_admin', 'superadmin', 'admin_blka', 'admin'].includes(role)) {
            window.location.href = '/admin/index.html';
            return;
        }
    } catch (e) {
        window.location.href = '/admin/login.html';
        return;
    }

    // Baca query param opsional (mis. redirect dari Penetapan)
    const params = new URLSearchParams(window.location.search);
    if (params.get('periode_id')) selectedPeriodeId = params.get('periode_id');
    if (params.get('search')) {
        searchQuery = params.get('search').trim();
        const searchEl = document.getElementById('search-pengajuan');
        if (searchEl) searchEl.value = searchQuery;
    }

    bindEvents();
    await loadPengajuanList(1);
});

function bindEvents() {
    const periodeSelect = document.getElementById('filter-periode');
    if (periodeSelect) {
        periodeSelect.addEventListener('change', () => {
            selectedPeriodeId = periodeSelect.value;
            loadPengajuanList(1);
        });
    }

    document.querySelectorAll('.pengajuan-tab').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.pengajuan-tab').forEach(b => {
                b.classList.remove('active');
                b.setAttribute('aria-selected', 'false');
            });
            btn.classList.add('active');
            btn.setAttribute('aria-selected', 'true');
            selectedStatus = btn.dataset.status || 'pengajuan';
            loadPengajuanList(1);
        });
    });

    const searchInput = document.getElementById('search-pengajuan');
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                searchQuery = searchInput.value.trim();
                loadPengajuanList(1);
            }, 350);
        });
    }

    const btnPrev = document.getElementById('btn-prev-page');
    const btnNext = document.getElementById('btn-next-page');
    if (btnPrev) btnPrev.addEventListener('click', () => { if (currentPage > 1) loadPengajuanList(currentPage - 1); });
    if (btnNext) btnNext.addEventListener('click', () => { if (currentPage < totalPages) loadPengajuanList(currentPage + 1); });

    const modal = document.getElementById('modal-tinjau-pengajuan');
    const btnCloseX = document.getElementById('btn-close-tinjau-x');
    const btnCloseFooter = document.getElementById('btn-close-tinjau-footer');
    if (btnCloseX) btnCloseX.addEventListener('click', closeTinjauModal);
    if (btnCloseFooter) btnCloseFooter.addEventListener('click', closeTinjauModal);
    if (modal) {
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closeTinjauModal();
        });
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
            closeTinjauModal();
        }
    });

    const btnAcc = document.getElementById('btn-acc-pengajuan');
    const btnTolak = document.getElementById('btn-tolak-pengajuan');
    if (btnAcc) btnAcc.addEventListener('click', () => handleProsesKeputusan('acc'));
    if (btnTolak) btnTolak.addEventListener('click', () => handleProsesKeputusan('tolak'));

    document.querySelectorAll('input[name="mapper_unit_mode"]').forEach(radio => {
        radio.addEventListener('change', syncMapperModeUI);
    });
    const mapperSearch = document.getElementById('mapper-entitas-search');
    if (mapperSearch) {
        mapperSearch.addEventListener('input', () => renderMapperEntityOptions(mapperSearch.value.trim()));
    }
    const mapperTipe = document.getElementById('mapper-new-tipe');
    if (mapperTipe) {
        mapperTipe.addEventListener('change', populateMapperParentOptions);
    }
}

async function ensureActiveEntitiesLoaded() {
    if (Array.isArray(allActiveEntities)) return allActiveEntities;
    try {
        const res = await fetch('/api/admin/entitas/list.php?all=1&aktif=1');
        const json = await res.json();
        if (res.ok && json.ok && Array.isArray(json.data)) {
            allActiveEntities = json.data;
            return allActiveEntities;
        }
    } catch (_) {}
    allActiveEntities = [];
    return allActiveEntities;
}

function getSelectedMapperMode() {
    const checked = document.querySelector('input[name="mapper_unit_mode"]:checked');
    return checked ? checked.value : 'link';
}

function syncMapperModeUI() {
    const mode = getSelectedMapperMode();
    document.getElementById('mapper-panel-link')?.classList.toggle('hidden', mode !== 'link');
    document.getElementById('mapper-panel-create')?.classList.toggle('hidden', mode !== 'create');
    if (mode === 'create') {
        populateMapperParentOptions();
    }
    updateAccButtonLabel();
}

function renderMapperEntityOptions(query = '') {
    const sel = document.getElementById('mapper-entitas-select');
    if (!sel) return;
    const list = Array.isArray(allActiveEntities) ? allActiveEntities : [];
    const q = query.toLowerCase();
    const currentVal = sel.value;

    const filtered = q
        ? list.filter(e =>
            (e.nama || '').toLowerCase().includes(q) ||
            (e.singkatan || '').toLowerCase().includes(q) ||
            (e.nama_parent || '').toLowerCase().includes(q)
        )
        : list;

    const limited = filtered.slice(0, 250);
    let html = '<option value="">Pilih entitas PLN yang sesuai...</option>';
    limited.forEach(e => {
        const parentStr = e.nama_parent ? ` - ${e.nama_parent}` : '';
        html += `<option value="${e.id}">${escapeHtml(e.nama)}${escapeHtml(parentStr)}</option>`;
    });
    if (filtered.length > 250) {
        html += `<option value="" disabled>... dan ${filtered.length - 250} lainnya (ketik kata kunci pencarian)</option>`;
    }
    sel.innerHTML = html;
    if (currentVal && filtered.some(e => String(e.id) === String(currentVal))) {
        sel.value = currentVal;
    }
}

function populateMapperParentOptions() {
    const tipe = document.getElementById('mapper-new-tipe')?.value || 'unit_pelaksana';
    const parentGroup = document.getElementById('mapper-new-parent-group');
    const sel = document.getElementById('mapper-new-parent');
    if (!sel || !parentGroup) return;

    const allowed = PARENT_RULES[tipe] || [];
    if (allowed.length === 0) {
        parentGroup.classList.add('hidden');
        sel.innerHTML = '<option value="">Tidak perlu induk (Holding)</option>';
        return;
    }

    parentGroup.classList.remove('hidden');
    const list = (Array.isArray(allActiveEntities) ? allActiveEntities : []).filter(e => allowed.includes(e.tipe));
    let html = '<option value="">Pilih entitas induk...</option>';
    list.forEach(e => {
        const label = e.singkatan ? `${e.nama} (${e.singkatan})` : e.nama;
        html += `<option value="${e.id}">${escapeHtml(label)}</option>`;
    });
    sel.innerHTML = html;
}

function updateAccButtonLabel() {
    const btnAcc = document.getElementById('btn-acc-pengajuan');
    if (!btnAcc || !currentReviewRow) return;

    if (currentReviewRow.unit_source === 'unit_baru') {
        btnAcc.innerText = getSelectedMapperMode() === 'create'
            ? 'Buat Entitas & ACC'
            : 'Tautkan & ACC Pengajuan';
    } else if (currentReviewRow.unit_source === 'terdaftar_kuota_nol') {
        btnAcc.innerText = 'ACC & Aktifkan Unit';
    } else if (currentReviewRow.akan_over_kuota) {
        btnAcc.innerText = 'ACC Pengajuan (Over Kuota)';
    } else {
        btnAcc.innerText = 'ACC Pengajuan (Kuota -1)';
    }
}

async function loadPengajuanList(page = 1) {
    currentPage = page;
    const tbody = document.getElementById('tbody-pengajuan');
    if (tbody) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; color: #64748b; padding: 28px;">Memuat data pengajuan...</td></tr>';
    }

    const qs = new URLSearchParams({
        page: String(page),
        per_page: '25',
        status: selectedStatus
    });
    if (selectedPeriodeId) qs.set('periode_id', selectedPeriodeId);
    if (searchQuery) qs.set('search', searchQuery);

    try {
        const res = await fetch(`/api/admin/pengajuan/list.php?${qs.toString()}`);
        const json = await res.json();
        if (!res.ok || !json.ok) {
            throw new Error(json.error || 'Gagal memuat daftar pengajuan.');
        }

        // Isi dropdown periode
        const periodeSelect = document.getElementById('filter-periode');
        if (periodeSelect && Array.isArray(json.all_periode)) {
            const activeId = json.periode_terpilih ? String(json.periode_terpilih.id) : '';
            selectedPeriodeId = activeId;
            periodeSelect.innerHTML = json.all_periode.map(p =>
                `<option value="${p.id}" ${String(p.id) === activeId ? 'selected' : ''}>${escapeHtml(p.nama)} (${escapeHtml(p.status)})</option>`
            ).join('') || '<option value="">Belum ada periode</option>';
        }

        // Info pengaturan fitur
        const metaEl = document.getElementById('info-pengajuan-meta');
        if (metaEl && json.pengajuan_settings) {
            const st = json.pengajuan_settings;
            metaEl.innerHTML = st.aktif
                ? `Halaman Pengajuan Mandiri: <strong style="color: #047857;">Aktif</strong> (diprioritaskan saat seleksi sebelum pendaftar reguler)`
                : `Halaman Pengajuan Mandiri: <strong style="color: #991B1B;">Nonaktif</strong> (mahasiswa tidak dapat mengirim pengajuan mandiri baru)`;
        }

        // KPI & tab counters
        const stats = json.stats || { menunggu: 0, disetujui: 0, ditolak: 0, total: 0 };
        setText('kpi-menunggu', stats.menunggu);
        setText('kpi-disetujui', stats.disetujui);
        setText('kpi-ditolak', stats.ditolak);
        setText('tab-count-menunggu', stats.menunggu);
        setText('tab-count-disetujui', stats.disetujui);
        setText('tab-count-ditolak', stats.ditolak);
        setText('tab-count-total', stats.total);

        currentRows = json.data || [];
        renderTable(currentRows);

        const pag = json.pagination || { total: 0, page: 1, per_page: 25, total_pages: 1 };
        totalPages = pag.total_pages || 1;
        const start = pag.total === 0 ? 0 : (pag.page - 1) * pag.per_page + 1;
        const end = Math.min(pag.page * pag.per_page, pag.total);
        setText('pengajuan-page-info', pag.total === 0 ? 'Menampilkan 0 data' : `Menampilkan ${start}-${end} dari ${pag.total} pengajuan`);
        setText('pengajuan-page-num', `Halaman ${pag.page} / ${totalPages}`);

        const btnPrev = document.getElementById('btn-prev-page');
        const btnNext = document.getElementById('btn-next-page');
        if (btnPrev) btnPrev.disabled = pag.page <= 1;
        if (btnNext) btnNext.disabled = pag.page >= totalPages;
    } catch (err) {
        if (tbody) {
            tbody.innerHTML = `<tr><td colspan="6" style="text-align: center; color: #991b1b; padding: 28px;">${escapeHtml(err.message || 'Gagal memuat data.')}</td></tr>`;
        }
    }
}

function setText(id, val) {
    const el = document.getElementById(id);
    if (el) el.innerText = String(val);
}

function renderTable(rows) {
    const tbody = document.getElementById('tbody-pengajuan');
    if (!tbody) return;

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; color: #64748b; padding: 32px;">Belum ada data pengajuan untuk filter ini.</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map(r => {
        let statusPill = '<span class="badge-status badge-pengajuan">Menunggu Verifikasi</span>';
        if (r.status === 'ditolak') {
            statusPill = '<span class="badge-status badge-ditutup">Ditolak</span>';
        } else if (r.status === 'diterima' || r.status === 'dipindahkan' || r.status === 'diverifikasi') {
            statusPill = '<span class="badge-status badge-dibuka">Disetujui (ACC)</span>';
        }

        const docs = [
            buildDocLinkHtml(r.transkrip_path, 'Transkrip', '/api/admin/transkrip/download.php', r.pendaftaran_id, 'pill-transkrip'),
            buildDocLinkHtml(r.cv_path, 'CV', '/api/admin/cv/download.php', r.pendaftaran_id, 'pill-cv'),
            buildDocLinkHtml(r.porto_path, 'Porto', '/api/admin/porto/download.php', r.pendaftaran_id, 'pill-porto'),
            r.linkedin_link ? `<a href="${escapeHtml(r.linkedin_link)}" target="_blank" rel="noopener noreferrer" class="btn-doc-pill pill-linkedin">LinkedIn</a>` : '',
            r.pengajuan_bukti_link ? `<a href="${escapeHtml(r.pengajuan_bukti_link)}" target="_blank" rel="noopener noreferrer" class="btn-doc-pill pill-detail">Bukti Unit</a>` : ''
        ].filter(Boolean).join(' ');

        const btnLabel = r.status === 'pengajuan' ? 'Tinjau & Putuskan' : 'Lihat Detail';
        const btnClass = r.status === 'pengajuan' ? 'btn-pengajuan-primary btn-sm' : 'btn-pengajuan-outline btn-sm';

        let unitMetaHtml = '';
        if (r.unit_source === 'unit_baru') {
            unitMetaHtml = `
                <div style="margin-top: 4px;">
                    <span class="badge-status" style="background: #EFF6FF; color: #1E40AF; border: 1px solid #BFDBFE; font-size: 0.7rem; font-weight: 700;">Usulan Unit Baru</span>
                </div>
            `;
        } else if (r.unit_source === 'terdaftar_kuota_nol') {
            unitMetaHtml = `
                <div style="margin-top: 4px;">
                    <span class="badge-status" style="background: #F1F5F9; color: #334155; border: 1px solid #CBD5E1; font-size: 0.7rem; font-weight: 700;">Kuota 0 / Belum Aktif</span>
                </div>
            `;
        } else if (r.over_kuota > 0) {
            unitMetaHtml = `
                <div class="tabular-nums" style="font-size: 0.76rem; color: #991B1B; font-weight: 700; margin-top: 3px;">
                    Terisi ${r.terisi_aktif}/${r.kuota_total} &middot; Over +${r.over_kuota}
                </div>
            `;
        } else if (r.akan_over_kuota && r.status === 'pengajuan') {
            unitMetaHtml = `
                <div class="tabular-nums" style="font-size: 0.76rem; color: #B45309; font-weight: 700; margin-top: 3px;">
                    Penuh (${r.terisi_aktif}/${r.kuota_total}) &middot; ACC jadi Over Kuota
                </div>
            `;
        } else {
            unitMetaHtml = `
                <div class="tabular-nums" style="font-size: 0.76rem; color: #047857; font-weight: 600; margin-top: 3px;">
                    Sisa kuota: ${r.kuota_tersisa}/${r.kuota_total} (Terisi ${r.terisi_aktif})
                </div>
            `;
        }

        return `
            <tr>
                <td>
                    <div style="font-weight: 700; color: #0B192C;">${escapeHtml(r.nama)}</div>
                    <div class="tabular-nums" style="font-size: 0.78rem; color: #475569; font-family: monospace;">${escapeHtml(r.nim)} | ${escapeHtml(formatProgram(r.program))}</div>
                    <div style="font-size: 0.78rem; color: #64748b; margin-top: 2px;">${escapeHtml(r.jurusan_nama || '-')}</div>
                    ${r.is_prodi_luar ? '<span class="pengajuan-badge-prodi-luar" style="margin-top: 4px;">Prodi Luar</span>' : ''}
                </td>
                <td>
                    <div style="font-weight: 700; color: #0B192C;">${escapeHtml(r.unit_nama)}</div>
                    ${r.parent_nama ? `<div style="font-size: 0.76rem; color: #64748b;">${escapeHtml(r.parent_nama)}</div>` : ''}
                    ${unitMetaHtml}
                </td>
                <td>
                    <div style="font-weight: 700; color: #0f172a;">${escapeHtml(r.pengajuan_pic_nama || '-')}</div>
                    ${r.pengajuan_pic_jabatan ? `<div style="font-size: 0.76rem; color: #64748b;">${escapeHtml(r.pengajuan_pic_jabatan)}</div>` : ''}
                    <div style="display: flex; align-items: center; gap: 6px; margin-top: 4px; flex-wrap: wrap;">
                        <span class="tabular-nums" style="font-family: monospace; font-size: 0.8rem; color: #334155;">${escapeHtml(r.pengajuan_pic_kontak || '-')}</span>
                        ${r.wa_url ? `<a href="${escapeHtml(r.wa_url)}" target="_blank" rel="noopener noreferrer" class="pengajuan-wa-mini" title="Buka WhatsApp PIC">Chat WA</a>` : ''}
                    </div>
                </td>
                <td>
                    <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                        ${docs || '<span style="font-size: 0.78rem; color: #64748b;">-</span>'}
                    </div>
                </td>
                <td>
                    ${statusPill}
                    <div class="tabular-nums" style="font-size: 0.72rem; color: #64748b; margin-top: 4px;">${escapeHtml(r.submitted_at || '')}</div>
                </td>
                <td style="text-align: center;">
                    <button type="button" class="${btnClass}" onclick="window.openTinjauPengajuan(${r.pendaftaran_id})">${btnLabel}</button>
                </td>
            </tr>
        `;
    }).join('');
}

window.openTinjauPengajuan = async function(pendaftaranId) {
    const row = currentRows.find(r => r.pendaftaran_id === pendaftaranId);
    if (!row) return;
    currentReviewRow = row;

    document.getElementById('tinjau-pendaftaran-id').value = String(row.pendaftaran_id);
    setText('detail-mhs-nama', row.nama || '-');
    setText('detail-mhs-nim-prodi', `${row.nim || '-'} | ${row.jurusan_nama || '-'}`);
    setText('detail-mhs-akademik', `Program ${formatProgram(row.program)} | IPK ${row.ipk ?? '-'} | SKS ${row.jumlah_sks ?? '-'}`);
    setText('detail-mhs-kontak', `HP: ${row.no_hp || '-'} | Email: ${row.email || '-'}`);

    setText('detail-unit-nama', row.unit_nama || '-');
    setText('detail-unit-parent', row.unit_source === 'unit_baru'
        ? 'Usulan Unit Baru (belum tertaut master PLN)'
        : (row.parent_nama ? `Induk: ${row.parent_nama}` : 'Unit Mandiri / Induk'));
    setText('detail-unit-alamat', row.unit_alamat ? row.unit_alamat : '');

    if (row.unit_source === 'unit_baru') {
        setText('detail-unit-kuota', 'Belum memiliki entitas dan kuota periode.');
    } else if (row.unit_source === 'terdaftar_kuota_nol') {
        setText('detail-unit-kuota', 'Kuota periode 0 / belum diaktifkan (otomatis diaktifkan 1/1 saat ACC).');
    } else {
        const overText = row.over_kuota > 0 ? ` | Over Kuota +${row.over_kuota}` : '';
        setText('detail-unit-kuota', `Terisi ${row.terisi_aktif} / ${row.kuota_total} (Sisa ${row.kuota_tersisa})${overText}`);
    }

    const srcBadgeEl = document.getElementById('detail-unit-source-badge');
    if (srcBadgeEl) {
        if (row.unit_source === 'unit_baru') {
            srcBadgeEl.innerHTML = '<span class="badge-status" style="background: #EFF6FF; color: #1E40AF; border: 1px solid #BFDBFE; font-size: 0.72rem; font-weight: 700;">Usulan Unit Baru</span>';
        } else if (row.unit_source === 'terdaftar_kuota_nol') {
            srcBadgeEl.innerHTML = '<span class="badge-status" style="background: #F1F5F9; color: #334155; border: 1px solid #CBD5E1; font-size: 0.72rem; font-weight: 700;">Kuota 0 / Belum Aktif</span>';
        } else if (row.akan_over_kuota || row.over_kuota > 0) {
            srcBadgeEl.innerHTML = '<span class="badge-status" style="background: #FEF2F2; color: #991B1B; border: 1px solid #FECACA; font-size: 0.72rem; font-weight: 700;">Kuota Penuh / Over Kuota</span>';
        } else {
            srcBadgeEl.innerHTML = '<span class="badge-status" style="background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; font-size: 0.72rem; font-weight: 700;">Kuota Tersedia (ACC Potong -1)</span>';
        }
    }
    document.getElementById('detail-prodi-luar-badge')?.classList.toggle('hidden', !row.is_prodi_luar);

    const isPending = row.status === 'pengajuan';
    document.getElementById('detail-overkuota-warning')?.classList.toggle('hidden', !(isPending && row.akan_over_kuota));

    const mapperBox = document.getElementById('detail-unit-baru-mapper');
    const needsMapping = isPending && row.unit_source === 'unit_baru';
    if (mapperBox) {
        mapperBox.classList.toggle('hidden', !needsMapping);
    }
    if (needsMapping) {
        const modeLink = document.getElementById('mapper-mode-link');
        if (modeLink) modeLink.checked = true;
        const searchEl = document.getElementById('mapper-entitas-search');
        if (searchEl) searchEl.value = '';
        const newNama = document.getElementById('mapper-new-nama');
        const newSing = document.getElementById('mapper-new-singkatan');
        const newAlamat = document.getElementById('mapper-new-alamat');
        const newTipe = document.getElementById('mapper-new-tipe');
        if (newNama) newNama.value = row.unit_baru_nama || row.unit_nama || '';
        if (newSing) newSing.value = '';
        if (newAlamat) newAlamat.value = row.unit_baru_alamat || row.unit_alamat || '';
        if (newTipe) newTipe.value = 'unit_pelaksana';

        await ensureActiveEntitiesLoaded();
        renderMapperEntityOptions('');
        populateMapperParentOptions();
        syncMapperModeUI();
    } else {
        updateAccButtonLabel();
    }

    setText('detail-pic-nama', row.pengajuan_pic_nama || '-');
    setText('detail-pic-jabatan', row.pengajuan_pic_jabatan || 'Jabatan tidak dicantumkan');
    setText('detail-pic-kontak', row.pengajuan_pic_kontak || '-');

    const waBtn = document.getElementById('btn-chat-wa-pic');
    if (waBtn) {
        if (row.wa_url) {
            waBtn.href = row.wa_url;
            waBtn.classList.remove('hidden');
        } else {
            waBtn.classList.add('hidden');
        }
    }

    const buktiEl = document.getElementById('detail-pic-bukti');
    if (buktiEl) {
        if (row.pengajuan_bukti_link) {
            buktiEl.innerHTML = `<a href="${escapeHtml(row.pengajuan_bukti_link)}" target="_blank" rel="noopener noreferrer" style="color: #0369a1; text-decoration: underline; font-weight: 600;">Buka Tautan Bukti &nearr;</a>`;
        } else {
            buktiEl.innerText = 'Tidak dilampirkan';
        }
    }
    setText('detail-pic-catatan', row.pengajuan_catatan || 'Tidak ada catatan tambahan');

    const berkasEl = document.getElementById('detail-berkas-links');
    if (berkasEl) {
        const links = [
            buildDocLinkHtml(row.transkrip_path, 'Transkrip', '/api/admin/transkrip/download.php', row.pendaftaran_id, 'pill-transkrip'),
            buildDocLinkHtml(row.cv_path, 'CV', '/api/admin/cv/download.php', row.pendaftaran_id, 'pill-cv'),
            buildDocLinkHtml(row.porto_path, 'Portofolio', '/api/admin/porto/download.php', row.pendaftaran_id, 'pill-porto'),
            row.linkedin_link ? `<a href="${escapeHtml(row.linkedin_link)}" target="_blank" rel="noopener noreferrer" class="btn-doc-pill pill-linkedin">LinkedIn</a>` : ''
        ].filter(Boolean);
        berkasEl.innerHTML = links.length ? links.join('') : '<span style="color: #64748b; font-size: 0.85rem;">Tidak ada dokumen.</span>';
    }

    const aksiBox = document.getElementById('detail-aksi-box');
    const aksiButtons = document.getElementById('detail-aksi-buttons');
    const keputusanBox = document.getElementById('detail-keputusan-box');
    const catatanInput = document.getElementById('tinjau-catatan-admin');

    if (catatanInput) catatanInput.value = '';
    if (aksiBox) aksiBox.classList.toggle('hidden', !isPending);
    if (aksiButtons) aksiButtons.classList.toggle('hidden', !isPending);
    if (keputusanBox) {
        keputusanBox.classList.toggle('hidden', isPending);
        if (!isPending) {
            setText('detail-keputusan-status', row.status === 'ditolak' ? 'Ditolak' : `Disetujui (Status: ${row.status})`);
            setText('detail-keputusan-meta', `Diproses oleh ${row.diproses_oleh_nama || 'Admin BLKA'} pada ${row.pengajuan_diproses_at || '-'}`);
            setText('detail-keputusan-catatan', row.catatan_admin || '-');
        }
    }

    const modal = document.getElementById('modal-tinjau-pengajuan');
    if (modal) modal.classList.remove('hidden');
};

function closeTinjauModal() {
    const modal = document.getElementById('modal-tinjau-pengajuan');
    if (modal) modal.classList.add('hidden');
    currentReviewRow = null;
}

async function handleProsesKeputusan(aksi) {
    const pendaftaranId = parseInt(document.getElementById('tinjau-pendaftaran-id')?.value || '0', 10);
    const catatan = (document.getElementById('tinjau-catatan-admin')?.value || '').trim();
    if (!pendaftaranId) return;

    const row = currentReviewRow;
    const isUnitBaru = Boolean(row && row.unit_source === 'unit_baru');
    let resolvedEntitasId = null;
    let createPayload = null;

    if (aksi === 'tolak' && catatan === '') {
        await showAdminAlert('Alasan penolakan wajib diisi agar mahasiswa mengetahui alasan keputusan.', 'warning');
        document.getElementById('tinjau-catatan-admin')?.focus();
        return;
    }

    if (aksi === 'acc' && isUnitBaru) {
        const mode = getSelectedMapperMode();
        if (mode === 'link') {
            const selVal = parseInt(document.getElementById('mapper-entitas-select')?.value || '0', 10);
            if (!selVal) {
                await showAdminAlert('Pilih unit PLN existing untuk menautkan usulan unit baru ini, atau ubah ke opsi Buat Entitas PLN Baru Resmi.', 'warning');
                document.getElementById('mapper-entitas-select')?.focus();
                return;
            }
            resolvedEntitasId = selVal;
        } else {
            const nama = (document.getElementById('mapper-new-nama')?.value || '').trim();
            const singkatan = (document.getElementById('mapper-new-singkatan')?.value || '').trim();
            const tipe = document.getElementById('mapper-new-tipe')?.value || 'unit_pelaksana';
            const parentIdVal = document.getElementById('mapper-new-parent')?.value || '';
            const alamat = (document.getElementById('mapper-new-alamat')?.value || '').trim();

            if (nama.length < 3) {
                await showAdminAlert('Nama resmi entitas baru minimal 3 karakter.', 'warning');
                document.getElementById('mapper-new-nama')?.focus();
                return;
            }
            if (tipe !== 'holding' && !parentIdVal) {
                await showAdminAlert('Entitas induk (parent) wajib dipilih untuk tingkat hierarki ini.', 'warning');
                document.getElementById('mapper-new-parent')?.focus();
                return;
            }
            createPayload = {
                tipe,
                parent_id: tipe === 'holding' ? '' : parseInt(parentIdVal, 10),
                nama,
                singkatan,
                alamat,
                aktif: 1,
                menerima_magang: 1
            };
        }
    }

    let confirmTitle = aksi === 'acc' ? 'Setujui Pengajuan Mandiri?' : 'Tolak Pengajuan Mandiri?';
    let confirmMsg = '';
    if (aksi === 'acc') {
        if (createPayload) {
            confirmMsg = `Entitas baru "${createPayload.nama}" akan dibuat di master PLN, unit diaktifkan (1/1) untuk periode ini, dan status mahasiswa menjadi Diterima. Lanjutkan?`;
        } else if (row && row.unit_source === 'terdaftar_kuota_nol') {
            confirmMsg = 'Unit akan diaktifkan otomatis pada periode ini (1/1) dan status mahasiswa menjadi Diterima (mengikuti jadwal pengumuman serentak). Lanjutkan?';
        } else if (row && row.akan_over_kuota) {
            confirmMsg = 'Kuota unit ini sudah penuh. Menyetujui pengajuan ini akan menandai unit sebagai Over Kuota agar BLKA dapat memindahkan pendaftar reguler bila perlu. Lanjutkan?';
        } else {
            confirmMsg = 'Kuota unit akan dipotong -1 dan status mahasiswa berubah menjadi Diterima (mengikuti jadwal pengumuman serentak). Lanjutkan?';
        }
    } else {
        confirmMsg = 'Pengajuan akan ditolak, email pemberitahuan akan diantrekan, dan mahasiswa dapat mendaftar kembali selama periode dibuka. Lanjutkan?';
    }

    const ok = await showAdminConfirm(
        confirmMsg,
        confirmTitle,
        aksi === 'acc' ? 'info' : 'danger',
        aksi === 'acc' ? 'Ya, ACC Pengajuan' : 'Ya, Tolak Pengajuan',
        'Batal'
    );
    if (!ok) return;

    const btnAcc = document.getElementById('btn-acc-pengajuan');
    const btnTolak = document.getElementById('btn-tolak-pengajuan');
    if (btnAcc) btnAcc.disabled = true;
    if (btnTolak) btnTolak.disabled = true;

    try {
        if (aksi === 'acc' && createPayload) {
            const createRes = await fetch('/api/admin/entitas/create.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify(createPayload)
            });
            const createJson = await createRes.json();
            if (!createRes.ok || !createJson.ok || !createJson.id) {
                await showAdminAlert(createJson.error || 'Gagal membuat entitas PLN baru.', 'error');
                return;
            }
            resolvedEntitasId = parseInt(createJson.id, 10);
            allActiveEntities = null; // Reset cache agar daftar entitas terbarui
        }

        const payload = { pendaftaran_id: pendaftaranId, aksi, catatan };
        if (resolvedEntitasId) {
            payload.resolved_entitas_id = resolvedEntitasId;
        }

        const res = await fetch('/api/admin/pengajuan/proses.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            await showAdminAlert(data.error || 'Gagal memproses pengajuan.', 'error');
            return;
        }

        showAdminToast(data.message || 'Keputusan berhasil disimpan.', 'success');
        closeTinjauModal();
        await loadPengajuanList(currentPage);
    } catch (err) {
        await showAdminAlert('Kesalahan jaringan saat memproses keputusan.', 'error');
    } finally {
        if (btnAcc) btnAcc.disabled = false;
        if (btnTolak) btnTolak.disabled = false;
    }
}
