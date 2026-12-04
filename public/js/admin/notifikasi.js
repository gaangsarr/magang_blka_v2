import { showAdminAlert, showAdminConfirm, showAdminToast } from './common.js';

let csrfToken = '';
let selectedStatus = 'all';
let selectedKategori = 'all';
let searchQuery = '';
let currentPage = 1;
let totalPages = 1;
let currentRows = [];
let searchTimer = null;

let targetOptions = {
    angkatan: [],
    jurusan: [],
    periode: [],
    periode_status_filters: {},
};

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
    const d = new Date(String(raw).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return String(raw);
    return d.toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }) + ', ' + d.toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    });
}

function toDatetimeLocalValue(raw) {
    if (!raw) return '';
    return String(raw).replace(' ', 'T').slice(0, 16);
}

document.addEventListener('DOMContentLoaded', async () => {
    try {
        const authRes = await fetch('/api/admin/status.php');
        const authData = await authRes.json();
        if (!authRes.ok || !authData.authenticated) {
            window.location.href = '/admin/login.html';
            return;
        }
        csrfToken = authData.csrf_token || '';

        const admin = authData.admin || authData;
        const role = admin.role || authData.role || '';
        if (!['super_admin', 'superadmin', 'admin_blka', 'admin'].includes(role)) {
            window.location.href = '/admin/index.html';
            return;
        }
    } catch (_) {
        window.location.href = '/admin/login.html';
        return;
    }

    bindEvents();
    await loadTargetOptions();
    await loadNotifikasiList(1);
});

async function loadTargetOptions() {
    try {
        const res = await fetch('/api/admin/notifikasi/options.php', { cache: 'no-store' });
        const data = await res.json();
        if (!res.ok || !data.ok) return;

        if (data.csrf_token) csrfToken = data.csrf_token;
        targetOptions = {
            angkatan: data.angkatan || [],
            jurusan: data.jurusan || [],
            periode: data.periode || [],
            periode_status_filters: data.periode_status_filters || {},
        };

        renderTargetOptionControls();
    } catch (_) {}
}

function renderTargetOptionControls() {
    // 1. Angkatan checkboxes
    const angkWrap = document.getElementById('nf-angkatan-list');
    if (angkWrap) {
        angkWrap.innerHTML = targetOptions.angkatan.map((yr) => `
            <label class="notif-chip-check">
                <input type="checkbox" name="target_angkatan" value="${escapeHtml(yr)}">
                <span class="tabular-nums">${escapeHtml(yr)}</span>
            </label>
        `).join('');
    }

    // 2. Jurusan checkboxes
    const jurWrap = document.getElementById('nf-jurusan-list');
    if (jurWrap) {
        jurWrap.innerHTML = targetOptions.jurusan.map((j) => `
            <label class="notif-chip-check">
                <input type="checkbox" name="target_jurusan" value="${j.id}">
                <span>${escapeHtml(j.label)}</span>
            </label>
        `).join('');
    }

    // 3. Periode dropdown
    const perSel = document.getElementById('nf-periode-id');
    if (perSel) {
        if (!targetOptions.periode.length) {
            perSel.innerHTML = '<option value="">Belum ada periode magang</option>';
        } else {
            perSel.innerHTML = targetOptions.periode.map((p) => {
                const badge = p.pengumuman_dibuka ? 'Pengumuman Dibuka' : 'Pengumuman Belum Dibuka';
                return `<option value="${p.id}">${escapeHtml(p.nama)} (${badge})</option>`;
            }).join('');
        }
    }

    // 4. Filter status periode dropdown
    const stSel = document.getElementById('nf-periode-status');
    if (stSel) {
        stSel.innerHTML = Object.entries(targetOptions.periode_status_filters).map(([k, label]) => (
            `<option value="${escapeHtml(k)}">${escapeHtml(label)}</option>`
        )).join('');
    }
}

