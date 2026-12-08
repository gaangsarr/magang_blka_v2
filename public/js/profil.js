/**
 * public/js/profil.js
 * Halaman Profil, Tautan Berkas & Lokasi Domisili Mahasiswa (/profil.html)
 */

import { initMap, setMarker, searchLocation, invalidateMapSize } from './map.js';

let csrfToken = '';
let mapReady = false;
let wilayahReady = false;
let wilayahApi = null;
let feedbackTimer = null;
let syaratPeriode = {
    syarat_transkrip: true,
    syarat_cv: true,
    syarat_linkedin: true,
};

const LINK_FIELDS = [
    { inputId: 'p-transkrip', btnId: 'btn-test-transkrip' },
    { inputId: 'p-cv', btnId: 'btn-test-cv' },
    { inputId: 'p-linkedin', btnId: 'btn-test-linkedin' },
    { inputId: 'p-porto', btnId: 'btn-test-porto' },
];

function isValidHttpUrl(val) {
    if (!val) return false;
    try {
        const u = new URL(val);
        return u.protocol === 'http:' || u.protocol === 'https:';
    } catch (_) {
        return false;
    }
}

function syncTestLinkButton(inputId, btnId) {
    const input = document.getElementById(inputId);
    const btn = document.getElementById(btnId);
    if (!input || !btn) return;
    let val = (input.value || '').trim();
    if (inputId === 'p-linkedin' && val && !/^https?:\/\//i.test(val) && /^(?:www\.)?(?:linkedin\.com|linked\.in|lnkd\.in)\//i.test(val)) {
        val = 'https://' + val;
    }
    if (isValidHttpUrl(val)) {
        btn.href = val;
        btn.classList.remove('disabled');
        btn.setAttribute('aria-disabled', 'false');
    } else {
        btn.href = '#';
        btn.classList.add('disabled');
        btn.setAttribute('aria-disabled', 'true');
    }
}

function showFeedback(message, type = 'success') {
    const box = document.getElementById('profil-feedback');
    if (!box) return;
    if (feedbackTimer) {
        clearTimeout(feedbackTimer);
        feedbackTimer = null;
    }
    if (!message) {
        box.className = 'sp-feedback-banner hidden';
        box.innerHTML = '';
        return;
    }

    const isError = type === 'error';
    const title = isError ? 'Gagal Menyimpan' : 'Berhasil Disimpan';
    const iconSvg = isError
        ? '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><circle cx="12" cy="16" r="0.8" fill="currentColor" stroke="none"/></svg>'
        : '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';

    box.innerHTML = '';
    const iconWrap = document.createElement('span');
    iconWrap.className = 'sp-feedback-icon';
    iconWrap.innerHTML = iconSvg;

    const body = document.createElement('div');
    body.className = 'sp-feedback-body';

    const titleEl = document.createElement('div');
    titleEl.className = 'sp-feedback-title';
    titleEl.textContent = title;

    const msgEl = document.createElement('div');
    msgEl.className = 'sp-feedback-msg';
    msgEl.textContent = message;

    body.appendChild(titleEl);
    body.appendChild(msgEl);

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'sp-feedback-close';
    closeBtn.setAttribute('aria-label', 'Tutup notifikasi');
    closeBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
    closeBtn.addEventListener('click', () => showFeedback(''));

    box.appendChild(iconWrap);
    box.appendChild(body);
    box.appendChild(closeBtn);

    box.className = `sp-feedback-banner ${isError ? 'error' : 'success'}`;

    if (!isError) {
        feedbackTimer = setTimeout(() => showFeedback(''), 5000);
    }
}

function showMapStatus(message, isError = false) {
    const el = document.getElementById('p-map-status');
    if (!el) return;
    if (!message) {
        el.className = 'sp-map-status hidden';
        el.textContent = '';
        return;
    }
    el.className = isError ? 'sp-map-status error' : 'sp-map-status';
    el.textContent = message;
}

function updateCoordinateInputs(lat, lng) {
    const latEl = document.getElementById('p-lat');
    const lngEl = document.getElementById('p-lng');
    if (latEl) latEl.value = Number(lat).toFixed(7);
    if (lngEl) lngEl.value = Number(lng).toFixed(7);
    refreshLiveProgress();
}

