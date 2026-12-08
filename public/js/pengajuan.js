/**
 * public/js/pengajuan.js
 * Halaman Pengajuan Mandiri Magang Mahasiswa (/pengajuan.html)
 */

import { initMap, setMarker, searchLocation, invalidateMapSize } from './map.js';

let csrfToken = '';
let activePeriode = null;
let authStatusData = null;
let currentStep = 1;
let mapReady = false;
let wilayahLoaded = false;

let unitMode = 'existing'; // 'existing' | 'baru'
let selectedUnit = null;   // { entitas_id, nama, alamat, status_periode }
let unitPage = 1;
let unitTotalPages = 1;
let unitSearchTimer = null;
let unitWilayahPopulated = false;
let latestUnitReq = 0;

let syaratPeriode = {
    syarat_transkrip: true,
    syarat_cv: true,
    syarat_porto: false,
    syarat_linkedin: true,
};

const STEP_TITLES = {
    1: 'Program & Unit',
    2: 'Data Diri & Berkas',
    3: 'Domisili (Peta)',
    4: 'PIC & Bukti',
    5: 'Resume & Kirim',
};

const PROGRAM_META = {
    '1_bulan': { title: 'Magang 1 Bulan', meta: '' },
    '3_bulan': { title: 'Magang 3 Bulan', meta: '' },
    '4_bulan': { title: 'Magang 4 Bulan', meta: '' },
    '5_bulan': { title: 'Magang 5 Bulan (Full Semester)', meta: 'Syarat IPK >= 3.00 dan minimal 110 SKS' },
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

function showError(msg) {
    const box = document.getElementById('pg-error-box');
    if (!box) return;
    if (!msg) {
        box.classList.add('hidden');
        box.textContent = '';
        return;
    }
    box.textContent = msg;
    box.classList.remove('hidden');
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function normalizeUrlInput(val) {
    const raw = (val || '').trim();
    if (!raw) return '';
    if (!/^https?:\/\//i.test(raw)) return 'https://' + raw;
    return raw;
}

function isValidHttpUrl(val) {
    if (!val) return false;
    try {
        const u = new URL(val);
        return u.protocol === 'http:' || u.protocol === 'https:';
    } catch (_) {
        return false;
    }
}

function bindTestLink(inputId, btnId) {
    const input = document.getElementById(inputId);
    const btn = document.getElementById(btnId);
    if (!input || !btn) return;
    const sync = () => {
        const url = normalizeUrlInput(input.value);
        if (isValidHttpUrl(url)) {
            btn.href = url;
            btn.classList.remove('disabled');
        } else {
            btn.href = '#';
            btn.classList.add('disabled');
        }
    };
    input.addEventListener('input', sync);
    sync();
}

function showAlreadyRegisteredState(regInfo, fallbackPeriodeNama) {
    document.getElementById('pg-loading-box')?.classList.add('hidden');
    document.getElementById('pg-wizard-wrap')?.classList.add('hidden');
    document.getElementById('pg-closed-box')?.classList.add('hidden');
    const box = document.getElementById('pg-registered-box');
    if (!box) return;

    const periodeEl = document.getElementById('pg-reg-periode');
    const unitEl = document.getElementById('pg-reg-unit');
    const statusEl = document.getElementById('pg-reg-status');
    const jalurTag = regInfo && regInfo.is_pengajuan ? ' (Pengajuan Mandiri)' : '';

    if (periodeEl) periodeEl.textContent = (regInfo?.nama_periode || fallbackPeriodeNama || '-') + jalurTag;
    if (unitEl) unitEl.textContent = regInfo?.nama_unit || '-';
    if (statusEl) {
        statusEl.textContent = regInfo?.status_label || 'Menunggu Verifikasi';
        statusEl.className = `sp-status-pill ${regInfo?.status_tone === 'open' ? 'open' : 'wait'}`;
    }
    let cancelHint = document.getElementById('pg-reg-cancel-hint');
    if (regInfo?.bisa_dibatalkan) {
        if (!cancelHint) {
            cancelHint = document.createElement('p');
            cancelHint.id = 'pg-reg-cancel-hint';
            cancelHint.style.cssText = 'margin: 12px 0 0; font-size: 0.84rem; color: #475569; line-height: 1.5;';
            box.appendChild(cancelHint);
        }
        cancelHint.innerHTML = 'Ingin membatalkan pendaftaran atau beralih jalur sebelum diproses admin? Batalkan pendaftaran Anda di halaman <a href="/status.html" style="color: #0b3d6b; font-weight: 700; text-decoration: underline;">Riwayat</a>.';
    } else if (cancelHint) {
        cancelHint.remove();
    }
    box.classList.remove('hidden');
}

function showClosedState(title, desc) {
    document.getElementById('pg-loading-box')?.classList.add('hidden');
    document.getElementById('pg-wizard-wrap')?.classList.add('hidden');
    const box = document.getElementById('pg-closed-box');
    if (!box) return;
    const tEl = document.getElementById('pg-closed-title');
    const dEl = document.getElementById('pg-closed-desc');
    if (tEl) tEl.textContent = title;
    if (dEl) dEl.textContent = desc;
    box.classList.remove('hidden');
}

function updateStepUI() {
    showError('');
    for (let s = 1; s <= 5; s++) {
        const pane = document.getElementById(`pg-step-${s}`);
        if (pane) pane.classList.toggle('active', s === currentStep);
    }

    document.querySelectorAll('.pg-step-item').forEach((el) => {
        const s = parseInt(el.dataset.step || '0', 10);
        el.classList.toggle('active', s === currentStep);
        el.classList.toggle('done', s < currentStep);
    });

    const pct = Math.round((currentStep / 5) * 100);
    const mTitle = document.getElementById('pg-mobile-step-title');
    const mPct = document.getElementById('pg-mobile-step-pct');
    const mFill = document.getElementById('pg-mobile-step-fill');
    if (mTitle) mTitle.textContent = `Langkah ${currentStep} dari 5: ${STEP_TITLES[currentStep] || ''}`;
    if (mPct) mPct.textContent = `${pct}%`;
    if (mFill) mFill.style.width = `${pct}%`;

    const btnPrev = document.getElementById('btn-pg-prev');
    const btnNext = document.getElementById('btn-pg-next');
    const btnSubmit = document.getElementById('btn-pg-submit');
    if (btnPrev) btnPrev.classList.toggle('hidden', currentStep === 1);
    if (btnNext) btnNext.classList.toggle('hidden', currentStep === 5);
    if (btnSubmit) btnSubmit.classList.toggle('hidden', currentStep !== 5);

    if (currentStep === 3) {
        ensureMapInitialized();
        setTimeout(() => invalidateMapSize(), 120);
    }
    if (currentStep === 5) {
        populateResume();
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function renderPrograms(periode) {
    const container = document.getElementById('pg-program-list');
    if (!container) return;

    const available = [];
    if (periode.program_1_bulan) available.push('1_bulan');
    if (periode.program_3_bulan) available.push('3_bulan');
    if (periode.program_4_bulan) available.push('4_bulan');
    if (periode.program_5_bulan) available.push('5_bulan');

    const periodeNamaEl = document.getElementById('pg-periode-nama');
    const periodeProgEl = document.getElementById('pg-periode-programs');
    if (periodeNamaEl) periodeNamaEl.textContent = periode.nama || '-';
    if (periodeProgEl) {
        periodeProgEl.textContent = available.length
            ? available.map((k) => PROGRAM_META[k]?.title || k).join(', ')
            : '-';
    }

    if (!available.length) {
        container.innerHTML = '<span class="pg-hint">Belum ada program magang aktif pada periode ini.</span>';
        return;
    }

    container.innerHTML = available.map((key, idx) => {
        const meta = PROGRAM_META[key] || { title: key, meta: '' };
        const checked = available.length === 1 && idx === 0 ? 'checked' : '';
        const metaHtml = meta.meta ? `<div class="pg-program-meta">${escapeHtml(meta.meta)}</div>` : '';
        return `
            <label class="pg-program-card ${checked ? 'selected' : ''}">
                <input type="radio" name="pg_program" value="${key}" ${checked}>
                <div>
                    <div class="pg-program-title">${escapeHtml(meta.title)}</div>
                    ${metaHtml}
                </div>
            </label>
        `;
    }).join('');

    container.querySelectorAll('input[name="pg_program"]').forEach((radio) => {
        radio.addEventListener('change', () => {
            container.querySelectorAll('.pg-program-card').forEach((card) => card.classList.remove('selected'));
            radio.closest('.pg-program-card')?.classList.add('selected');
        });
    });
}

function applySyaratUI(periode) {
    syaratPeriode = {
        syarat_transkrip: Boolean(periode.syarat_transkrip),
        syarat_cv: Boolean(periode.syarat_cv),
        syarat_porto: Boolean(periode.syarat_porto),
        syarat_linkedin: periode.syarat_linkedin !== undefined ? Boolean(periode.syarat_linkedin) : true,
    };

    document.getElementById('pg-wrap-transkrip')?.classList.toggle('hidden', !syaratPeriode.syarat_transkrip);
    document.getElementById('pg-wrap-cv')?.classList.toggle('hidden', !syaratPeriode.syarat_cv);
    document.getElementById('pg-wrap-porto')?.classList.toggle('hidden', !syaratPeriode.syarat_porto);
    document.getElementById('pg-wrap-linkedin')?.classList.toggle('hidden', !syaratPeriode.syarat_linkedin);

    const anyDoc = syaratPeriode.syarat_transkrip || syaratPeriode.syarat_cv || syaratPeriode.syarat_porto || syaratPeriode.syarat_linkedin;
    document.getElementById('pg-docs-grid')?.classList.toggle('hidden', !anyDoc);
}

function setUnitMode(mode) {
    unitMode = mode === 'baru' ? 'baru' : 'existing';
    const tabEx = document.getElementById('tab-unit-existing');
    const tabNew = document.getElementById('tab-unit-baru');
    const panelEx = document.getElementById('panel-unit-existing');
    const panelNew = document.getElementById('panel-unit-baru');

    tabEx?.classList.toggle('active', unitMode === 'existing');
    tabEx?.setAttribute('aria-selected', unitMode === 'existing' ? 'true' : 'false');
    tabNew?.classList.toggle('active', unitMode === 'baru');
    tabNew?.setAttribute('aria-selected', unitMode === 'baru' ? 'true' : 'false');
    panelEx?.classList.toggle('hidden', unitMode !== 'existing');
    panelNew?.classList.toggle('hidden', unitMode !== 'baru');
}

function syncSelectedUnitStrip() {
    const strip = document.getElementById('pg-selected-unit-strip');
    const nameEl = document.getElementById('pg-selected-unit-name');
    const alamatEl = document.getElementById('pg-selected-unit-alamat');
    if (!strip) return;
    if (!selectedUnit) {
        strip.classList.add('hidden');
        return;
    }
    if (nameEl) nameEl.textContent = selectedUnit.nama;
    if (alamatEl) alamatEl.textContent = selectedUnit.alamat || 'Alamat belum tercatat di master data';
    strip.classList.remove('hidden');
}

function populateUnitWilayahDropdown(options) {
    const sel = document.getElementById('pg-filter-wilayah');
    if (!sel || !Array.isArray(options)) return;
    const groups = [
        { key: 'unit_induk', label: 'Unit Induk (UID / UIW / UIP)' },
        { key: 'subholding', label: 'Subholding PLN' },
        { key: 'anak_perusahaan', label: 'Anak Perusahaan' },
        { key: 'holding', label: 'Holding / Pusat' },
    ];
    let html = '<option value="">Semua Wilayah Kerja / Unit Induk</option>';
    groups.forEach((g) => {
        const items = options.filter((o) => o.tipe === g.key);
        if (!items.length) return;
        html += `<optgroup label="${escapeHtml(g.label)}">`;
        items.forEach((it) => {
            const lbl = it.singkatan ? `${it.nama} (${it.singkatan})` : it.nama;
            html += `<option value="${it.id}">${escapeHtml(lbl)}</option>`;
        });
        html += '</optgroup>';
    });
    sel.innerHTML = html;
    unitWilayahPopulated = true;
}

function renderUnitStatusBadge(u) {
    if (u.status_periode === 'membuka') {
        return `<span class="pg-unit-badge open tabular-nums">Tersedia (${u.kuota_tersisa}/${u.kuota_total})</span>`;
    }
    if (u.status_periode === 'penuh') {
        return `<span class="pg-unit-badge full tabular-nums">Penuh (0/${u.kuota_total})</span>`;
    }
    return '<span class="pg-unit-badge zero">Kuota 0 / Belum Aktif</span>';
}

async function loadPengajuanUnits(page = 1) {
    unitPage = page;
    const reqId = ++latestUnitReq;
    const tbody = document.getElementById('pg-unit-tbody');
    if (tbody) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 24px; color: #64748B;">Memuat daftar unit PLN...</td></tr>';
    }

    const search = (document.getElementById('pg-search-unit')?.value || '').trim();
    const wilayahId = (document.getElementById('pg-filter-wilayah')?.value || '').trim();
    const qs = new URLSearchParams({
        page: String(page),
        per_page: '12',
        include_wilayah: unitWilayahPopulated ? '0' : '1',
    });
    if (search) qs.set('search', search);
    if (wilayahId) qs.set('wilayah_id', wilayahId);

    try {
        const res = await fetch(`/api/mahasiswa/pengajuan_units.php?${qs.toString()}`);
        const json = await res.json();
        if (reqId !== latestUnitReq) return;
        if (!res.ok || !json.ok) {
            throw new Error(json.error || 'Gagal memuat daftar unit.');
        }

        if (!unitWilayahPopulated && Array.isArray(json.wilayah_options)) {
            populateUnitWilayahDropdown(json.wilayah_options);
        }

        const rows = json.data || [];
        const pag = json.pagination || { page: 1, per_page: 12, total_items: 0, total_pages: 1 };
        unitTotalPages = pag.total_pages || 1;

        if (!tbody) return;
        if (!rows.length) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="4" style="text-align: center; padding: 26px 16px; color: #475569;">
                        <div style="font-weight: 700; color: #0B192C; margin-bottom: 6px;">Unit tidak ditemukan di daftar master PLN</div>
                        <button type="button" id="btn-switch-to-baru" class="sp-btn-secondary" style="min-height: 36px; font-size: 0.82rem;">Buat Nama Unit Baru &rarr;</button>
                    </td>
                </tr>
            `;
            document.getElementById('btn-switch-to-baru')?.addEventListener('click', () => {
                const q = (document.getElementById('pg-search-unit')?.value || '').trim();
                setUnitMode('baru');
                const namaInput = document.getElementById('pg-unit-baru-nama');
                if (namaInput && q && !namaInput.value) namaInput.value = q;
                namaInput?.focus();
            });
        } else {
            tbody.innerHTML = rows.map((u) => {
                const isChosen = selectedUnit && selectedUnit.entitas_id === u.entitas_id;
                return `
                    <tr class="${isChosen ? 'is-chosen' : ''}">
                        <td>
                            <div style="font-weight: 700; color: #0B192C; line-height: 1.35;">${escapeHtml(u.nama)}</div>
                            ${u.parent_nama ? `<div style="font-size: 0.76rem; color: #64748B; margin-top: 2px;">${escapeHtml(u.parent_nama)}</div>` : ''}
                        </td>
                        <td style="color: #475569; font-size: 0.82rem; line-height: 1.4;">${escapeHtml(u.alamat || 'Alamat belum tercatat')}</td>
                        <td>${renderUnitStatusBadge(u)}</td>
                        <td style="text-align: right;">
                            <button type="button" class="btn-pg-pick ${isChosen ? 'is-selected' : ''}" data-entitas-id="${u.entitas_id}">
                                ${isChosen ? 'Dipilih' : 'Pilih'}
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');

            tbody.querySelectorAll('.btn-pg-pick').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const eid = parseInt(btn.dataset.entitasId || '0', 10);
                    const picked = rows.find((r) => r.entitas_id === eid);
                    if (!picked) return;
                    selectedUnit = picked;
                    syncSelectedUnitStrip();
                    tbody.querySelectorAll('tr').forEach((tr) => tr.classList.remove('is-chosen'));
                    tbody.querySelectorAll('.btn-pg-pick').forEach((b) => {
                        b.classList.remove('is-selected');
                        b.textContent = 'Pilih';
                    });
                    btn.classList.add('is-selected');
                    btn.textContent = 'Dipilih';
                    btn.closest('tr')?.classList.add('is-chosen');
                });
            });
        }

        const start = pag.total_items === 0 ? 0 : (pag.page - 1) * pag.per_page + 1;
        const end = Math.min(pag.page * pag.per_page, pag.total_items);
        const infoEl = document.getElementById('pg-unit-page-info');
        const numEl = document.getElementById('pg-unit-page-num');
        const prevBtn = document.getElementById('btn-pg-unit-prev');
        const nextBtn = document.getElementById('btn-pg-unit-next');
        if (infoEl) infoEl.textContent = pag.total_items ? `Menampilkan ${start}-${end} dari ${pag.total_items.toLocaleString('id-ID')} unit` : 'Menampilkan 0 unit';
        if (numEl) numEl.textContent = `Hal ${pag.page} / ${unitTotalPages}`;
        if (prevBtn) prevBtn.disabled = pag.page <= 1;
        if (nextBtn) nextBtn.disabled = pag.page >= unitTotalPages;
    } catch (err) {
        if (reqId !== latestUnitReq) return;
        if (tbody) {
            tbody.innerHTML = `<tr><td colspan="4" style="text-align: center; padding: 24px; color: #991B1B;">${escapeHtml(err.message || 'Gagal memuat daftar unit.')}</td></tr>`;
        }
    }
}