function updatePeriodeLeakWarning() {
    const warnEl = document.getElementById('nf-periode-leak-warning');
    const targetTipe = document.getElementById('nf-target-tipe')?.value || 'semua';
    const perId = parseInt(document.getElementById('nf-periode-id')?.value || '0', 10);
    const stFilter = document.getElementById('nf-periode-status')?.value || '';

    if (!warnEl) return;
    const riskyStatus = ['diterima', 'dipindahkan', 'diterima_dipindahkan'].includes(stFilter);
    const perObj = targetOptions.periode.find((p) => p.id === perId);
    const shouldWarn = targetTipe === 'periode' && riskyStatus && perObj && !perObj.pengumuman_dibuka;
    warnEl.classList.toggle('hidden', !shouldWarn);
}

function switchTargetPanels(tipe) {
    ['angkatan', 'jurusan', 'periode', 'mahasiswa'].forEach((key) => {
        const panel = document.getElementById(`target-panel-${key}`);
        if (panel) panel.classList.toggle('hidden', key !== tipe);
    });
    updatePeriodeLeakWarning();
}

async function loadNotifikasiList(page = 1) {
    const tbody = document.getElementById('tbody-notifikasi');
    if (tbody) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:#64748B;padding:28px;">Memuat daftar pengumuman...</td></tr>';
    }

    const params = new URLSearchParams({
        status: selectedStatus,
        kategori: selectedKategori,
        search: searchQuery,
        page: String(page),
    });

    try {
        const res = await fetch(`/api/admin/notifikasi/list.php?${params.toString()}`, { cache: 'no-store' });
        const data = await res.json();

        if (!res.ok || !data.ok) {
            if (tbody) {
                tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;color:#991B1B;padding:28px;">${escapeHtml(data.error || 'Gagal memuat pengumuman.')}</td></tr>`;
            }
            return;
        }

        if (data.csrf_token) csrfToken = data.csrf_token;
        currentRows = data.data || [];

        const kpi = data.kpi || {};
        const setTxt = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = String(val);
        };
        setTxt('kpi-tayang', kpi.tayang_aktif || 0);
        setTxt('kpi-draft', kpi.total_draft || 0);
        setTxt('kpi-pinned', kpi.total_pinned || 0);
        setTxt('kpi-dibaca', kpi.total_dibaca || 0);

        setTxt('tab-all', kpi.total_all || 0);
        setTxt('tab-tayang', kpi.tayang_aktif || 0);
        setTxt('tab-draft', kpi.total_draft || 0);
        setTxt('tab-nonaktif', kpi.total_nonaktif || 0);

        const pg = data.pagination || {};
        currentPage = pg.current_page || 1;
        totalPages = pg.total_pages || 1;
        const totalItems = pg.total_items || 0;

        setTxt('notif-admin-page-info', `Menampilkan ${currentRows.length} dari ${totalItems} pengumuman`);
        setTxt('notif-admin-page-num', `Halaman ${currentPage} / ${totalPages}`);

        const prevBtn = document.getElementById('btn-prev-page');
        const nextBtn = document.getElementById('btn-next-page');
        if (prevBtn) prevBtn.disabled = currentPage <= 1;
        if (nextBtn) nextBtn.disabled = currentPage >= totalPages;

        renderTable();
    } catch (_) {
        if (tbody) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:#991B1B;padding:28px;">Gagal terhubung ke server. Muat ulang halaman untuk mencoba kembali.</td></tr>';
        }
    }
}