function setupProfileMap() {
    if (mapReady || typeof window.L === 'undefined') return;
    const container = document.getElementById('p-map-domisili');
    if (!container) return;

    initMap('p-map-domisili', (lat, lng) => {
        updateCoordinateInputs(lat, lng);
        showMapStatus(`Titik domisili dipilih: ${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)}`);
    });
    mapReady = true;
    invalidateMapSize();
}

function getProfilKelurahanValue() {
    const sel = document.getElementById('p-kelurahan');
    const wrap = document.getElementById('p-kelurahan-manual-wrap');
    const man = document.getElementById('p-kelurahan-manual');
    if ((sel && sel.value === '__MANUAL__') || (wrap && !wrap.classList.contains('hidden'))) {
        return (man?.value || '').trim();
    }
    return (sel?.value || '').trim();
}

function selectOptionCaseInsensitive(selectEl, targetValue) {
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

function toggleProfilKelurahanManual(show, hintText = '', prefillVal = null, canSwitchBack = true) {
    const sel = document.getElementById('p-kelurahan');
    const wrap = document.getElementById('p-kelurahan-manual-wrap');
    const man = document.getElementById('p-kelurahan-manual');
    const hint = document.getElementById('p-kelurahan-manual-hint');
    const backBtn = document.getElementById('btn-p-kelurahan-back');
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

function initWilayahController() {
    const provSelect = document.getElementById('p-provinsi');
    const kotaSelect = document.getElementById('p-kota');
    const kecSelect = document.getElementById('p-kecamatan');
    const kelSelect = document.getElementById('p-kelurahan');

    if (!provSelect || !kotaSelect || !kecSelect || !kelSelect) return null;

    async function loadProvinces() {
        if (wilayahReady) return;
        try {
            const res = await fetch('/api/wilayah.php?endpoint=provinces&limit=100');
            const json = await res.json();
            if (json.status === 'success' && Array.isArray(json.data)) {
                provSelect.innerHTML = '<option value="">Pilih Provinsi...</option>';
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((p) => {
                    const opt = document.createElement('option');
                    opt.value = p.name;
                    opt.dataset.code = p.code;
                    opt.textContent = p.name;
                    provSelect.appendChild(opt);
                });
                wilayahReady = true;
            }
        } catch (err) {
            console.error('[profil.js] Gagal memuat provinsi:', err);
        }
    }

    async function loadRegencies(prefill = null) {
        const opt = provSelect.options[provSelect.selectedIndex];
        const code = opt ? opt.dataset.code : '';

        kotaSelect.innerHTML = '<option value="">Pilih Kota/Kabupaten...</option>';
        kotaSelect.disabled = true;
        kecSelect.innerHTML = '<option value="">Pilih Kecamatan...</option>';
        kecSelect.disabled = true;
        kelSelect.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSelect.disabled = true;

        if (!code) return;

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=regencies&param=${encodeURIComponent(code)}&limit=200`);
            const json = await res.json();
            if (json.status === 'success' && Array.isArray(json.data)) {
                kotaSelect.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((r) => {
                    const o = document.createElement('option');
                    o.value = r.name;
                    o.dataset.code = r.code;
                    o.textContent = r.name;
                    kotaSelect.appendChild(o);
                });
                if (prefill && prefill.kota_kabupaten) {
                    kotaSelect.value = prefill.kota_kabupaten;
                    await loadDistricts(prefill);
                }
            }
        } catch (err) {
            console.error('[profil.js] Gagal memuat kota/kabupaten:', err);
        }
    }

    async function loadDistricts(prefill = null) {
        const opt = kotaSelect.options[kotaSelect.selectedIndex];
        const code = opt ? opt.dataset.code : '';

        kecSelect.innerHTML = '<option value="">Pilih Kecamatan...</option>';
        kecSelect.disabled = true;
        kelSelect.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSelect.disabled = true;

        if (!code) return;

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=districts&param=${encodeURIComponent(code)}&limit=200`);
            const json = await res.json();
            if (json.status === 'success' && Array.isArray(json.data)) {
                kecSelect.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((d) => {
                    const o = document.createElement('option');
                    o.value = d.name;
                    o.dataset.code = d.code;
                    o.textContent = d.name;
                    kecSelect.appendChild(o);
                });
                if (prefill && prefill.kecamatan) {
                    selectOptionCaseInsensitive(kecSelect, prefill.kecamatan);
                    await loadVillages(prefill);
                }
            }
        } catch (err) {
            console.error('[profil.js] Gagal memuat kecamatan:', err);
        }
    }

    async function loadVillages(prefill = null) {
        const opt = kecSelect.options[kecSelect.selectedIndex];
        const code = opt ? opt.dataset.code : '';

        kelSelect.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSelect.disabled = true;
        toggleProfilKelurahanManual(false);

        if (!code) return;

        const appendManualOpt = () => {
            const mOpt = document.createElement('option');
            mOpt.value = '__MANUAL__';
            mOpt.textContent = 'Kelurahan tidak ada di daftar (ketik manual)';
            kelSelect.appendChild(mOpt);
        };

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=villages&param=${encodeURIComponent(code)}&limit=300`);
            const json = await res.json();
            if (res.ok && json.status === 'success' && Array.isArray(json.data) && json.data.length > 0) {
                kelSelect.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach((v) => {
                    const o = document.createElement('option');
                    o.value = v.name;
                    o.textContent = v.name;
                    kelSelect.appendChild(o);
                });
                appendManualOpt();
                if (prefill && prefill.kelurahan) {
                    if (!selectOptionCaseInsensitive(kelSelect, prefill.kelurahan)) {
                        kelSelect.value = '__MANUAL__';
                        toggleProfilKelurahanManual(true, 'Kelurahan tersimpan menggunakan input manual.', prefill.kelurahan);
                    }
                }
            } else {
                kelSelect.disabled = false;
                appendManualOpt();
                kelSelect.value = '__MANUAL__';
                toggleProfilKelurahanManual(true, 'Daftar kelurahan sedang tidak tersedia. Ketik nama kelurahan Anda secara manual.', prefill?.kelurahan || '', false);
            }
        } catch (err) {
            console.error('[profil.js] Gagal memuat kelurahan:', err);
            kelSelect.disabled = false;
            appendManualOpt();
            kelSelect.value = '__MANUAL__';
            toggleProfilKelurahanManual(true, 'Daftar kelurahan sedang tidak tersedia. Ketik nama kelurahan Anda secara manual.', prefill?.kelurahan || '', false);
        }
    }

    provSelect.addEventListener('change', () => { toggleProfilKelurahanManual(false); loadRegencies(); refreshLiveProgress(); });
    kotaSelect.addEventListener('change', () => { toggleProfilKelurahanManual(false); loadDistricts(); refreshLiveProgress(); });
    kecSelect.addEventListener('change', () => { loadVillages(); refreshLiveProgress(); });
    kelSelect.addEventListener('change', () => {
        if (kelSelect.value === '__MANUAL__') {
            toggleProfilKelurahanManual(true, 'Ketik nama kelurahan/desa sesuai KTP atau domisili Anda.', null, true);
            document.getElementById('p-kelurahan-manual')?.focus();
        } else {
            toggleProfilKelurahanManual(false);
        }
        refreshLiveProgress();
    });
    document.getElementById('btn-p-kelurahan-back')?.addEventListener('click', () => {
        kelSelect.value = '';
        toggleProfilKelurahanManual(false);
        kelSelect.focus();
        refreshLiveProgress();
    });
    document.getElementById('p-kelurahan-manual')?.addEventListener('input', () => refreshLiveProgress());

    return {
        async prefill(data) {
            await loadProvinces();
            if (data && data.provinsi) {
                selectOptionCaseInsensitive(provSelect, data.provinsi);
                await loadRegencies(data);
            }
        },
    };
}

function computeLiveReadiness() {
    const val = (id) => (document.getElementById(id)?.value || '').trim();
    const hasNama = val('p-nama') !== '';
    const jk = val('p-jk');
    const hasJk = jk === 'L' || jk === 'P';
    const hasHp = val('p-hp') !== '';
    const hasIpk = val('p-ipk') !== '';
    const hasSks = val('p-sks') !== '';
    const hasDomisili = val('p-lat') !== ''
        && val('p-lng') !== ''
        && val('p-alamat') !== ''
        && val('p-rt') !== ''
        && val('p-rw') !== ''
        && val('p-provinsi') !== ''
        && val('p-kota') !== ''
        && val('p-kecamatan') !== ''
        && getProfilKelurahanValue() !== '';

    const checks = [hasNama, hasJk, hasHp, hasIpk, hasSks, hasDomisili];
    if (syaratPeriode.syarat_transkrip !== false) checks.push(val('p-transkrip') !== '');
    if (syaratPeriode.syarat_cv !== false) checks.push(val('p-cv') !== '');
    if (syaratPeriode.syarat_linkedin !== false) checks.push(val('p-linkedin') !== '');

    const total = checks.length;
    const filled = checks.filter(Boolean).length;
    const percent = total > 0 ? Math.round((filled / total) * 100) : 100;
    return {
        percent,
        filled_count: filled,
        total_required: total,
        is_complete: filled >= total,
    };
}

function refreshLiveProgress() {
    updateProgressUI(computeLiveReadiness());
}

function updateProgressUI(kel) {
    if (!kel) return;
    const pct = kel.percent || 0;
    const pill = document.getElementById('profil-pct-pill');
    const fill = document.getElementById('profil-progress-fill');
    if (pill) {
        pill.textContent = `${pct}% (${kel.filled_count}/${kel.total_required} wajib)`;
        pill.className = `sp-status-pill tabular-nums ${kel.is_complete ? 'open' : 'wait'}`;
    }
    if (fill) {
        fill.style.width = `${pct}%`;
    }
}

async function fillForm(d) {
    const setVal = (id, v) => {
        const el = document.getElementById(id);
        if (!el) return;
        const textVal = v !== null && v !== undefined ? String(v) : '';
        if (el.tagName === 'INPUT' || el.tagName === 'SELECT' || el.tagName === 'TEXTAREA') {
            el.value = textVal;
        } else {
            el.textContent = textVal || '-';
        }
    };

    setVal('p-nim', d.nim || '-');
    setVal('p-jurusan', d.jurusan || '-');
    const ang = d.angkatan ? (parseInt(d.angkatan, 10) < 100 ? 2000 + parseInt(d.angkatan, 10) : d.angkatan) : '-';
    setVal('p-angkatan', ang);
    setVal('p-email', d.email || '-');

    setVal('p-nama', d.nama || '');
    setVal('p-jk', d.jenis_kelamin || '');
    setVal('p-hp', d.no_hp || '');
    setVal('p-ipk', d.ipk !== null && d.ipk !== undefined ? d.ipk : '');
    setVal('p-sks', d.jumlah_sks !== null && d.jumlah_sks !== undefined ? d.jumlah_sks : '');
    setVal('p-transkrip', d.transkrip_link || '');
    setVal('p-cv', d.cv_link || '');
    setVal('p-linkedin', d.linkedin_link || '');
    setVal('p-porto', d.porto_link || '');

    setVal('p-alamat', d.alamat_lengkap || '');
    setVal('p-rt', d.rt || '');
    setVal('p-rw', d.rw || '');
    setVal('p-lat', d.lat || '');
    setVal('p-lng', d.lng || '');

    if (mapReady && d.lat !== null && d.lat !== undefined && d.lat !== '' && d.lng !== null && d.lng !== undefined && d.lng !== '') {
        const latNum = parseFloat(d.lat);
        const lngNum = parseFloat(d.lng);
        if (!Number.isNaN(latNum) && !Number.isNaN(lngNum)) {
            setMarker(latNum, lngNum, (lt, lg) => updateCoordinateInputs(lt, lg));
        }
    }

    if (wilayahApi) {
        await wilayahApi.prefill(d);
    }

    LINK_FIELDS.forEach(({ inputId, btnId }) => syncTestLinkButton(inputId, btnId));

    const params = new URLSearchParams(window.location.search);
    const needsNamaBanner = document.getElementById('profil-needs-nama-banner');
    if (needsNamaBanner) {
        const showBanner = d.needs_nama || params.get('needs_nama') === '1';
        needsNamaBanner.classList.toggle('hidden', !showBanner);
        if (showBanner) document.getElementById('p-nama')?.focus();
    }
}

async function loadProfile() {
    try {
        const res = await fetch('/api/mahasiswa/profil.php', {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
        });

        if (res.status === 401) {
            window.location.replace('/login.html?return_to=/profil.html');
            return;
        }

        const json = await res.json();
        if (!res.ok || !json.ok || !json.data) {
            showFeedback(json.error || 'Gagal memuat data profil.', 'error');
            return;
        }

        if (json.csrf_token) csrfToken = json.csrf_token;
        if (json.syarat_periode_aktif && typeof json.syarat_periode_aktif === 'object') {
            syaratPeriode = {
                syarat_transkrip: json.syarat_periode_aktif.syarat_transkrip !== false,
                syarat_cv: json.syarat_periode_aktif.syarat_cv !== false,
                syarat_linkedin: json.syarat_periode_aktif.syarat_linkedin !== false,
            };
        }
        await fillForm(json.data);
        updateProgressUI(json.kelengkapan);
        if (window.StudentShell) {
            window.StudentShell.setProfile(json.data);
        }
    } catch (_) {
        showFeedback('Koneksi ke server terputus saat memuat profil.', 'error');
    }
}

async function handleSearchLocation() {
    const inputEl = document.getElementById('p-search-lokasi');
    const btnEl = document.getElementById('btn-p-search-lokasi');
    const query = (inputEl?.value || '').trim();
    if (!query) {
        showMapStatus('Ketikkan nama jalan atau daerah terlebih dahulu.', true);
        inputEl?.focus();
        return;
    }

    const origText = btnEl ? btnEl.textContent : 'Cari';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.textContent = 'Mencari...';
    }
    showMapStatus('');

    try {
        await searchLocation(
            query,
            (lat, lng) => {
                updateCoordinateInputs(lat, lng);
                showMapStatus(`Pin dipindahkan ke ${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)}.`);
            },
            (errMsg) => {
                showMapStatus(errMsg || 'Lokasi tidak ditemukan.', true);
            }
        );
    } finally {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.textContent = origText;
        }
    }
}

function syncSavedProfileToLocalDraft(saved) {
    if (!saved) return;
    const keysToSync = [
        'nama', 'jenis_kelamin', 'no_hp', 'ipk', 'jumlah_sks',
        'transkrip_link', 'cv_link', 'porto_link', 'linkedin_link',
        'alamat_lengkap', 'rt', 'rw', 'kelurahan', 'kecamatan',
        'kota_kabupaten', 'provinsi', 'lat', 'lng',
    ];
    const applyPatch = (storage, key) => {
        try {
            const raw = storage.getItem(key);
            if (!raw) return;
            const parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object') return;
            keysToSync.forEach((k) => {
                const v = saved[k];
                if (v !== null && v !== undefined && String(v).trim() !== '') {
                    parsed[k] = String(v).trim();
                }
            });
            storage.setItem(key, JSON.stringify(parsed));
        } catch (_) {}
    };

    const nim = String(saved.nim || '').trim();
    if (nim) applyPatch(localStorage, `magang_draft_${nim}`);
    applyPatch(localStorage, 'magang_draft_mhs');
    applyPatch(sessionStorage, 'magang_draft_form');
}

async function handleSave(e) {
    e.preventDefault();
    showFeedback('');

    const btn = document.getElementById('btn-save-profil');
    const origText = btn ? btn.textContent : 'Simpan Profil & Domisili';
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Menyimpan...';
    }

    const payload = {
        nama: (document.getElementById('p-nama')?.value || '').trim(),
        jenis_kelamin: (document.getElementById('p-jk')?.value || '').trim(),
        no_hp: (document.getElementById('p-hp')?.value || '').trim(),
        ipk: (document.getElementById('p-ipk')?.value || '').trim(),
        jumlah_sks: (document.getElementById('p-sks')?.value || '').trim(),
        transkrip_link: (document.getElementById('p-transkrip')?.value || '').trim(),
        cv_link: (document.getElementById('p-cv')?.value || '').trim(),
        linkedin_link: (document.getElementById('p-linkedin')?.value || '').trim(),
        porto_link: (document.getElementById('p-porto')?.value || '').trim(),
        alamat_lengkap: (document.getElementById('p-alamat')?.value || '').trim(),
        rt: (document.getElementById('p-rt')?.value || '').trim(),
        rw: (document.getElementById('p-rw')?.value || '').trim(),
        provinsi: (document.getElementById('p-provinsi')?.value || '').trim(),
        kota_kabupaten: (document.getElementById('p-kota')?.value || '').trim(),
        kecamatan: (document.getElementById('p-kecamatan')?.value || '').trim(),
        kelurahan: getProfilKelurahanValue(),
        lat: (document.getElementById('p-lat')?.value || '').trim(),
        lng: (document.getElementById('p-lng')?.value || '').trim(),
    };

    try {
        const res = await fetch('/api/mahasiswa/profil_update.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(payload),
        });

        if (res.status === 401) {
            window.location.replace('/login.html?return_to=/profil.html');
            return;
        }

        const json = await res.json();
        if (!res.ok || !json.ok) {
            showFeedback(json.error || 'Gagal menyimpan profil.', 'error');
            return;
        }

        if (json.data) {
            await fillForm(json.data);
            syncSavedProfileToLocalDraft(json.data);
            if (window.StudentShell) window.StudentShell.setProfile(json.data);
        }
        if (json.kelengkapan) {
            updateProgressUI(json.kelengkapan);
        }

        document.getElementById('profil-needs-nama-banner')?.classList.add('hidden');
        showFeedback(json.message || 'Profil berhasil disimpan.', 'success');
    } catch (_) {
        showFeedback('Terjadi gangguan jaringan saat menyimpan profil. Coba lagi.', 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = origText;
        }
    }
}

function bindEvents() {
    const formEl = document.getElementById('form-profil-mahasiswa');
    formEl?.addEventListener('submit', handleSave);
    formEl?.addEventListener('input', refreshLiveProgress);
    formEl?.addEventListener('change', refreshLiveProgress);

    // Filter input nomor HP hanya angka
    const hpEl = document.getElementById('p-hp');
    if (hpEl) {
        hpEl.addEventListener('input', () => {
            hpEl.value = hpEl.value.replace(/[^0-9]/g, '').slice(0, 15);
        });
    }

    // Batasan live IPK: negatif -> 0, lebih dari 4 -> 4.00
    const ipkEl = document.getElementById('p-ipk');
    if (ipkEl) {
        ipkEl.addEventListener('keydown', (e) => {
            if (e.key === 'e' || e.key === 'E' || e.key === '+') {
                e.preventDefault();
            } else if (e.key === '-') {
                e.preventDefault();
                ipkEl.value = '0';
            }
        });
        ipkEl.addEventListener('input', () => {
            const raw = ipkEl.value;
            if (raw === '') return;
            if (raw.includes('-')) {
                ipkEl.value = '0';
                return;
            }
            const val = parseFloat(raw);
            if (Number.isNaN(val)) return;
            if (val < 0) {
                ipkEl.value = '0';
            } else if (val > 4) {
                ipkEl.value = '4.00';
            }
        });
    }

    // Batasan live SKS: tidak boleh negatif (min 0) dan maksimal 150
    const sksEl = document.getElementById('p-sks');
    if (sksEl) {
        sksEl.addEventListener('keydown', (e) => {
            if (e.key === '-' || e.key === 'e' || e.key === 'E' || e.key === '+' || e.key === '.' || e.key === ',') {
                e.preventDefault();
                if (e.key === '-') sksEl.value = '0';
            }
        });
        sksEl.addEventListener('input', () => {
            const raw = sksEl.value;
            if (raw === '') return;
            if (raw.includes('-')) {
                sksEl.value = '0';
                return;
            }
            const val = parseInt(raw.replace(/[^0-9]/g, ''), 10);
            if (Number.isNaN(val) || val < 0) {
                sksEl.value = '0';
            } else if (val > 150) {
                sksEl.value = '150';
            } else if (String(val) !== raw) {
                sksEl.value = String(val);
            }
        });
    }

    // Filter RT & RW hanya angka
    ['p-rt', 'p-rw'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', () => {
                el.value = el.value.replace(/[^0-9]/g, '').slice(0, 5);
            });
        }
    });

    // Pencarian lokasi peta (klik & Enter)
    document.getElementById('btn-p-search-lokasi')?.addEventListener('click', handleSearchLocation);
    document.getElementById('p-search-lokasi')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleSearchLocation();
        }
    });

    LINK_FIELDS.forEach(({ inputId, btnId }) => {
        const el = document.getElementById(inputId);
        if (el) {
            el.addEventListener('input', () => syncTestLinkButton(inputId, btnId));
        }
    });
}

setupProfileMap();
wilayahApi = initWilayahController();
bindEvents();
loadProfile();