function setupPeminatan(list) {
    const container = document.getElementById('pg-peminatan-list');
    if (!container) return;
    if (!Array.isArray(list) || !list.length) {
        container.innerHTML = '<span class="pg-hint">Belum ada data peminatan.</span>';
        return;
    }
    container.innerHTML = list.map((p) => `
        <label class="pg-pem-item">
            <input type="checkbox" name="pg_peminatan" value="${p.id}">
            <span>${escapeHtml(p.nama)}</span>
        </label>
    `).join('');

    const cbs = container.querySelectorAll('input[name="pg_peminatan"]');
    cbs.forEach((cb) => {
        cb.addEventListener('change', () => {
            cb.closest('.pg-pem-item')?.classList.toggle('checked', cb.checked);
            const count = container.querySelectorAll('input[name="pg_peminatan"]:checked').length;
            cbs.forEach((other) => {
                if (!other.checked) {
                    other.disabled = count >= 3;
                    const lbl = other.closest('.pg-pem-item');
                    if (lbl) lbl.style.opacity = count >= 3 ? '0.5' : '1';
                }
            });
        });
    });
}

function ensureMapInitialized() {
    if (mapReady || typeof window.L === 'undefined') return;
    const container = document.getElementById('pg-map-domisili');
    if (!container) return;

    initMap('pg-map-domisili', (lat, lng) => {
        const latEl = document.getElementById('pg-lat');
        const lngEl = document.getElementById('pg-lng');
        if (latEl) latEl.value = Number(lat).toFixed(7);
        if (lngEl) lngEl.value = Number(lng).toFixed(7);
        showMapStatus(`Titik domisili dipilih: ${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)}`);
    });
    mapReady = true;

    const existingLat = parseFloat(document.getElementById('pg-lat')?.value || '');
    const existingLng = parseFloat(document.getElementById('pg-lng')?.value || '');
    if (!Number.isNaN(existingLat) && !Number.isNaN(existingLng)) {
        setMarker(existingLat, existingLng);
    }
}