function renderTable() {
    const tbody = document.getElementById('tbody-notifikasi');
    if (!tbody) return;

    if (!currentRows.length) {
        tbody.innerHTML = `
            <tr>
                <td colspan="6" style="text-align:center;color:#475569;padding:34px 16px;">
                    <div style="font-weight:700;color:#0B192C;margin-bottom:4px;">Belum ada pengumuman yang cocok</div>
                    <div style="font-size:0.84rem;">Klik tombol <strong>Buat Pengumuman</strong> di kanan atas untuk memposting pemberitahuan baru ke mahasiswa.</div>
                </td>
            </tr>
        `;
        return;
    }

    tbody.innerHTML = currentRows.map((r) => {
        const snippet = String(r.isi || '').replace(/\s+/g, ' ').trim();
        const shortSnippet = snippet.length > 105 ? snippet.slice(0, 102) + '...' : snippet;

        const pinBadge = r.is_pinned
            ? '<span class="notif-admin-pin-tag">Disematkan</span>'
            : '';

        let statusBadge = '<span class="notif-st-pill st-tayang">Tayang</span>';
        if (r.status === 'draft') {
            statusBadge = '<span class="notif-st-pill st-draft">Draft</span>';
        } else if (r.status === 'nonaktif') {
            statusBadge = '<span class="notif-st-pill st-nonaktif">Nonaktif</span>';
        } else if (r.is_expired) {
            statusBadge = '<span class="notif-st-pill st-expired">Kadaluarsa</span>';
        }

        const timeInfo = r.expired_at
            ? `<div class="notif-time-sub tabular-nums">Berakhir: ${escapeHtml(formatDateWib(r.expired_at))}</div>`
            : `<div class="notif-time-sub tabular-nums">${escapeHtml(formatDateWib(r.published_at || r.created_at))}</div>`;

        const nextStatus = r.status === 'tayang' ? 'nonaktif' : 'tayang';
        const toggleStatusLabel = r.status === 'tayang' ? 'Nonaktifkan' : 'Tayangkan';

        return `
            <tr>
                <td>
                    <div class="notif-title-cell">
                        <div class="notif-title-row">
                            <strong>${escapeHtml(r.judul)}</strong>
                            ${pinBadge}
                        </div>
                        <div class="notif-snippet-cell">${escapeHtml(shortSnippet)}</div>
                        ${r.tautan_url ? `<div class="notif-link-hint">Tautan: ${escapeHtml(r.tautan_label || r.tautan_url)}</div>` : ''}
                    </div>
                </td>
                <td>
                    <span class="notif-cat-pill cat-${escapeHtml(r.kategori)}">${escapeHtml(r.kategori_label)}</span>
                </td>
                <td>
                    <div class="notif-target-cell">${escapeHtml(r.target_summary)}</div>
                    <div class="notif-author-sub">Oleh ${escapeHtml(r.author_nama)}</div>
                </td>
                <td>
                    ${statusBadge}
                    ${timeInfo}
                </td>
                <td style="text-align: right;">
                    <span class="notif-read-metric tabular-nums">${r.read_count}</span>
                    <span class="notif-read-unit">mhs</span>
                </td>
                <td>
                    <div class="notif-row-actions">
                        <button type="button" class="btn-notif-sm" data-act="edit" data-id="${r.id}">Edit</button>
                        <button type="button" class="btn-notif-sm" data-act="pin" data-id="${r.id}">${r.is_pinned ? 'Lepas Pin' : 'Pin'}</button>
                        <button type="button" class="btn-notif-sm" data-act="status" data-id="${r.id}" data-next="${nextStatus}">${toggleStatusLabel}</button>
                        <button type="button" class="btn-notif-sm btn-notif-sm-danger" data-act="delete" data-id="${r.id}">Hapus</button>
                    </div>
                </td>
            </tr>
        `;
    }).join('');

    tbody.querySelectorAll('[data-act]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const act = btn.getAttribute('data-act');
            const id = parseInt(btn.getAttribute('data-id') || '0', 10);
            if (!id) return;

            if (act === 'edit') {
                const row = currentRows.find((x) => x.id === id);
                if (row) openModal(row);
            } else if (act === 'pin') {
                handleTogglePin(id);
            } else if (act === 'status') {
                handleToggleStatus(id, btn.getAttribute('data-next') || 'tayang');
            } else if (act === 'delete') {
                handleDelete(id);
            }
        });
    });
}