function showMapStatus(msg, isError = false) {
    const el = document.getElementById('pg-map-status');
    if (!el) return;
    if (!msg) {
        el.className = 'sp-map-status hidden';
        el.textContent = '';
        return;
    }
    el.className = isError ? 'sp-map-status error' : 'sp-map-status';
    el.textContent = msg;
}

function getPgKelurahanValue() {
    const sel = document.getElementById('pg-kelurahan');
    const wrap = document.getElementById('pg-kelurahan-manual-wrap');
    const man = document.getElementById('pg-kelurahan-manual');
    if ((sel && sel.value === '__MANUAL__') || (wrap && !wrap.classList.contains('hidden'))) {
        return (man?.value || '').trim();
    }
    return (sel?.value || '').trim();
}

function selectPgOptionInsensitive(selectEl, targetValue) {
    if (!selectEl || !targetValue) return false;
    const raw = String(targetValue).trim();
    selectEl.value = raw;
    if (selectEl.value === raw) return true;
    const lower = raw.toLowerCase();
    for (const opt of selectEl.options) {
        if (opt.value && opt.value !== '__MANUAL__' && opt.value.trim().toLowerCase() === lower) {
            selectEl.value = opt.value;
            return true;
        }
    }
    return false;
}

function togglePgKelurahanManual(show, hintText = '', prefillVal = null, canSwitchBack = true) {
    const sel = document.getElementById('pg-kelurahan');
    const wrap = document.getElementById('pg-kelurahan-manual-wrap');
    const man = document.getElementById('pg-kelurahan-manual');
    const hint = document.getElementById('pg-kelurahan-manual-hint');
    const backBtn = document.getElementById('btn-pg-kelurahan-back');
    if (!wrap || !man) return;
    wrap.classList.toggle('hidden', !show);
    if (sel) sel.classList.toggle('hidden', show);
    if (hint && hintText) hint.textContent = hintText;
    if (backBtn) backBtn.classList.toggle('hidden', !(show && canSwitchBack));
    if (show) {
        if (prefillVal !== null) man.value = prefillVal;
    } else {
        man.value = '';
    }
}