function showFormError(msg) {
    const box = document.getElementById('nf-error-box');
    if (!box) return;
    if (!msg) {
        box.textContent = '';
        box.classList.add('hidden');
    } else {
        box.textContent = msg;
        box.classList.remove('hidden');
    }
}

function updateCharCounter() {
    const ta = document.getElementById('nf-isi');
    const counter = document.getElementById('nf-isi-counter');
    if (ta && counter) {
        counter.textContent = `${ta.value.length} / 5000`;
    }
}

function openModal(editRow = null) {
    const modal = document.getElementById('modal-notif-form');
    const titleEl = document.getElementById('modal-notif-title');
    const submitBtn = document.getElementById('btn-submit-notif');
    if (!modal) return;

    showFormError('');
    document.getElementById('form-notifikasi')?.reset();
    document.getElementById('nf-id').value = editRow ? String(editRow.id) : '';
    document.getElementById('nf-nim-result').textContent = '';
    document.getElementById('nf-nim-result').className = 'notif-nim-result';

    // Reset semua checkbox target
    document.querySelectorAll('input[name="target_angkatan"], input[name="target_jurusan"]').forEach((cb) => {
        cb.checked = false;
    });

    if (editRow) {
        if (titleEl) titleEl.textContent = 'Edit Pengumuman';
        if (submitBtn) submitBtn.textContent = 'Simpan Perubahan';

        document.getElementById('nf-judul').value = editRow.judul || '';
        document.getElementById('nf-kategori').value = editRow.kategori || 'umum';
        document.getElementById('nf-status').value = editRow.status || 'tayang';
        document.getElementById('nf-is-pinned').checked = !!editRow.is_pinned;
        document.getElementById('nf-expired-at').value = toDatetimeLocalValue(editRow.expired_at);
        document.getElementById('nf-isi').value = editRow.isi || '';
        document.getElementById('nf-tautan-label').value = editRow.tautan_label || '';
        document.getElementById('nf-tautan-url').value = editRow.tautan_url || '';

        const tipe = editRow.target_tipe || 'semua';
        document.getElementById('nf-target-tipe').value = tipe;
        switchTargetPanels(tipe);

        const tp = editRow.target_payload || {};
        if (tipe === 'angkatan' && Array.isArray(tp.angkatan)) {
            const set = new Set(tp.angkatan.map(String));
            document.querySelectorAll('input[name="target_angkatan"]').forEach((cb) => {
                cb.checked = set.has(cb.value);
            });
        } else if (tipe === 'jurusan' && Array.isArray(tp.jurusan_ids)) {
            const set = new Set(tp.jurusan_ids.map(String));
            document.querySelectorAll('input[name="target_jurusan"]').forEach((cb) => {
                cb.checked = set.has(cb.value);
            });
        } else if (tipe === 'periode') {
            if (editRow.periode_id) {
                document.getElementById('nf-periode-id').value = String(editRow.periode_id);
            }
            document.getElementById('nf-periode-status').value = tp.status_filter || '';
            updatePeriodeLeakWarning();
        } else if (tipe === 'mahasiswa') {
            document.getElementById('nf-nim-input').value = tp.nim || '';
            if (tp.nim && tp.nama) {
                const resEl = document.getElementById('nf-nim-result');
                resEl.textContent = `Terverifikasi: ${tp.nama} (${tp.nim})`;
                resEl.className = 'notif-nim-result ok';
            }
        }
    } else {
        if (titleEl) titleEl.textContent = 'Buat Pengumuman Baru';
        if (submitBtn) submitBtn.textContent = 'Simpan Pengumuman';
        document.getElementById('nf-target-tipe').value = 'semua';
        switchTargetPanels('semua');
    }

    updateCharCounter();
    modal.classList.remove('hidden');
    document.getElementById('nf-judul')?.focus();
}

function closeModal() {
    document.getElementById('modal-notif-form')?.classList.add('hidden');
}

async function handleLookupNim() {
    const nim = (document.getElementById('nf-nim-input')?.value || '').trim();
    const resEl = document.getElementById('nf-nim-result');
    if (!resEl) return;

    if (!nim) {
        resEl.textContent = 'Masukkan NIM terlebih dahulu.';
        resEl.className = 'notif-nim-result err';
        return;
    }

    resEl.textContent = 'Mencari data mahasiswa...';
    resEl.className = 'notif-nim-result';

    try {
        const res = await fetch(`/api/admin/notifikasi/options.php?lookup_nim=${encodeURIComponent(nim)}`, { cache: 'no-store' });
        const data = await res.json();
        if (res.ok && data.ok && data.found && data.mahasiswa) {
            const m = data.mahasiswa;
            resEl.textContent = `Ditemukan: ${m.nama} (${m.nim}) - ${m.jurusan || '-'} Angkatan ${m.angkatan || '-'}`;
            resEl.className = 'notif-nim-result ok';
        } else {
            resEl.textContent = data.message || `Mahasiswa dengan NIM ${nim} tidak ditemukan.`;
            resEl.className = 'notif-nim-result err';
        }
    } catch (_) {
        resEl.textContent = 'Gagal memeriksa NIM. Coba lagi.';
        resEl.className = 'notif-nim-result err';
    }
}

async function handleFormSubmit(e) {
    e.preventDefault();
    showFormError('');

    const targetTipe = document.getElementById('nf-target-tipe').value;
    const payload = {
        id: parseInt(document.getElementById('nf-id').value || '0', 10) || 0,
        judul: document.getElementById('nf-judul').value.trim(),
        kategori: document.getElementById('nf-kategori').value,
        status: document.getElementById('nf-status').value,
        is_pinned: document.getElementById('nf-is-pinned').checked,
        expired_at: document.getElementById('nf-expired-at').value,
        target_tipe: targetTipe,
        isi: document.getElementById('nf-isi').value.trim(),
        tautan_label: document.getElementById('nf-tautan-label').value.trim(),
        tautan_url: document.getElementById('nf-tautan-url').value.trim(),
    };

    if (targetTipe === 'angkatan') {
        payload.target_angkatan = Array.from(document.querySelectorAll('input[name="target_angkatan"]:checked')).map((el) => el.value);
    } else if (targetTipe === 'jurusan') {
        payload.target_jurusan_ids = Array.from(document.querySelectorAll('input[name="target_jurusan"]:checked')).map((el) => parseInt(el.value, 10));
    } else if (targetTipe === 'periode') {
        payload.target_periode_id = parseInt(document.getElementById('nf-periode-id').value || '0', 10);
        payload.target_periode_status = document.getElementById('nf-periode-status').value || '';
    } else if (targetTipe === 'mahasiswa') {
        payload.target_nim = document.getElementById('nf-nim-input').value.trim();
    }

    const submitBtn = document.getElementById('btn-submit-notif');
    const origText = submitBtn.textContent;
    submitBtn.disabled = true;
    submitBtn.textContent = 'Menyimpan...';

    try {
        const res = await fetch('/api/admin/notifikasi/save.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            showFormError(data.error || 'Gagal menyimpan pengumuman.');
            return;
        }

        closeModal();
        showAdminToast(data.message || 'Pengumuman berhasil disimpan.', 'success');
        await loadNotifikasiList(payload.id ? currentPage : 1);
    } catch (_) {
        showFormError('Terjadi gangguan jaringan saat menyimpan pengumuman.');
    } finally {
        submitBtn.disabled = false;
        submitBtn.textContent = origText;
    }
}

async function handleTogglePin(id) {
    try {
        const res = await fetch('/api/admin/notifikasi/toggle_pin.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify({ id }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            await showAdminAlert(data.error || 'Gagal mengubah sematkan.', 'Gagal', 'error');
            return;
        }
        showAdminToast(data.message, 'success');
        await loadNotifikasiList(currentPage);
    } catch (_) {
        await showAdminAlert('Gagal terhubung ke server.', 'Kesalahan Jaringan', 'error');
    }
}