function createWilayahController() {
    const provSel = document.getElementById('pg-provinsi');
    const kotaSel = document.getElementById('pg-kota');
    const kecSel = document.getElementById('pg-kecamatan');
    const kelSel = document.getElementById('pg-kelurahan');

    async function loadProvinces() {
        if (wilayahLoaded || !provSel) return;
        const res = await fetch('/api/wilayah.php?endpoint=provinces&limit=100');
        const json = await res.json();
        if (json.status === 'success' && Array.isArray(json.data)) {
            provSel.innerHTML = '<option value="">Pilih Provinsi...</option>';
            json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((p) => {
                const opt = document.createElement('option');
                opt.value = p.name;
                opt.dataset.code = p.code;
                opt.textContent = p.name;
                provSel.appendChild(opt);
            });
            wilayahLoaded = true;
        }
    }

    async function loadRegencies(prefill = null) {
        const code = provSel.options[provSel.selectedIndex]?.dataset.code || '';
        kotaSel.innerHTML = '<option value="">Pilih Kota/Kabupaten...</option>';
        kotaSel.disabled = true;
        kecSel.innerHTML = '<option value="">Pilih Kecamatan...</option>';
        kecSel.disabled = true;
        kelSel.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSel.disabled = true;
        if (!code) return;

        const res = await fetch(`/api/wilayah.php?endpoint=regencies&param=${encodeURIComponent(code)}&limit=200`);
        const json = await res.json();
        if (json.status === 'success' && Array.isArray(json.data)) {
            kotaSel.disabled = false;
            json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((r) => {
                const o = document.createElement('option');
                o.value = r.name;
                o.dataset.code = r.code;
                o.textContent = r.name;
                kotaSel.appendChild(o);
            });
            if (prefill?.kota_kabupaten) {
                kotaSel.value = prefill.kota_kabupaten;
                await loadDistricts(prefill);
            }
        }
    }

    async function loadDistricts(prefill = null) {
        const code = kotaSel.options[kotaSel.selectedIndex]?.dataset.code || '';
        kecSel.innerHTML = '<option value="">Pilih Kecamatan...</option>';
        kecSel.disabled = true;
        kelSel.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSel.disabled = true;
        if (!code) return;

        const res = await fetch(`/api/wilayah.php?endpoint=districts&param=${encodeURIComponent(code)}&limit=200`);
        const json = await res.json();
        if (json.status === 'success' && Array.isArray(json.data)) {
            kecSel.disabled = false;
            json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((d) => {
                const o = document.createElement('option');
                o.value = d.name;
                o.dataset.code = d.code;
                o.textContent = d.name;
                kecSel.appendChild(o);
            });
            if (prefill?.kecamatan) {
                selectPgOptionInsensitive(kecSel, prefill.kecamatan);
                await loadVillages(prefill);
            }
        }
    }

    async function loadVillages(prefill = null) {
        const code = kecSel.options[kecSel.selectedIndex]?.dataset.code || '';
        kelSel.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSel.disabled = true;
        togglePgKelurahanManual(false);
        if (!code) return;

        const appendManualOpt = () => {
            const mOpt = document.createElement('option');
            mOpt.value = '__MANUAL__';
            mOpt.textContent = 'Kelurahan tidak ada di daftar (ketik manual)';
            kelSel.appendChild(mOpt);
        };

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=villages&param=${encodeURIComponent(code)}&limit=300`);
            const json = await res.json();
            if (res.ok && json.status === 'success' && Array.isArray(json.data) && json.data.length > 0) {
                kelSel.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((v) => {
                    const o = document.createElement('option');
                    o.value = v.name;
                    o.dataset.code = v.code;
                    o.textContent = v.name;
                    kelSel.appendChild(o);
                });
                appendManualOpt();
                if (prefill?.kelurahan) {
                    if (!selectPgOptionInsensitive(kelSel, prefill.kelurahan)) {
                        kelSel.value = '__MANUAL__';
                        togglePgKelurahanManual(true, 'Kelurahan tersimpan menggunakan input manual.', prefill.kelurahan);
                    }
                }
            } else {
                kelSel.disabled = false;
                appendManualOpt();
                kelSel.value = '__MANUAL__';
                togglePgKelurahanManual(true, 'Daftar kelurahan sedang tidak tersedia. Ketik nama kelurahan Anda secara manual.', prefill?.kelurahan || '', false);
            }
        } catch (_) {
            kelSel.disabled = false;
            appendManualOpt();
            kelSel.value = '__MANUAL__';
            togglePgKelurahanManual(true, 'Daftar kelurahan sedang tidak tersedia. Ketik nama kelurahan Anda secara manual.', prefill?.kelurahan || '', false);
        }
    }

    provSel?.addEventListener('change', () => { togglePgKelurahanManual(false); loadRegencies(); });
    kotaSel?.addEventListener('change', () => { togglePgKelurahanManual(false); loadDistricts(); });
    kecSel?.addEventListener('change', () => loadVillages());
    kelSel?.addEventListener('change', () => {
        if (kelSel.value === '__MANUAL__') {
            togglePgKelurahanManual(true, 'Ketik nama kelurahan/desa sesuai domisili Anda.', null, true);
            document.getElementById('pg-kelurahan-manual')?.focus();
        } else {
            togglePgKelurahanManual(false);
        }
    });
    document.getElementById('btn-pg-kelurahan-back')?.addEventListener('click', () => {
        kelSel.value = '';
        togglePgKelurahanManual(false);
        kelSel.focus();
    });

    return {
        async prefill(data) {
            await loadProvinces();
            if (data?.provinsi && provSel) {
                selectPgOptionInsensitive(provSel, data.provinsi);
                await loadRegencies(data);
            }
        },
    };
}

async function fillFromProfile(data, wilayahCtrl) {
    if (!data) return;
    const setVal = (id, val) => {
        const el = document.getElementById(id);
        if (el && val !== null && val !== undefined && String(val).trim() !== '') {
            el.value = String(val).trim();
        }
    };

    setVal('pg-nama', data.nama);
    setVal('pg-jk', data.jenis_kelamin);
    setVal('pg-hp', data.no_hp);
    setVal('pg-ipk', data.ipk);
    setVal('pg-sks', data.jumlah_sks);
    setVal('pg-transkrip', data.transkrip_link);
    setVal('pg-cv', data.cv_link);
    setVal('pg-linkedin', data.linkedin_link);
    setVal('pg-porto', data.porto_link);
    setVal('pg-alamat', data.alamat_lengkap);
    setVal('pg-rt', data.rt);
    setVal('pg-rw', data.rw);
    setVal('pg-lat', data.lat);
    setVal('pg-lng', data.lng);

    ['pg-transkrip', 'pg-cv', 'pg-linkedin', 'pg-porto'].forEach((id) => {
        document.getElementById(id)?.dispatchEvent(new Event('input'));
    });

    await wilayahCtrl.prefill(data);
}

function validateStep(step) {
    showError('');

    if (step === 1) {
        const prog = document.querySelector('input[name="pg_program"]:checked');
        if (!prog) {
            showError('Silakan pilih program magang terlebih dahulu.');
            return false;
        }
        if (unitMode === 'existing') {
            if (!selectedUnit || !selectedUnit.entitas_id) {
                showError('Silakan pilih unit PLN tujuan dari tabel atau gunakan tab Buat Unit Baru.');
                return false;
            }
        } else {
            const namaBaru = (document.getElementById('pg-unit-baru-nama')?.value || '').trim();
            const alamatBaru = (document.getElementById('pg-unit-baru-alamat')?.value || '').trim();
            if (namaBaru.length < 3) {
                showError('Nama unit/kantor PLN baru wajib diisi minimal 3 karakter.');
                document.getElementById('pg-unit-baru-nama')?.focus();
                return false;
            }
            if (alamatBaru.length < 8) {
                showError('Alamat lengkap kantor tujuan wajib diisi minimal 8 karakter.');
                document.getElementById('pg-unit-baru-alamat')?.focus();
                return false;
            }
        }
        return true;
    }

    if (step === 2) {
        const nama = (document.getElementById('pg-nama')?.value || '').trim();
        const jk = (document.getElementById('pg-jk')?.value || '').trim();
        const hp = (document.getElementById('pg-hp')?.value || '').trim();
        const ipkStr = (document.getElementById('pg-ipk')?.value || '').trim();
        const sksStr = (document.getElementById('pg-sks')?.value || '').trim();

        if (!nama || !jk || !hp || !ipkStr || !sksStr) {
            showError('Lengkapi Nama Lengkap, Jenis Kelamin, No. HP, IPK, dan Jumlah SKS.');
            return false;
        }
        const ipk = parseFloat(ipkStr);
        const sks = parseInt(sksStr, 10);
        if (Number.isNaN(ipk) || ipk < 0 || ipk > 4) {
            showError('IPK harus berada antara 0.00 sampai 4.00.');
            return false;
        }
        const progVal = document.querySelector('input[name="pg_program"]:checked')?.value || '';
        if (progVal === '5_bulan' && (ipk < 3.0 || sks < 110)) {
            showError('Magang 5 Bulan mensyaratkan IPK minimal 3.00 dan minimal 110 SKS.');
            return false;
        }

        const docChecks = [
            { id: 'pg-transkrip', label: 'Transkrip Nilai', req: syaratPeriode.syarat_transkrip },
            { id: 'pg-cv', label: 'CV', req: syaratPeriode.syarat_cv },
            { id: 'pg-linkedin', label: 'LinkedIn', req: syaratPeriode.syarat_linkedin },
            { id: 'pg-porto', label: 'Portofolio', req: syaratPeriode.syarat_porto },
        ];
        for (const d of docChecks) {
            if (!d.req) continue;
            const raw = (document.getElementById(d.id)?.value || '').trim();
            if (!raw) {
                showError(`Tautan ${d.label} wajib diisi.`);
                document.getElementById(d.id)?.focus();
                return false;
            }
            if (!isValidHttpUrl(normalizeUrlInput(raw))) {
                showError(`Format tautan ${d.label} tidak valid.`);
                document.getElementById(d.id)?.focus();
                return false;
            }
        }

        const pemCount = document.querySelectorAll('input[name="pg_peminatan"]:checked').length;
        if (pemCount === 0 || pemCount > 3) {
            showError('Pilih minimal 1 dan maksimal 3 bidang peminatan.');
            return false;
        }
        return true;
    }

    if (step === 3) {
        const reqIds = [
            { id: 'pg-lat', label: 'Titik lokasi peta (Latitude/Longitude)' },
            { id: 'pg-lng', label: 'Titik lokasi peta (Latitude/Longitude)' },
            { id: 'pg-alamat', label: 'Alamat Lengkap Domisili' },
            { id: 'pg-rt', label: 'RT' },
            { id: 'pg-rw', label: 'RW' },
            { id: 'pg-provinsi', label: 'Provinsi' },
            { id: 'pg-kota', label: 'Kota/Kabupaten' },
            { id: 'pg-kecamatan', label: 'Kecamatan' },
        ];
        for (const f of reqIds) {
            const v = (document.getElementById(f.id)?.value || '').trim();
            if (!v) {
                showError(`${f.label} wajib diisi.`);
                document.getElementById(f.id)?.focus();
                return false;
            }
        }
        if (!getPgKelurahanValue()) {
            const kelSel = document.getElementById('pg-kelurahan');
            showError('Kelurahan wajib dipilih atau diketik manual.');
            document.getElementById(kelSel && kelSel.value === '__MANUAL__' ? 'pg-kelurahan-manual' : 'pg-kelurahan')?.focus();
            return false;
        }
        return true;
    }

    if (step === 4) {
        const picNama = (document.getElementById('pg-pic-nama')?.value || '').trim();
        const picKontak = (document.getElementById('pg-pic-kontak')?.value || '').replace(/[^0-9]/g, '');
        const buktiRaw = (document.getElementById('pg-bukti-link')?.value || '').trim();

        if (picNama.length < 3) {
            showError('Nama PIC unit wajib diisi minimal 3 karakter.');
            document.getElementById('pg-pic-nama')?.focus();
            return false;
        }
        if (picKontak.length < 10 || picKontak.length > 15) {
            showError('Nomor HP/WhatsApp PIC tidak valid (10 sampai 15 digit, contoh 081234567890).');
            document.getElementById('pg-pic-kontak')?.focus();
            return false;
        }
        if (!buktiRaw) {
            showError('Tautan bukti persetujuan dari unit PLN terkait (Google Drive / OneDrive) wajib diisi.');
            document.getElementById('pg-bukti-link')?.focus();
            return false;
        }
        if (!isValidHttpUrl(normalizeUrlInput(buktiRaw))) {
            showError('Format tautan bukti persetujuan dari unit PLN terkait tidak valid.');
            document.getElementById('pg-bukti-link')?.focus();
            return false;
        }
        return true;
    }

    return true;
}

function populateResume() {
    const progVal = document.querySelector('input[name="pg_program"]:checked')?.value || '';
    const progMeta = PROGRAM_META[progVal]?.title || progVal || '-';

    const unitNameEl = document.getElementById('res-pg-unit');
    const unitAlamatEl = document.getElementById('res-pg-unit-alamat');
    if (unitMode === 'baru') {
        const n = (document.getElementById('pg-unit-baru-nama')?.value || '').trim();
        const a = (document.getElementById('pg-unit-baru-alamat')?.value || '').trim();
        if (unitNameEl) unitNameEl.innerHTML = `${escapeHtml(n)} <span class="pg-unit-badge full" style="margin-left: 6px;">Usulan Unit Baru</span>`;
        if (unitAlamatEl) unitAlamatEl.textContent = a;
    } else if (selectedUnit) {
        if (unitNameEl) unitNameEl.textContent = selectedUnit.nama;
        if (unitAlamatEl) unitAlamatEl.textContent = selectedUnit.alamat || '';
    }

    const setText = (id, text) => {
        const el = document.getElementById(id);
        if (el) el.textContent = text;
    };

    setText('res-pg-program', `${progMeta} (${activePeriode?.nama || ''})`);

    const picNama = (document.getElementById('pg-pic-nama')?.value || '').trim();
    const picJab = (document.getElementById('pg-pic-jabatan')?.value || '').trim();
    setText('res-pg-pic-nama', picJab ? `${picNama} (${picJab})` : picNama);
    setText('res-pg-pic-kontak', (document.getElementById('pg-pic-kontak')?.value || '').trim());

    const buktiUrl = normalizeUrlInput(document.getElementById('pg-bukti-link')?.value || '');
    const buktiEl = document.getElementById('res-pg-bukti');
    if (buktiEl) {
        buktiEl.innerHTML = buktiUrl
            ? `<a href="${escapeHtml(buktiUrl)}" target="_blank" rel="noopener noreferrer" style="color: #007A8C; text-decoration: underline;">Buka Bukti Persetujuan &rarr;</a>`
            : '-';
    }
    setText('res-pg-catatan', (document.getElementById('pg-catatan')?.value || '').trim() || '-');

    const namaMhs = (document.getElementById('pg-nama')?.value || '').trim();
    const nimMhs = authStatusData?.user?.nim || '-';
    setText('res-pg-mhs', `${namaMhs} (${nimMhs})`);

    const ipk = (document.getElementById('pg-ipk')?.value || '').trim();
    const sks = (document.getElementById('pg-sks')?.value || '').trim();
    const hp = (document.getElementById('pg-hp')?.value || '').trim();
    setText('res-pg-akademik', `IPK ${ipk} | ${sks} SKS | ${hp}`);

    const almt = (document.getElementById('pg-alamat')?.value || '').trim();
    const rt = (document.getElementById('pg-rt')?.value || '').trim();
    const rw = (document.getElementById('pg-rw')?.value || '').trim();
    const kel = getPgKelurahanValue();
    const kec = (document.getElementById('pg-kecamatan')?.value || '').trim();
    const kota = (document.getElementById('pg-kota')?.value || '').trim();
    const prov = (document.getElementById('pg-provinsi')?.value || '').trim();
    setText('res-pg-domisili', `${almt}, RT ${rt}/RW ${rw}, ${kel}, ${kec}, ${kota}, ${prov}`);
}

async function handleSubmit(e) {
    e.preventDefault();
    if (!validateStep(1) || !validateStep(2) || !validateStep(3) || !validateStep(4)) return;

    const btn = document.getElementById('btn-pg-submit');
    const orig = btn ? btn.textContent : 'Kirim Pengajuan';
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Mengirim...';
    }

    const peminatan = Array.from(document.querySelectorAll('input[name="pg_peminatan"]:checked'))
        .map((cb) => parseInt(cb.value, 10));

    const payload = {
        periode_id: activePeriode.id,
        program: document.querySelector('input[name="pg_program"]:checked')?.value || '',
        unit_mode: unitMode,
        entitas_id: unitMode === 'existing' ? selectedUnit?.entitas_id : null,
        unit_baru_nama: unitMode === 'baru' ? (document.getElementById('pg-unit-baru-nama')?.value || '').trim() : '',
        unit_baru_alamat: unitMode === 'baru' ? (document.getElementById('pg-unit-baru-alamat')?.value || '').trim() : '',
        nama: (document.getElementById('pg-nama')?.value || '').trim(),
        jenis_kelamin: (document.getElementById('pg-jk')?.value || '').trim(),
        no_hp: (document.getElementById('pg-hp')?.value || '').trim(),
        ipk: (document.getElementById('pg-ipk')?.value || '').trim(),
        jumlah_sks: (document.getElementById('pg-sks')?.value || '').trim(),
        transkrip_path: syaratPeriode.syarat_transkrip ? normalizeUrlInput(document.getElementById('pg-transkrip')?.value || '') : '',
        cv_path: syaratPeriode.syarat_cv ? normalizeUrlInput(document.getElementById('pg-cv')?.value || '') : '',
        linkedin_link: syaratPeriode.syarat_linkedin ? normalizeUrlInput(document.getElementById('pg-linkedin')?.value || '') : '',
        porto_path: syaratPeriode.syarat_porto ? normalizeUrlInput(document.getElementById('pg-porto')?.value || '') : '',
        peminatan,
        lat: (document.getElementById('pg-lat')?.value || '').trim(),
        lng: (document.getElementById('pg-lng')?.value || '').trim(),
        alamat_lengkap: (document.getElementById('pg-alamat')?.value || '').trim(),
        rt: (document.getElementById('pg-rt')?.value || '').trim(),
        rw: (document.getElementById('pg-rw')?.value || '').trim(),
        provinsi: (document.getElementById('pg-provinsi')?.value || '').trim(),
        kota_kabupaten: (document.getElementById('pg-kota')?.value || '').trim(),
        kecamatan: (document.getElementById('pg-kecamatan')?.value || '').trim(),
        kelurahan: getPgKelurahanValue(),
        pengajuan_pic_nama: (document.getElementById('pg-pic-nama')?.value || '').trim(),
        pengajuan_pic_kontak: (document.getElementById('pg-pic-kontak')?.value || '').trim(),
        pengajuan_pic_jabatan: (document.getElementById('pg-pic-jabatan')?.value || '').trim(),
        pengajuan_bukti_link: normalizeUrlInput(document.getElementById('pg-bukti-link')?.value || ''),
        pengajuan_catatan: (document.getElementById('pg-catatan')?.value || '').trim(),
    };

    try {
        const res = await fetch('/api/mahasiswa/pengajuan_submit.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const json = await res.json();
        if (!res.ok || !json.ok) {
            throw new Error(json.error || 'Gagal mengirim pengajuan.');
        }

        window.location.href = '/status.html';
    } catch (err) {
        showError(err.message || 'Terjadi gangguan saat mengirim pengajuan.');
        if (btn) {
            btn.disabled = false;
            btn.textContent = orig;
        }
    }
}

document.addEventListener('DOMContentLoaded', async () => {
    const wilayahCtrl = createWilayahController();

    bindTestLink('pg-transkrip', 'btn-pg-test-transkrip');
    bindTestLink('pg-cv', 'btn-pg-test-cv');
    bindTestLink('pg-linkedin', 'btn-pg-test-linkedin');
    bindTestLink('pg-porto', 'btn-pg-test-porto');
    bindTestLink('pg-bukti-link', 'btn-pg-test-bukti');

    document.getElementById('tab-unit-existing')?.addEventListener('click', () => setUnitMode('existing'));
    document.getElementById('tab-unit-baru')?.addEventListener('click', () => setUnitMode('baru'));
    document.getElementById('btn-clear-selected-unit')?.addEventListener('click', () => {
        selectedUnit = null;
        syncSelectedUnitStrip();
        loadPengajuanUnits(unitPage);
    });

    document.getElementById('pg-search-unit')?.addEventListener('input', () => {
        clearTimeout(unitSearchTimer);
        unitSearchTimer = setTimeout(() => loadPengajuanUnits(1), 320);
    });
    document.getElementById('pg-filter-wilayah')?.addEventListener('change', () => loadPengajuanUnits(1));
    document.getElementById('btn-pg-unit-prev')?.addEventListener('click', () => {
        if (unitPage > 1) loadPengajuanUnits(unitPage - 1);
    });
    document.getElementById('btn-pg-unit-next')?.addEventListener('click', () => {
        if (unitPage < unitTotalPages) loadPengajuanUnits(unitPage + 1);
    });

    document.getElementById('pg-hp')?.addEventListener('input', (e) => {
        e.target.value = e.target.value.replace(/[^0-9]/g, '').slice(0, 15);
    });
    document.getElementById('pg-pic-kontak')?.addEventListener('input', (e) => {
        e.target.value = e.target.value.replace(/[^0-9+]/g, '').slice(0, 16);
    });

    const handleMapSearch = async () => {
        const inp = document.getElementById('pg-search-lokasi');
        const btn = document.getElementById('btn-pg-search-lokasi');
        const q = (inp?.value || '').trim();
        if (!q) {
            showMapStatus('Ketikkan nama jalan atau daerah terlebih dahulu.', true);
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Mencari...';
        }
        try {
            await searchLocation(
                q,
                (lat, lng) => {
                    const latEl = document.getElementById('pg-lat');
                    const lngEl = document.getElementById('pg-lng');
                    if (latEl) latEl.value = Number(lat).toFixed(7);
                    if (lngEl) lngEl.value = Number(lng).toFixed(7);
                    showMapStatus(`Pin dipindahkan ke ${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)}.`);
                },
                (errMsg) => showMapStatus(errMsg || 'Lokasi tidak ditemukan.', true)
            );
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Cari';
            }
        }
    };
    document.getElementById('btn-pg-search-lokasi')?.addEventListener('click', handleMapSearch);
    document.getElementById('pg-search-lokasi')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleMapSearch();
        }
    });

    document.getElementById('btn-pg-prev')?.addEventListener('click', () => {
        if (currentStep > 1) {
            currentStep--;
            updateStepUI();
        }
    });
    document.getElementById('btn-pg-next')?.addEventListener('click', () => {
        if (validateStep(currentStep)) {
            currentStep++;
            updateStepUI();
        }
    });
    document.getElementById('form-pengajuan')?.addEventListener('submit', handleSubmit);

    try {
        const statusRes = await fetch('/api/auth/status.php');
        const statusData = await statusRes.json();
        if (!statusRes.ok || !statusData.authenticated) {
            window.location.replace('/login.html?return_to=/pengajuan.html');
            return;
        }
        if (statusData.role === 'admin') {
            window.location.replace(statusData.redirect_to || '/admin/index.html');
            return;
        }

        authStatusData = statusData;
        csrfToken = statusData.csrf_token || '';

        if (statusData.sudah_mendaftar) {
            showAlreadyRegisteredState(statusData.pendaftaran_aktif || null, statusData.periode_aktif?.nama || '');
            return;
        }

        if (statusData.pengajuan_aktif === false) {
            showClosedState(
                'Jalur Pengajuan Sedang Ditutup',
                'Saat ini fitur Pengajuan Mandiri sedang dinonaktifkan oleh Admin BLKA.'
            );
            return;
        }

        const [periodeRes, profilRes, pemRes] = await Promise.all([
            fetch('/api/periode/aktif.php').catch(() => null),
            fetch('/api/mahasiswa/profil.php').catch(() => null),
            fetch('/api/peminatan/list.php').catch(() => null),
        ]);

        if (!periodeRes || !periodeRes.ok) {
            showClosedState(
                'Pengajuan Belum Dibuka',
                'Saat ini belum ada periode pendaftaran magang yang dibuka oleh Admin BLKA.'
            );
            return;
        }
        const periodeJson = await periodeRes.json();
        if (!periodeJson.ok || !periodeJson.periode) {
            showClosedState(
                'Pengajuan Belum Dibuka',
                'Saat ini belum ada periode pendaftaran magang yang dibuka oleh Admin BLKA.'
            );
            return;
        }
        activePeriode = periodeJson.periode;

        const isEligible = statusData.is_eligible_pendaftaran_aktif !== false && statusData.is_eligible_angkatan !== false;
        if (!isEligible) {
            document.getElementById('pg-loading-box')?.classList.add('hidden');
            const box = document.getElementById('pg-ineligible-box');
            const pill = document.getElementById('pg-ineligible-pill');
            const desc = document.getElementById('pg-ineligible-desc');
            if (pill) pill.textContent = `Khusus Angkatan ${statusData.angkatan_eligible || '-'}`;
            if (desc) {
                desc.innerHTML = `Periode <strong>${escapeHtml(activePeriode.nama)}</strong> dibuka khusus untuk <strong>Angkatan ${escapeHtml(statusData.angkatan_eligible || '-')}</strong>. Angkatan Anda (<strong>${escapeHtml(statusData.mhs_angkatan || '-')}</strong>) belum dapat mengajukan pada gelombang ini.`;
            }
            box?.classList.remove('hidden');
            return;
        }

        renderPrograms(activePeriode);
        applySyaratUI(activePeriode);

        if (pemRes && pemRes.ok) {
            const pemJson = await pemRes.json();
            if (pemJson && Array.isArray(pemJson.data)) {
                setupPeminatan(pemJson.data);
            }
        }

        if (profilRes && profilRes.ok) {
            const profilJson = await profilRes.json();
            if (profilJson?.ok && profilJson.data) {
                await fillFromProfile(profilJson.data, wilayahCtrl);
            }
        }

        document.getElementById('pg-loading-box')?.classList.add('hidden');
        document.getElementById('pg-wizard-wrap')?.classList.remove('hidden');
        updateStepUI();
        await loadPengajuanUnits(1);
    } catch (err) {
        showClosedState('Gagal Memuat Halaman', err.message || 'Terjadi gangguan koneksi ke server.');
    }
});