async function handleToggleStatus(id, nextStatus) {
    try {
        const res = await fetch('/api/admin/notifikasi/toggle_status.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify({ id, status: nextStatus }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            await showAdminAlert(data.error || 'Gagal mengubah status.', 'Gagal', 'error');
            return;
        }
        showAdminToast(data.message, 'success');
        await loadNotifikasiList(currentPage);
    } catch (_) {
        await showAdminAlert('Gagal terhubung ke server.', 'Kesalahan Jaringan', 'error');
    }
}

async function handleDelete(id) {
    const row = currentRows.find((x) => x.id === id);
    const confirmed = await showAdminConfirm(
        `Hapus pengumuman "${row ? row.judul : '#' + id}" secara permanen? Riwayat baca mahasiswa untuk pengumuman ini juga akan ikut dihapus.`,
        'Hapus Pengumuman',
        'Hapus',
        'Batal'
    );
    if (!confirmed) return;

    try {
        const res = await fetch('/api/admin/notifikasi/delete.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify({ id }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            await showAdminAlert(data.error || 'Gagal menghapus pengumuman.', 'Gagal', 'error');
            return;
        }
        showAdminToast(data.message || 'Pengumuman dihapus.', 'success');
        await loadNotifikasiList(currentPage);
    } catch (_) {
        await showAdminAlert('Gagal terhubung ke server.', 'Kesalahan Jaringan', 'error');
    }
}

function bindEvents() {
    document.getElementById('btn-create-notif')?.addEventListener('click', () => openModal(null));
    document.getElementById('btn-close-notif-modal')?.addEventListener('click', closeModal);
    document.getElementById('btn-cancel-notif-modal')?.addEventListener('click', closeModal);
    document.getElementById('form-notifikasi')?.addEventListener('submit', handleFormSubmit);
    document.getElementById('btn-cek-nim')?.addEventListener('click', handleLookupNim);
    document.getElementById('nf-isi')?.addEventListener('input', updateCharCounter);

    document.getElementById('nf-target-tipe')?.addEventListener('change', (e) => {
        switchTargetPanels(e.target.value);
    });
    document.getElementById('nf-periode-id')?.addEventListener('change', updatePeriodeLeakWarning);
    document.getElementById('nf-periode-status')?.addEventListener('change', updatePeriodeLeakWarning);

    // Tutup modal dengan Escape atau klik backdrop
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const modal = document.getElementById('modal-notif-form');
            if (modal && !modal.classList.contains('hidden')) {
                closeModal();
            }
        }
    });
    document.getElementById('modal-notif-form')?.addEventListener('click', (e) => {
        if (e.target === e.currentTarget) closeModal();
    });

    // Status filter tabs
    document.querySelectorAll('#notif-status-tabs .pengajuan-tab').forEach((btn) => {
        btn.addEventListener('click', () => {
            selectedStatus = btn.getAttribute('data-status') || 'all';
            document.querySelectorAll('#notif-status-tabs .pengajuan-tab').forEach((b) => {
                const act = b === btn;
                b.classList.toggle('active', act);
                b.setAttribute('aria-selected', String(act));
            });
            loadNotifikasiList(1);
        });
    });

    document.getElementById('filter-kategori')?.addEventListener('change', (e) => {
        selectedKategori = e.target.value || 'all';
        loadNotifikasiList(1);
    });

    document.getElementById('search-notif')?.addEventListener('input', (e) => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            searchQuery = e.target.value.trim();
            loadNotifikasiList(1);
        }, 300);
    });

    document.getElementById('btn-prev-page')?.addEventListener('click', () => {
        if (currentPage > 1) loadNotifikasiList(currentPage - 1);
    });
    document.getElementById('btn-next-page')?.addEventListener('click', () => {
        if (currentPage < totalPages) loadNotifikasiList(currentPage + 1);
    });
}
