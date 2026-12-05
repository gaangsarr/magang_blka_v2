let csrfToken = null;
let minIpk5Bulan = 3.00;
let minSks5Bulan = 110;
let reservationMinutes = 10;
import { initMap, setMarker, searchLocation, invalidateMapSize } from './map.js';


function escapeHtml(str) {
    if (!str && str !== 0) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}


let currentStep = 1;
const maxSteps = 5;

// Data Form State
const formData = {
    periode_id: null,
    reservasi_id: null,
    upp_id: null,
    program: '',
    nama: '',
    jenis_kelamin: '',
    ipk: '',
    jumlah_sks: '',
    no_hp: '',
    transkrip_link: '',
    cv_link: '',
    porto_link: '',
    linkedin_link: '',
    lat: '',
    lng: '',
    rt: '',
    rw: '',
    kelurahan: '',
    kecamatan: '',
    kota_kabupaten: '',
    provinsi: '',
    alamat_lengkap: '',
    peminatan: [],
    periode_nama: '',
    is_pengajuan: false,
    pengajuan_pic_nama: '',
    pengajuan_pic_kontak: '',
    pengajuan_pic_jabatan: '',
    pengajuan_bukti_link: '',
    pengajuan_catatan: ''
};

// Elements
const wizardHeader = document.getElementById('wizard-header');
const btnPrev = document.getElementById('btn-prev');
const btnNext = document.getElementById('btn-next');
const btnSubmit = document.getElementById('btn-submit');
const errorBox = document.getElementById('error-box');

// Timer & Heartbeat
let reservasiTimerInterval = null;
let heartbeatInterval = null;

function getDraftKey() {
    const nim = (window.statusAuthData?.user?.nim || document.getElementById('nim')?.value || 'mhs').trim();
    return `magang_draft_${nim}`;
}

let syncDraftTimeout = null;

async function syncDraftToServer(dataToSync) {
    if (!csrfToken) return;
    try {
        await fetch('/api/mahasiswa/draft.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({ draft: dataToSync })
        });
    } catch (e) {
        // Silent catch for network fluctuation
    }
}

function debouncedSyncDraft() {
    if (syncDraftTimeout) clearTimeout(syncDraftTimeout);
    syncDraftTimeout = setTimeout(() => {
        syncDraftToServer(formData);
    }, 1200);
}

function handleSessionExpired() {
    if (heartbeatInterval) clearInterval(heartbeatInterval);
    saveFormData();
    const modal = document.getElementById('modalSessionExpired');
    if (modal) {
        modal.classList.remove('hidden');
        const btnRelogin = document.getElementById('btn-relogin');
        if (btnRelogin) {
            btnRelogin.onclick = () => {
                const returnUrl = window.location.pathname + window.location.search;
                window.location.href = '/login.html?return_to=' + encodeURIComponent(returnUrl);
            };
        }
    } else {
        alert('Sesi Anda telah berakhir demi keamanan. Data formulir Anda tersimpan. Silakan login kembali.');
        window.location.href = '/login.html?return_to=' + encodeURIComponent(window.location.pathname + window.location.search);
    }
}

function startHeartbeat() {
    if (heartbeatInterval) clearInterval(heartbeatInterval);
    heartbeatInterval = setInterval(async () => {
        try {
            const res = await fetch('/api/auth/status.php');
            if (res.status === 401) {
                handleSessionExpired();
                return;
            }
            const data = await res.json();
            if (!data.authenticated) {
                handleSessionExpired();
                return;
            }
            if (data.csrf_token) {
                csrfToken = data.csrf_token;
            }
        } catch (e) {
            // Jaringan sesaat fluktuasi
        }
    }, 120000); // Heartbeat 2 menit
}

document.addEventListener('DOMContentLoaded', async () => {
    try {
        // Cek Session & Status
        const statusRes = await fetch('/api/auth/status.php');
        const statusData = await statusRes.json();
        if(statusData.csrf_token) csrfToken = statusData.csrf_token;
        if (!statusRes.ok || !statusData.authenticated) {
            const returnUrl = window.location.pathname + window.location.search;
            window.location.replace('/login.html?return_to=' + encodeURIComponent(returnUrl));
            return;
        }

        if (statusData.role === 'admin') {
            const targetUrl = statusData.redirect_to || (statusData.admin_role === 'admin_perusahaan' ? '/perusahaan/index.html' : '/admin/index.html');
            window.location.replace(targetUrl);
            return;
        }

        window.statusAuthData = statusData;
        window.isEligibleCohort = (statusData.is_eligible_pendaftaran_aktif !== false && statusData.is_eligible_angkatan !== false);

        window.showIneligibleCohortModal = function() {
            const modal = document.getElementById('modalIneligibleAngkatan');
            const textEligible = document.getElementById('textModalEligibleAngkatan');
            const textMhs = document.getElementById('textModalMhsAngkatan');
            if (textEligible) textEligible.innerText = statusData.angkatan_eligible || '-';
            if (textMhs) textMhs.innerText = statusData.mhs_angkatan || '-';

            if (modal) {
                modal.classList.remove('hidden');
            } else {
                alert(`Mohon maaf, pendaftaran magang periode saat ini hanya dibuka untuk mahasiswa Angkatan (${statusData.angkatan_eligible}).\n\nAngkatan Anda (${statusData.mhs_angkatan}) belum / tidak diizinkan mendaftar.`);
            }
        };

        function showPeriodeDitutupState(customMsg) {
            document.body.classList.add('periode-closed');
            const noPeriodBox = document.getElementById('no-periode-box');
            const wizardFlowWrapper = document.getElementById('wizard-flow-wrapper');
            const wizardForm = document.getElementById('wizard-form');
            const wizardHeaderEl = document.getElementById('wizard-header');
            const mobileWizardProgress = document.getElementById('mobileWizardProgress');
            const pageDesc = document.querySelector('.page-header p');

            if (noPeriodBox) {
                noPeriodBox.classList.remove('hidden');
                noPeriodBox.style.setProperty('display', 'block', 'important');
            }
            if (pageDesc) {
                pageDesc.textContent = 'Saat ini belum ada periode pendaftaran aktif yang dibuka.';
            }
            if (wizardFlowWrapper) {
                wizardFlowWrapper.classList.add('hidden');
                wizardFlowWrapper.style.setProperty('display', 'none', 'important');
            }
            if (wizardForm) {
                wizardForm.classList.add('hidden');
                wizardForm.style.setProperty('display', 'none', 'important');
            }
            if (wizardHeaderEl) {
                wizardHeaderEl.classList.add('hidden');
                wizardHeaderEl.style.setProperty('display', 'none', 'important');
            }
            if (mobileWizardProgress) {
                mobileWizardProgress.classList.add('hidden');
                mobileWizardProgress.style.setProperty('display', 'none', 'important');
            }
        }

        if (statusData.sudah_mendaftar) {
            window.location.href = '/status.html';
            return;
        }

        // Tampilkan Banner Pendaftaran Ulang jika ditolak pada periode aktif
        if (statusData.is_ditolak_periode_aktif) {
            const reregNotice = document.getElementById('reregistration-notice-banner');
            const unitDitolakNama = escapeHtml(statusData.unit_ditolak_nama || 'unit pilihan sebelumnya');
            const alasanDitolakText = statusData.alasan_penolakan || 'Formasi Anda belum memenuhi kebutuhan kami';
            const alasanDitolak = `<div style="margin-top: 6px; font-size: 0.825rem; color: #991b1b; background: #fee2e2; padding: 6px 12px; border-radius: 6px;"><strong>Alasan Penolakan:</strong> ${escapeHtml(alasanDitolakText)}</div>`;
            const rawPeriodeName = (statusData.periode_ditolak_nama || (statusData.periode_aktif ? statusData.periode_aktif.nama : '') || '').trim();
            const pDisplay = rawPeriodeName ? (rawPeriodeName.toLowerCase().startsWith('periode') ? rawPeriodeName : `Periode ${rawPeriodeName}`) : '';
            const bannerTitle = pDisplay ? `Pendaftaran Ulang (${escapeHtml(pDisplay)})` : 'Pendaftaran Ulang Periode Aktif';

            if (reregNotice) {
                reregNotice.className = '';
                reregNotice.style.cssText = 'margin-bottom: 20px; padding: 14px 18px; background: #fffbeb; border: 1.5px solid #fde68a; border-radius: 12px; display: flex; align-items: flex-start; gap: 12px; color: #92400e;';
                reregNotice.innerHTML = `
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; margin-top: 2px;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <div style="flex: 1;">
                        <div style="font-weight: 700; font-size: 0.95rem; margin-bottom: 2px;">${bannerTitle}</div>
                        <div style="font-size: 0.85rem; line-height: 1.5; color: #78350f;">
                            Pengajuan magang Anda sebelumnya di <strong>${unitDitolakNama}</strong> belum disetujui. Karena periode pendaftaran masih dibuka, Anda berhak mendaftar kembali dengan memilih <strong>unit pelaksana lain</strong> yang masih memiliki kuota.
                        </div>
                        ${alasanDitolak}
                    </div>
                `;
            }

            const unitStepNotice = document.getElementById('reregistration-unit-banner');
            if (unitStepNotice) {
                unitStepNotice.className = '';
                unitStepNotice.style.cssText = 'margin-bottom: 16px; padding: 12px 16px; background: #fef2f2; border: 1px solid #fecaca; border-radius: 10px; font-size: 0.85rem; color: #991b1b; display: flex; align-items: center; gap: 10px;';
                unitStepNotice.innerHTML = `
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                    <span>Unit <strong>${unitDitolakNama}</strong> telah menolak pengajuan Anda sebelumnya dan dinonaktifkan. Silakan pilih unit lain pada tabel di bawah.</span>
                `;
            }
        }

        // Fill User Profile Data in Profile Dropdown & Header
        if (statusData.user) {
            const user = statusData.user;
            const shortName = user.nama ? user.nama.split(' ')[0] : 'Mahasiswa';
            const initial = user.nama ? user.nama.charAt(0).toUpperCase() : 'M';
            
            const avatarCircle = document.getElementById('profileAvatarCircle');
            const shortNameElem = document.getElementById('profileShortName');
            const cardAvatar = document.getElementById('profileCardAvatar');
            const cardName = document.getElementById('profileCardName');
            const cardNim = document.getElementById('profileCardNim');
            const cardJurusan = document.getElementById('profileCardJurusan');
            const cardAngkatan = document.getElementById('profileCardAngkatan');
            const cardEmail = document.getElementById('profileCardEmail');

            if (avatarCircle) avatarCircle.textContent = initial;
            if (shortNameElem) shortNameElem.textContent = shortName;
            if (cardAvatar) cardAvatar.textContent = initial;
            if (cardName) cardName.textContent = user.nama;
            if (cardNim) cardNim.textContent = user.nim;
            if (cardJurusan) cardJurusan.textContent = user.jurusan;
            if (cardAngkatan) cardAngkatan.textContent = user.angkatan;
            if (cardEmail) cardEmail.textContent = user.email;

            const mobileAvatar = document.getElementById('mobileDrawerAvatar');
            const mobileName = document.getElementById('mobileDrawerUserName');
            const mobileMeta = document.getElementById('mobileDrawerUserMeta');
            if (mobileAvatar) mobileAvatar.textContent = initial;
            if (mobileName) mobileName.textContent = user.nama;
            if (mobileMeta) mobileMeta.textContent = (user.nim || '-') + (user.jurusan ? ' • ' + user.jurusan : '');
        }

        // Ambil Data Profil, Pengaturan Syarat, Periode Aktif, & Peminatan secara Paralel (Anti-Lag Cloudflare Tunnel)
        const [profilRes, setRes, periodeRes, peminatanRes] = await Promise.all([
            fetch('/api/mahasiswa/profil.php').catch(() => null),
            fetch('/api/pengaturan/public.php').catch(() => null),
            fetch('/api/periode/aktif.php').catch(() => null),
            fetch('/api/peminatan/list.php').catch(() => null)
        ]);

        if (profilRes && profilRes.status === 401) {
            const returnUrl = window.location.pathname + window.location.search;
            window.location.replace('/login.html?return_to=' + encodeURIComponent(returnUrl));
            return;
        }

        let savedProfileData = null;

        if (profilRes && profilRes.ok) {
            const profilData = await profilRes.json();
            if (profilData && profilData.data) {
                savedProfileData = profilData.data;
                document.getElementById('nim').value = profilData.data.nim || '';
                document.getElementById('jurusan').value = profilData.data.jurusan || '';
                document.getElementById('angkatan').value = profilData.data.angkatan || '';
                document.getElementById('email').value = profilData.data.email || '';
                if (profilData.data.nama) {
                    formData.nama = profilData.data.nama;
                }
                if (profilData.data.nama && !profilData.data.needs_nama) {
                    document.getElementById('nama').value = profilData.data.nama;
                    document.getElementById('nama').readOnly = true;
                }
            }
        }

        if (setRes && setRes.ok) {
            try {
                const setData = await setRes.json();
                if (setData && setData.data) {
                    if (setData.data.min_ipk_5bulan) minIpk5Bulan = parseFloat(setData.data.min_ipk_5bulan);
                    if (setData.data.min_sks_5bulan) minSks5Bulan = parseInt(setData.data.min_sks_5bulan, 10);
                }
            } catch (e) {
                console.error('Gagal memuat pengaturan syarat:', e);
            }
        }

        if (!periodeRes || !periodeRes.ok) {
            const errData = periodeRes ? await periodeRes.json().catch(() => null) : null;
            showPeriodeDitutupState(errData?.error || 'Saat ini tidak ada periode pendaftaran yang dibuka.');
            return;
        }

        const periodeData = await periodeRes.json();
        if (periodeData.error || !periodeData.periode) {
            showPeriodeDitutupState(periodeData.error);
            return;
        }

        formData.periode_id = periodeData.periode.id;
        formData.periode_nama = periodeData.periode.nama;
        if (periodeData.periode && periodeData.periode.reservation_minutes) {
            reservationMinutes = parseInt(periodeData.periode.reservation_minutes, 10) || 10;
        }
        const lblDurasi = document.getElementById('durasi-reservasi-label');
        if (lblDurasi) {
            lblDurasi.innerText = `${reservationMinutes} menit`;
        }
        setupProgramOptions(periodeData.periode);
        setupDokumenSyarat(periodeData.periode);

        if (peminatanRes && peminatanRes.ok) {
            const peminatanData = await peminatanRes.json();
            if (peminatanData && peminatanData.data) {
                setupPeminatanOptions(peminatanData.data);
            }
        }

        // Live validation IPK
        const ipkInput = document.getElementById('ipk');
        if (ipkInput) {
            ipkInput.addEventListener('input', function() {
                let val = parseFloat(this.value);
                if (val > 4) {
                    this.value = '4.00';
                }
            });
        }

        // Live validation SKS (tidak boleh minus dan maksimal 150)
        const sksInput = document.getElementById('jumlah_sks');
        if (sksInput) {
            sksInput.addEventListener('keydown', function(e) {
                if (e.key === '-' || e.key === 'e' || e.key === 'E' || e.key === '+') {
                    e.preventDefault();
                }
            });
            sksInput.addEventListener('input', function() {
                if (this.value.includes('-')) {
                    this.value = this.value.replace(/-/g, '');
                }
                if (this.value !== '') {
                    let val = parseInt(this.value, 10);
                    if (isNaN(val) || val < 0) {
                        this.value = '0';
                    } else if (val > 150) {
                        this.value = '150';
                    }
                }
            });
        }

        const updateCoordinates = (lat, lng) => {
            const latInput = document.getElementById('lat');
            const lngInput = document.getElementById('lng');
            if (latInput) latInput.value = Number(lat).toFixed(7);
            if (lngInput) lngInput.value = Number(lng).toFixed(7);
            formData.lat = Number(lat);
            formData.lng = Number(lng);
        };

        // Init Map pada step 3 (rekam koordinat saat pin diklik atau didrag)
        initMap('map-domisili', (lat, lng) => {
            updateCoordinates(lat, lng);
        });

        // Event Listener Map Search (Tombol Cari & Tekan Enter di Keyboard)
        const searchLokasiInput = document.getElementById('search-lokasi');
        const btnSearchLokasi = document.getElementById('btn-search-lokasi');

        const doSearchLokasi = async () => {
            const query = (searchLokasiInput?.value || '').trim();
            if (!query) {
                showToast('Ketikkan nama jalan atau daerah terlebih dahulu.', 'warning', 'Pencarian Lokasi');
                return;
            }

            if (btnSearchLokasi) {
                btnSearchLokasi.disabled = true;
                btnSearchLokasi.innerHTML = '<span class="spinner" style="display:inline-block;width:12px;height:12px;vertical-align:middle;margin-right:4px;"></span> Cari';
            }

            try {
                await searchLocation(
                    query, 
                    (lat, lng) => {
                        updateCoordinates(lat, lng);
                        showToast(`Lokasi pin berhasil dipindahkan ke: ${lat.toFixed(5)}, ${lng.toFixed(5)}`, 'success', 'Lokasi Berhasil Ditetapkan');
                    }, 
                    (err) => showToast(err, 'error', 'Pencarian Lokasi')
                );
            } finally {
                if (btnSearchLokasi) {
                    btnSearchLokasi.disabled = false;
                    btnSearchLokasi.innerText = 'Cari';
                }
            }
        };

        if (btnSearchLokasi) {
            btnSearchLokasi.addEventListener('click', doSearchLokasi);
        }

        if (searchLokasiInput) {
            searchLokasiInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    doSearchLokasi();
                }
            });
        }

        let draftParsed = null;
        const draftKey = getDraftKey();
        const savedDraft = localStorage.getItem(draftKey) || sessionStorage.getItem('magang_draft_form');
        if (savedDraft) {
            try {
                draftParsed = JSON.parse(savedDraft);
            } catch (e) {}
        }

        // Sinkronisasi Cloud Draft lintas-perangkat (HP <-> Laptop)
        if (statusData.draft_data && typeof statusData.draft_data === 'object') {
            if (!draftParsed) {
                draftParsed = statusData.draft_data;
            } else if (statusData.active_reservasi && statusData.active_reservasi.reservasi_id) {
                // Jika sedang ada reservasi aktif di server, utamakan data snapshot reservasi dari server
                draftParsed = Object.assign({}, draftParsed, statusData.draft_data);
            } else {
                // Gabungkan, utamakan draft lokal namun lengkapi field kosong dari cloud draft
                draftParsed = Object.assign({}, statusData.draft_data, draftParsed);
            }
            try {
                const combinedJson = JSON.stringify(draftParsed);
                localStorage.setItem(draftKey, combinedJson);
                sessionStorage.setItem('magang_draft_form', combinedJson);
            } catch (e) {}
        }

        const draftHasWilayah = Boolean(
            draftParsed && (draftParsed.provinsi || draftParsed.kota_kabupaten || draftParsed.kecamatan || draftParsed.kelurahan)
        );
        const profileHasWilayah = Boolean(
            savedProfileData && (savedProfileData.provinsi || savedProfileData.kota_kabupaten || savedProfileData.kecamatan || savedProfileData.kelurahan)
        );
        const wilayahPrefill = draftHasWilayah ? draftParsed : (profileHasWilayah ? savedProfileData : null);
        const wilayahAutoFilledFromProfile = !draftHasWilayah && profileHasWilayah;

        await initWilayahDropdowns(wilayahPrefill);

        // Real-time numeric-only sanitizer untuk No HP, RT, dan RW
        ['no_hp', 'rt', 'rw'].forEach(id => {
            const inputEl = document.getElementById(id);
            if (inputEl) {
                inputEl.addEventListener('input', (e) => {
                    e.target.value = e.target.value.replace(/\D/g, '');
                });
            }
        });

        // Navigasi Event Listener
        btnNext.addEventListener('click', handleNext);
        btnPrev.addEventListener('click', handlePrev);
        btnSubmit.addEventListener('click', handleSubmit);

        // Auto-save realtime ke localStorage saat ada perubahan data di formulir
        const wizardFormEl = document.getElementById('wizard-form');
        if (wizardFormEl) {
            wizardFormEl.addEventListener('input', () => saveFormData());
            wizardFormEl.addEventListener('change', () => saveFormData());
        }

        // Restore seluruh data formulir dari draft lokal / cloud mahasiswa
        if (draftParsed) {
            try {
                Object.assign(formData, draftParsed);
                if (formData.program) {
                    const radio = document.querySelector(`input[name="program"][value="${formData.program}"]`);
                    if (radio) {
                        radio.checked = true;
                        radio.dispatchEvent(new Event('change'));
                    }
                }
                if (formData.nama && document.getElementById('nama') && !document.getElementById('nama').readOnly) {
                    document.getElementById('nama').value = formData.nama;
                } else if (!formData.nama && document.getElementById('nama')?.value) {
                    formData.nama = document.getElementById('nama').value;
                }
                if (formData.jenis_kelamin && document.getElementById('jenis_kelamin')) document.getElementById('jenis_kelamin').value = formData.jenis_kelamin;
                if (formData.ipk && document.getElementById('ipk')) document.getElementById('ipk').value = formData.ipk;
                if (formData.jumlah_sks && document.getElementById('jumlah_sks')) document.getElementById('jumlah_sks').value = formData.jumlah_sks;
                if (formData.no_hp && document.getElementById('no_hp')) document.getElementById('no_hp').value = formData.no_hp;
                if (formData.transkrip_link && document.getElementById('transkrip_link')) document.getElementById('transkrip_link').value = formData.transkrip_link;
                if (formData.cv_link && document.getElementById('cv_link')) document.getElementById('cv_link').value = formData.cv_link;
                if (formData.porto_link && document.getElementById('porto_link')) document.getElementById('porto_link').value = formData.porto_link;
                if (formData.linkedin_link && document.getElementById('linkedin_link')) document.getElementById('linkedin_link').value = formData.linkedin_link;
                if (formData.lat && document.getElementById('lat')) document.getElementById('lat').value = formData.lat;
                if (formData.lng && document.getElementById('lng')) document.getElementById('lng').value = formData.lng;
                if (formData.rt && document.getElementById('rt')) document.getElementById('rt').value = formData.rt;
                if (formData.rw && document.getElementById('rw')) document.getElementById('rw').value = formData.rw;
                if (formData.alamat_lengkap && document.getElementById('alamat_lengkap')) document.getElementById('alamat_lengkap').value = formData.alamat_lengkap;
                if (formData.peminatan && Array.isArray(formData.peminatan)) {
                    formData.peminatan.forEach(val => {
                        const cb = document.querySelector(`input[name="peminatan"][value="${val}"]`);
                        if (cb) {
                            cb.checked = true;
                            cb.dispatchEvent(new Event('change'));
                        }
                    });
                }
            } catch (e) {
                console.warn('[daftar.js] Gagal restore isian draft:', e);
            }
        }

        // Auto-fill field Step 2 dari Profil Tersimpan hanya untuk field yang masih kosong
        // Precedence: draft aktif > profil tersimpan > kosong
        if (savedProfileData) {
            let autoFilledCount = 0;
            const profileFieldKeys = [
                'jenis_kelamin',
                'no_hp',
                'ipk',
                'jumlah_sks',
                'transkrip_link',
                'cv_link',
                'porto_link',
                'linkedin_link'
            ];
            profileFieldKeys.forEach((key) => {
                const profileVal = savedProfileData[key];
                if (profileVal === null || profileVal === undefined || String(profileVal).trim() === '') {
                    return;
                }
                const inputEl = document.getElementById(key);
                const currentFormVal = formData[key] !== null && formData[key] !== undefined ? String(formData[key]).trim() : '';
                const currentDomVal = inputEl ? String(inputEl.value || '').trim() : '';
                if (!currentFormVal && !currentDomVal) {
                    const strVal = String(profileVal).trim();
                    formData[key] = strVal;
                    if (inputEl) {
                        inputEl.value = strVal;
                    }
                    autoFilledCount++;
                }
            });

            const autoFillNote = document.getElementById('daftar-autofill-note');
            if (autoFillNote && autoFilledCount > 0) {
                autoFillNote.classList.remove('hidden');
            }

            // Auto-fill Step 3 (Domisili) dari Profil Tersimpan hanya untuk field yang masih kosong
            let domisiliAutoFilledCount = 0;
            const domisiliFieldKeys = ['alamat_lengkap', 'rt', 'rw', 'lat', 'lng'];
            domisiliFieldKeys.forEach((key) => {
                const profileVal = savedProfileData[key];
                if (profileVal === null || profileVal === undefined || String(profileVal).trim() === '') {
                    return;
                }
                const inputEl = document.getElementById(key);
                const currentFormVal = formData[key] !== null && formData[key] !== undefined ? String(formData[key]).trim() : '';
                const currentDomVal = inputEl ? String(inputEl.value || '').trim() : '';
                if (!currentFormVal && !currentDomVal) {
                    const strVal = String(profileVal).trim();
                    formData[key] = strVal;
                    if (inputEl) {
                        inputEl.value = strVal;
                    }
                    domisiliAutoFilledCount++;
                }
            });

            if (wilayahAutoFilledFromProfile) {
                ['provinsi', 'kota_kabupaten', 'kecamatan', 'kelurahan'].forEach((wKey) => {
                    const selEl = document.getElementById(wKey);
                    const val = (selEl && selEl.value) ? selEl.value : (savedProfileData[wKey] || '');
                    if (val) {
                        formData[wKey] = val;
                        domisiliAutoFilledCount++;
                    }
                });
            }

            const domisiliAutoFillNote = document.getElementById('daftar-domisili-autofill-note');
            if (domisiliAutoFillNote && domisiliAutoFilledCount > 0) {
                domisiliAutoFillNote.classList.remove('hidden');
            }
        }

        // Tempatkan pin peta Leaflet jika koordinat sudah terisi (dari draft maupun profil tersimpan)
        const restoredLat = parseFloat(document.getElementById('lat')?.value || formData.lat || '');
        const restoredLng = parseFloat(document.getElementById('lng')?.value || formData.lng || '');
        if (!Number.isNaN(restoredLat) && !Number.isNaN(restoredLng)) {
            setMarker(restoredLat, restoredLng, (lt, lg) => updateCoordinates(lt, lg));
        }

        // Jalankan Heartbeat session keep-alive (setiap 2 menit)
        startHeartbeat();

        // Cek jika ada reservasi aktif yang belum kadaluarsa (mis. saat refresh halaman atau login di device lain)
        if (statusData.active_reservasi && statusData.active_reservasi.reservasi_id) {
            const activeRes = statusData.active_reservasi;
            const expireMs = activeRes.expired_at_ms || new Date(activeRes.expired_at_iso || activeRes.expired_at).getTime();
            if (expireMs > Date.now()) {
                formData.upp_id = activeRes.upp_id;
                formData.reservasi_id = activeRes.reservasi_id;
                formData.nama_unit_dipilih = activeRes.nama_unit;
                formData.is_pengajuan = Boolean(activeRes.is_pengajuan);
                if (!formData.nama) {
                    formData.nama = document.getElementById('nama')?.value || statusData.user?.nama || '';
                }

                startTimer(expireMs);
                currentStep = 5;
                updateUI();
                return;
            }
        }

        updateUI();

    } catch (err) {
        console.error(err);
        showError('Gagal memuat data awal. Periksa koneksi internet.');
    }
});

function setupProgramOptions(periode) {
    const banner = document.getElementById('ineligible-program-banner');
    const tableBody = document.getElementById('program-options-table-body');
    if (!tableBody) return;
    
    tableBody.innerHTML = '';
    
    // 1. Render Banner if Ineligible
    if (!window.isEligibleCohort && window.statusAuthData) {
        if (banner) {
            banner.classList.remove('hidden');
            banner.innerHTML = `
                <div style="background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px; padding: 16px 20px; margin-bottom: 24px; display: flex; align-items: flex-start; gap: 14px;">
                    <div style="flex-shrink: 0; color: #d97706; margin-top: 2px;">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    </div>
                    <div style="flex: 1;">
                        <div style="font-weight: 700; font-size: 0.95rem; color: #92400e; margin-bottom: 4px;">
                            Pendaftaran Periode Ini Dibatasi (Khusus Angkatan ${escapeHtml(window.statusAuthData.angkatan_eligible || '-')})
                        </div>
                        <p style="margin: 0; font-size: 0.85rem; line-height: 1.5; color: #78350f;">
                            Pendaftaran periode <strong>${escapeHtml(periode.nama)}</strong> dibuka khusus untuk mahasiswa <strong>Angkatan ${escapeHtml(window.statusAuthData.angkatan_eligible || '-')}</strong>. Angkatan Anda saat ini (<strong>${window.statusAuthData.mhs_angkatan || '-'}</strong>) tidak dapat mendaftar pada gelombang ini.
                        </p>
                        <div style="margin-top: 10px;">
                            <a href="/status.html" style="display: inline-flex; align-items: center; gap: 6px; font-size: 0.825rem; font-weight: 700; color: #0b3d6b; text-decoration: underline;">
                                <span>Lihat Riwayat & Pengumuman Saya</span>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                            </a>
                        </div>
                    </div>
                </div>
            `;
        }
    } else {
        if (banner) {
            banner.classList.add('hidden');
            banner.innerHTML = '';
        }
    }

    // 2. Prepare Programs List
    const programs = [];
    if (periode.program_1_bulan) {
        programs.push({
            id: '1_bulan',
            title: 'Magang 1 Bulan'
        });
    }
    if (periode.program_3_bulan) {
        programs.push({
            id: '3_bulan',
            title: 'Magang 3 Bulan'
        });
    }
    if (periode.program_4_bulan) {
        programs.push({
            id: '4_bulan',
            title: 'Magang 4 Bulan'
        });
    }
    if (periode.program_5_bulan) {
        programs.push({
            id: '5_bulan',
            title: 'Magang 5 Bulan (KRS)'
        });
    }

    if (programs.length === 0) {
        tableBody.innerHTML = `
            <tr class="table-state-row">
                <td colspan="5" class="table-state-cell" style="padding: 24px; text-align: center; color: #94a3b8;">
                    <div class="table-loading-container">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                        <span>Tidak ada program magang yang tersedia pada periode ini.</span>
                    </div>
                </td>
            </tr>
        `;
        return;
    }

    const angkatanBadge = window.statusAuthData && window.statusAuthData.angkatan_eligible
        ? `<span style="display: inline-block; font-weight: 700; font-size: 0.775rem; color: #0369a1; background: #e0f2fe; border: 1px solid #bae6fd; padding: 3px 8px; border-radius: 6px;">Angkatan ${escapeHtml(window.statusAuthData.angkatan_eligible)}</span>`
        : `<span style="display: inline-block; font-weight: 600; font-size: 0.775rem; color: #047857; background: #e6f4ea; padding: 3px 8px; border-radius: 6px;">Semua Angkatan</span>`;

    const statusBadge = window.isEligibleCohort
        ? `<span style="display: inline-flex; align-items: center; gap: 4px; font-weight: 700; font-size: 0.75rem; color: #047857; background: #ecfdf5; border: 1px solid #a7f3d0; padding: 4px 10px; border-radius: 20px;"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Memenuhi Syarat</span>`
        : `<span style="display: inline-flex; align-items: center; gap: 4px; font-weight: 700; font-size: 0.75rem; color: #991b1b; background: #fef2f2; border: 1px solid #fecaca; padding: 4px 10px; border-radius: 20px;"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg> Tidak Memenuhi Syarat</span>`;

    programs.forEach(prog => {
        const tr = document.createElement('tr');
        tr.className = window.isEligibleCohort ? 'selectable' : '';
        tr.style.cursor = window.isEligibleCohort ? 'pointer' : 'default';

        tr.innerHTML = `
            <td class="col-program-radio" style="text-align: center; vertical-align: middle;">
                <input type="radio" name="program" value="${prog.id}" class="custom-radio program-radio-btn" ${!window.isEligibleCohort ? 'disabled' : ''} style="width: 18px; height: 18px; cursor: ${window.isEligibleCohort ? 'pointer' : 'not-allowed'}; accent-color: #0b3d6b;">
            </td>
            <td class="col-program-periode">
                <div style="font-weight: 700; color: #0f172a; font-size: 0.9rem;">${escapeHtml(periode.nama)}</div>
            </td>
            <td class="col-program-title">
                <div style="font-weight: 700; color: #0b3d6b; font-size: 0.925rem;">${prog.title}</div>
            </td>
            <td class="col-program-angkatan">
                ${angkatanBadge}
            </td>
            <td class="col-program-status" style="text-align: center;">
                ${statusBadge}
            </td>
        `;


        const radio = tr.querySelector('input[name="program"]');

        tr.addEventListener('click', (e) => {
            if (e.target.tagName.toLowerCase() === 'input') return;
            if (!window.isEligibleCohort) {
                if (typeof window.showIneligibleCohortModal === 'function') window.showIneligibleCohortModal();
                return;
            }
            radio.checked = true;
            radio.dispatchEvent(new Event('change'));
        });

        radio.addEventListener('click', (e) => {
            if (!window.isEligibleCohort) {
                e.preventDefault();
                radio.checked = false;
                if (typeof window.showIneligibleCohortModal === 'function') window.showIneligibleCohortModal();
                return false;
            }
        });

        radio.addEventListener('change', () => {
            if (!window.isEligibleCohort) {
                radio.checked = false;
                if (typeof window.showIneligibleCohortModal === 'function') window.showIneligibleCohortModal();
                return;
            }
            tableBody.querySelectorAll('tr').forEach(r => r.classList.remove('selected'));
            tr.classList.add('selected');
        });

        tableBody.appendChild(tr);
    });
}



function setupPeminatanOptions(peminatanList) {
    const container = document.getElementById('peminatan-options');
    container.innerHTML = '';
    peminatanList.forEach(p => {
        container.innerHTML += `
            <label class="checkbox-item" style="padding: 12px 16px; border: 1px solid #E5E7EB; border-radius: 10px; transition: border-color 0.2s; user-select: none;">
                <input type="checkbox" name="peminatan" value="${p.id}" class="custom-cb"> 
                <span>${p.nama}</span>
            </label>`;
    });

    // Instant validation max 3 peminatan
    const checkboxes = container.querySelectorAll('input[name="peminatan"]');
    checkboxes.forEach(cb => {
        cb.addEventListener('change', () => {
            // Update border style for parent label
            cb.parentElement.style.borderColor = cb.checked ? 'var(--clr-biru-grid)' : '#E5E7EB';
            cb.parentElement.style.backgroundColor = cb.checked ? 'rgba(11, 61, 107, 0.03)' : 'transparent';
            
            const checkedCount = container.querySelectorAll('input[name="peminatan"]:checked').length;
            checkboxes.forEach(otherCb => {
                if (!otherCb.checked) {
                    otherCb.disabled = checkedCount >= 3;
                    otherCb.parentElement.style.opacity = (checkedCount >= 3) ? '0.5' : '1';
                    otherCb.parentElement.style.cursor = (checkedCount >= 3) ? 'not-allowed' : 'pointer';
                }
            });
        });
    });
}

// Pure SVG Icons (No Emoticons)
const ICONS = {
    error: `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#DC2626" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>`,
    warning: `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#D97706" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>`,
    success: `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>`,
    info: `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>`,
    close: `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>`
};

let activeToastTimeout = null;

function showToast(msg, type = 'error', title = null) {
    const container = document.getElementById('toast-container');
    if (!container) return;

    // Clear previous toasts
    container.innerHTML = '';
    if (activeToastTimeout) clearTimeout(activeToastTimeout);

    const defaultTitles = {
        error: 'Peringatan Formulir',
        warning: 'Perhatian',
        success: 'Berhasil',
        info: 'Informasi'
    };

    const toast = document.createElement('div');
    toast.className = `toast-item toast-${type}`;
    toast.setAttribute('role', 'alert');

    toast.innerHTML = `
        <div class="toast-icon">
            ${ICONS[type] || ICONS.info}
        </div>
        <div class="toast-body">
            <div class="toast-title">${title || defaultTitles[type]}</div>
            <div class="toast-message">${msg}</div>
        </div>
        <button type="button" class="toast-close" aria-label="Tutup Peringatan">
            ${ICONS.close}
        </button>
        <div class="toast-progress"></div>
    `;

    const closeBtn = toast.querySelector('.toast-close');
    const dismiss = () => {
        toast.classList.add('toast-hiding');
        setTimeout(() => {
            if (toast.parentNode === container) {
                container.removeChild(toast);
            }
        }, 300);
    };

    closeBtn.addEventListener('click', dismiss);
    container.appendChild(toast);

    // Auto dismiss after 5 seconds
    activeToastTimeout = setTimeout(dismiss, 5000);
}

function scrollToElement(el) {
    if (!el) return;
    const yOffset = -120; // Safe clearance below sticky navbar
    const y = el.getBoundingClientRect().top + window.pageYOffset + yOffset;
    window.scrollTo({ top: Math.max(0, y), behavior: 'smooth' });
}

function highlightInvalidField(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('input-invalid');
    scrollToElement(el);
    if (typeof el.focus === 'function') {
        el.focus({ preventScroll: true });
    }

    const clearHandler = () => {
        el.classList.remove('input-invalid');
        el.removeEventListener('input', clearHandler);
        el.removeEventListener('change', clearHandler);
    };
    el.addEventListener('input', clearHandler);
    el.addEventListener('change', clearHandler);
}

function showError(msg, targetId = null, title = null) {
    if (!msg) {
        errorBox.classList.add('hidden');
        errorBox.innerHTML = '';
        return;
    }

    // In-Card Alert Box with Clean SVG
    errorBox.className = 'alert alert-error';
    errorBox.innerHTML = `
        <div class="alert-icon">${ICONS.error}</div>
        <div class="alert-body">
            <div class="alert-title">${title || 'Periksa Kembali Formulir'}</div>
            <div style="font-size: 0.9rem;">${msg}</div>
        </div>
    `;
    errorBox.classList.remove('hidden');

    // Floating Toast Notification
    showToast(msg, 'error', title || 'Peringatan Formulir');

    // Smart Scroll & Highlight
    if (targetId) {
        highlightInvalidField(targetId);
    } else {
        scrollToElement(errorBox);
    }
}

function disableNav() {
    btnNext.disabled = true;
    btnPrev.disabled = true;
    btnSubmit.disabled = true;
}

// ----------------------------------------------------
// Navigation Logic
// ----------------------------------------------------

async function handleNext() {
    showError(null);

    // Validasi Form saat ini
    if (!validateStep(currentStep)) {
        return;
    }

    if (currentStep === 3) {
        // Dari Step 3 ke Step 4, simpan data dan re-sync periode aktif lalu load Unit
        saveFormData();

        // Auto re-sync status periode aktif terkini untuk mencegah periode-expired bug saat stay lama di peta domisili
        try {
            const pRes = await fetch('/api/periode/aktif.php');
            if (pRes.status === 401) {
                handleSessionExpired();
                return;
            }
            const pData = await pRes.json();
            if (!pRes.ok || pData.error || !pData.periode || (pData.periode.status && pData.periode.status !== 'dibuka')) {
                showError(pData?.error || 'Periode magang telah ditutup atau tidak lagi aktif. Pendaftaran tidak dapat dilanjutkan.', null, 'Periode Ditutup');
                return;
            }
            // Sinkronkan periode_id & nama terbaru
            formData.periode_id = pData.periode.id;
            formData.periode_nama = pData.periode.nama;
        } catch (syncErr) {
            console.warn('[daftar.js] Gagal re-sync periode aktif:', syncErr);
        }

        const searchInput = document.getElementById('search-unit-input');
        if (searchInput) searchInput.value = '';
        unitSearchQuery = '';
        const ok = await loadUnits(1, '');
        if (!ok) return;
    }

    if (currentStep === 4) {
        // Tidak bisa lanjut dengan tombol Next biasa jika dari Step 4, 
        // harus lewat tombol 'Pilih' di tabel unit.
        showError('Pilih salah satu unit pelaksana dari tabel untuk melanjutkan.', null, 'Pilih Unit Pelaksana');
        return;
    }

    saveFormData(true);
    currentStep++;
    updateUI();
}

function handlePrev() {
    showError(null);
    if (currentStep === 5 && formData.reservasi_id) {
        showModal('Batalkan Pilihan', 'Jika Anda kembali, pilihan unit Anda akan dibatalkan dan kuota akan dilepas. Yakin ingin kembali?', async () => {
            try {
                const cancelRes = await fetch('/api/mahasiswa/batal_reservasi.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({ reservasi_id: formData.reservasi_id })
                });
                const cancelData = await cancelRes.json();
                if (!cancelRes.ok && !cancelData.already_done) {
                    console.warn('[daftar.js] Gagal batalkan reservasi:', cancelData.error);
                }
            } catch (err) {
                console.warn('[daftar.js] Network error saat batalkan reservasi:', err);
            } finally {
                if (reservasiTimerInterval) clearInterval(reservasiTimerInterval);
                const timerEl = document.getElementById('reservasi-timer');
                if (timerEl) timerEl.innerText = '--:--';
                formData.reservasi_id = null;
                formData.upp_id = null;
                formData.nama_unit_dipilih = null;
                formData.is_pengajuan = false;
                try { sessionStorage.removeItem('magang_draft_form'); } catch(e){}

                currentStep--;
                updateUI();
                await loadUnits();
            }
        });
        return;
    }

    if (currentStep > 1) {
        currentStep--;
        updateUI();
    }
}

function validateStep(step) {
    if (step === 1) {
        if (!window.isEligibleCohort) {
            if (typeof window.showIneligibleCohortModal === 'function') window.showIneligibleCohortModal();
            return false;
        }
        const prog = document.querySelector('input[name="program"]:checked');
        if (!prog) {
            showError('Silakan pilih salah satu program magang yang tersedia pada tabel.', 'program-options-table-body', 'Program Belum Dipilih');
            return false;
        }

    } else if (step === 2) {

        const fields = [
            { id: 'nama', label: 'Nama Lengkap' },
            { id: 'jenis_kelamin', label: 'Jenis Kelamin' },
            { id: 'no_hp', label: 'Nomor Handphone / WhatsApp' },
            { id: 'ipk', label: 'IPK Terakhir' },
            { id: 'jumlah_sks', label: 'Jumlah SKS' }
        ];

        for (let f of fields) {
            const el = document.getElementById(f.id);
            if (!el || !el.value.trim()) {
                showError(`Mohon lengkapi field ${f.label} pada Data Diri.`, f.id, `${f.label} Wajib Diisi`);
                return false;
            }
        }

        // Validasi Format No. HP / WhatsApp (Hanya angka, 10–14 digit, diawali 08 atau 628)
        const noHpVal = (document.getElementById('no_hp')?.value || '').trim();
        if (!/^[0-9]+$/.test(noHpVal)) {
            showError('Nomor Handphone / WhatsApp hanya boleh berisi angka (tanpa huruf atau simbol).', 'no_hp', 'Format Nomor HP Tidak Valid');
            return false;
        }
        if (noHpVal.length < 10 || noHpVal.length > 14) {
            showError('Nomor Handphone / WhatsApp harus terdiri dari 10 hingga 14 digit angka.', 'no_hp', 'Panjang Nomor HP Tidak Sesuai');
            return false;
        }
        if (!noHpVal.startsWith('08') && !noHpVal.startsWith('628')) {
            showError('Nomor Handphone / WhatsApp harus diawali dengan 08 (contoh: 081234567890).', 'no_hp', 'Awalan Nomor HP Tidak Sesuai');
            return false;
        }

        // Validasi Umum SKS (tidak boleh minus dan maksimal 150 SKS)
        const sksRaw = (document.getElementById('jumlah_sks')?.value || '').trim();
        const sksNum = parseInt(sksRaw, 10);
        if (isNaN(sksNum) || sksNum < 0) {
            showError('Jumlah SKS yang sudah ditempuh tidak boleh bernilai negatif (minimal 0 SKS).', 'jumlah_sks', 'Jumlah SKS Tidak Valid');
            return false;
        }
        if (sksNum > 150) {
            showError('Jumlah SKS yang sudah ditempuh tidak boleh lebih dari 150 SKS.', 'jumlah_sks', 'Batas Maksimal SKS');
            return false;
        }

        // Syarat Program 5 Bulan
        const selectedProg = document.querySelector('input[name="program"]:checked')?.value || formData.program;
        if (selectedProg === '5_bulan') {
            const ipkVal = parseFloat(document.getElementById('ipk').value);
            const sksVal = parseInt(document.getElementById('jumlah_sks').value, 10);
            if (isNaN(ipkVal) || ipkVal < minIpk5Bulan) {
                showError(`Program Magang 5 Bulan (KRS) mensyaratkan IPK minimal ${minIpk5Bulan.toFixed(2)}.`, 'ipk', 'Syarat IPK Belum Terpenuhi');
                return false;
            }
            if (isNaN(sksVal) || sksVal < minSks5Bulan) {
                showError(`Program Magang 5 Bulan (KRS) mensyaratkan minimal ${minSks5Bulan} SKS yang sudah ditempuh.`, 'jumlah_sks', 'Syarat SKS Belum Terpenuhi');
                return false;
            }
        }
        
        const checkedPem = document.querySelectorAll('input[name="peminatan"]:checked');
        if (checkedPem.length > 3) {
            showError('Maksimal memilih 3 bidang peminatan magang.', 'peminatan-options', 'Batas Peminatan');
            return false;
        }

        // Validasi Dokumen Persyaratan Berupa Tautan Web Publik
        const isValidUrl = (url) => {
            try {
                const u = new URL(url);
                return u.protocol === 'http:' || u.protocol === 'https:';
            } catch (e) {
                return false;
            }
        };

        const transkripVal = (document.getElementById('transkrip_link')?.value || '').trim();
        const cvVal = (document.getElementById('cv_link')?.value || '').trim();
        const portoVal = (document.getElementById('porto_link')?.value || '').trim();

        formData.transkrip_link = transkripVal;
        formData.cv_link = cvVal;
        formData.porto_link = portoVal;

        if (window.syaratTranskrip) {
            if (!transkripVal) {
                showError('Tautan Transkrip Nilai Akademik (Google Drive / OneDrive / Publik) wajib diisi.', 'transkrip_link', 'Transkrip Wajib Diisi');
                return false;
            }
            if (!isValidUrl(transkripVal)) {
                showError('Format tautan Transkrip Nilai tidak valid. Pastikan diawali dengan https:// atau http://', 'transkrip_link', 'Tautan Tidak Valid');
                return false;
            }
        }
        window.transkripUploadedPath = transkripVal;

        if (window.syaratCv) {
            if (!cvVal) {
                showError('Tautan Curriculum Vitae (CV) wajib diisi.', 'cv_link', 'CV Wajib Diisi');
                return false;
            }
            if (!isValidUrl(cvVal)) {
                showError('Format tautan CV tidak valid. Pastikan diawali dengan https:// atau http://', 'cv_link', 'Tautan Tidak Valid');
                return false;
            }
        }
        window.cvUploadedPath = cvVal;

        if (window.syaratPorto) {
            if (!portoVal) {
                showError('Tautan Portofolio wajib diisi.', 'porto_link', 'Portofolio Wajib Diisi');
                return false;
            }
            if (!isValidUrl(portoVal)) {
                showError('Format tautan Portofolio tidak valid. Pastikan diawali dengan https:// atau http://', 'porto_link', 'Tautan Tidak Valid');
                return false;
            }
        }
        window.portoUploadedPath = portoVal;

        let linkedinVal = (document.getElementById('linkedin_link')?.value || '').trim();
        if (linkedinVal && !linkedinVal.startsWith('http://') && !linkedinVal.startsWith('https://')) {
            linkedinVal = 'https://' + linkedinVal.replace(/^\/+/, '');
            const linkedinInput = document.getElementById('linkedin_link');
            if (linkedinInput) linkedinInput.value = linkedinVal;
        }
        formData.linkedin_link = linkedinVal;

        if (window.syaratLinkedin !== false) {
            if (!linkedinVal) {
                showError('Tautan profil LinkedIn wajib diisi.', 'linkedin_link', 'LinkedIn Wajib Diisi');
                return false;
            }
            if (!isValidUrl(linkedinVal) || !/^https?:\/\/(?:[a-zA-Z0-9-]+\.)?(?:linkedin\.com|linked\.in|lnkd\.in)\/.+/i.test(linkedinVal)) {
                showError('Format tautan profil LinkedIn tidak valid. Pastikan mengarah ke akun LinkedIn Anda (contoh: https://linkedin.com/in/username atau https://linked.in/username).', 'linkedin_link', 'Tautan Tidak Valid');
                return false;
            }
        }
    } else if (step === 3) {
        if (!document.getElementById('lat').value.trim() || !document.getElementById('lng').value.trim()) {
            showError('Silakan tentukan titik koordinat tempat tinggal Anda pada peta domisili.', 'map-domisili', 'Titik Lokasi Wajib Ditandai');
            return false;
        }

        if (!document.getElementById('alamat_lengkap').value.trim()) {
            showError('Mohon lengkapi alamat lengkap tempat tinggal Anda.', 'alamat_lengkap', 'Alamat Wajib Diisi');
            return false;
        }

        const rtVal = (document.getElementById('rt')?.value || '').trim();
        if (!rtVal) {
            showError('Mohon isi nomor RT tempat tinggal Anda.', 'rt', 'RT Wajib Diisi');
            return false;
        }
        if (!/^[0-9]+$/.test(rtVal)) {
            showError('Nomor RT hanya boleh berisi angka (contoh: 01 atau 005).', 'rt', 'Format RT Tidak Valid');
            return false;
        }

        const rwVal = (document.getElementById('rw')?.value || '').trim();
        if (!rwVal) {
            showError('Mohon isi nomor RW tempat tinggal Anda.', 'rw', 'RW Wajib Diisi');
            return false;
        }
        if (!/^[0-9]+$/.test(rwVal)) {
            showError('Nomor RW hanya boleh berisi angka (contoh: 01 atau 005).', 'rw', 'Format RW Tidak Valid');
            return false;
        }

        const wilayahFields = [
            { id: 'provinsi', label: 'Provinsi' },
            { id: 'kota_kabupaten', label: 'Kota/Kabupaten' },
            { id: 'kecamatan', label: 'Kecamatan' },
            { id: 'kelurahan', label: 'Kelurahan' }
        ];

        for (let w of wilayahFields) {
            const val = document.getElementById(w.id)?.value.trim();
            if (!val) {
                showError(`Mohon pilih ${w.label} domisili Anda.`, w.id, `${w.label} Belum Dipilih`);
                return false;
            }
        }
    }
    return true;
}

function saveFormData(immediateSync = false) {
    const progRadio = document.querySelector('input[name="program"]:checked');
    if (progRadio) formData.program = progRadio.value;
    if (document.getElementById('nama')) formData.nama = document.getElementById('nama').value;
    if (document.getElementById('jenis_kelamin')) formData.jenis_kelamin = document.getElementById('jenis_kelamin').value;
    if (document.getElementById('ipk')) formData.ipk = document.getElementById('ipk').value;
    if (document.getElementById('jumlah_sks')) formData.jumlah_sks = document.getElementById('jumlah_sks').value;
    if (document.getElementById('no_hp')) formData.no_hp = document.getElementById('no_hp').value;

    formData.transkrip_link = (document.getElementById('transkrip_link')?.value || '').trim();
    formData.cv_link = (document.getElementById('cv_link')?.value || '').trim();
    formData.porto_link = (document.getElementById('porto_link')?.value || '').trim();
    formData.linkedin_link = (document.getElementById('linkedin_link')?.value || '').trim();
    
    if (document.getElementById('lat')) formData.lat = document.getElementById('lat').value;
    if (document.getElementById('lng')) formData.lng = document.getElementById('lng').value;
    if (document.getElementById('rt')) formData.rt = document.getElementById('rt').value;
    if (document.getElementById('rw')) formData.rw = document.getElementById('rw').value;
    if (document.getElementById('kelurahan')) formData.kelurahan = document.getElementById('kelurahan').value;
    if (document.getElementById('kecamatan')) formData.kecamatan = document.getElementById('kecamatan').value;
    if (document.getElementById('kota_kabupaten')) formData.kota_kabupaten = document.getElementById('kota_kabupaten').value;
    if (document.getElementById('provinsi')) formData.provinsi = document.getElementById('provinsi').value;
    if (document.getElementById('alamat_lengkap')) formData.alamat_lengkap = document.getElementById('alamat_lengkap').value;
    
    formData.peminatan = Array.from(document.querySelectorAll('input[name="peminatan"]:checked')).map(el => el.value);
    
    try {
        const jsonStr = JSON.stringify(formData);
        localStorage.setItem(getDraftKey(), jsonStr);
        sessionStorage.setItem('magang_draft_form', jsonStr);
    } catch (e) {}

    if (immediateSync) {
        if (syncDraftTimeout) clearTimeout(syncDraftTimeout);
        syncDraftToServer(formData);
    } else {
        debouncedSyncDraft();
    }
}

function scrollToFormTop() {
    const target = document.getElementById('wizard-header') || document.querySelector('.form-container') || document.querySelector('.page-header');
    if (target) {
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
}

function updateUI(shouldScroll = true) {
    if (typeof window.syncMobileWizardProgress === 'function') {
        window.syncMobileWizardProgress(currentStep);
    }

    // Labels
    document.querySelectorAll('.step-indicator').forEach(el => {
        const s = parseInt(el.dataset.step);
        el.classList.remove('active', 'completed');
        if (s === currentStep) el.classList.add('active');
        else if (s < currentStep) el.classList.add('completed');
    });

    // Contents
    document.querySelectorAll('.step-content').forEach(el => {
        el.classList.remove('active');
    });
    document.getElementById(`step-${currentStep}`).classList.add('active');

    // Buttons
    btnPrev.classList.toggle('hidden', currentStep === 1);
    
    if (currentStep === 4) {
        // Step 4 next is triggered by table button
        btnNext.classList.add('hidden');
        btnSubmit.classList.add('hidden');
        startUnitPolling();
    } else if (currentStep === 5) {
        stopUnitPolling();
        btnNext.classList.add('hidden');
        btnSubmit.classList.remove('hidden');
        populateResume();
    } else {
        stopUnitPolling();
        btnNext.classList.remove('hidden');
        btnSubmit.classList.add('hidden');
        if (currentStep === 3) btnNext.innerText = 'Cari Unit Pelaksana';
        else btnNext.innerText = 'Lanjut';
    }

    if (currentStep === 3) {
        invalidateMapSize();
    }

    if (shouldScroll) {
        setTimeout(scrollToFormTop, 60);
    }
}

let currentUnitsData = [];
let unitCurrentPage = 1;
const unitPerPage = 10;
let unitTotalPages = 1;
let unitTotalItems = 0;
let unitSearchTimeout = null;
let unitSearchQuery = '';
let unitWilayahId = '';
let unitWilayahLoaded = false;
let currentUnitRequestId = 0;
let unitPollingInterval = null;
let lastPengajuanConfig = { aktif: false, persen: 50 };
let pendingPengajuanUnit = null;

function formatEstimasiJarak(km) {
    if (km === null || km === undefined || Number.isNaN(Number(km))) return '-';
    const val = Number(km);
    if (val < 2) return '< 2 km';
    return `~${Math.round(val)} km`;
}

function populateStep4WilayahOptions(options) {
    const sel = document.getElementById('filter-unit-wilayah');
    if (!sel || !Array.isArray(options)) return;
    const groups = [
        { key: 'unit_induk', label: 'Unit Induk (UID / UIW / UIP)' },
        { key: 'subholding', label: 'Subholding PLN' },
        { key: 'anak_perusahaan', label: 'Anak Perusahaan' },
        { key: 'holding', label: 'Holding / Pusat' }
    ];
    let html = '<option value="">Semua Wilayah Kerja / Unit Induk</option>';
    groups.forEach(g => {
        const items = options.filter(o => o.tipe === g.key);
        if (!items.length) return;
        html += `<optgroup label="${escapeHtml(g.label)}">`;
        items.forEach(item => {
            const lbl = item.singkatan ? `${item.nama} (${item.singkatan})` : item.nama;
            html += `<option value="${item.id}">${escapeHtml(lbl)}</option>`;
        });
        html += '</optgroup>';
    });
    sel.innerHTML = html;
    if (unitWilayahId) sel.value = unitWilayahId;
    unitWilayahLoaded = true;
}

function startUnitPolling() {
    stopUnitPolling();
    // Live Auto-Sync Polling: refresh kuota setiap 10 detik saat mahasiswa berada di Step 4
    unitPollingInterval = setInterval(() => {
        if (currentStep === 4 && !document.hidden) {
            const confirmModal = document.getElementById('confirm-modal');
            const picModal = document.getElementById('modal-pengajuan-pic');
            const isModalOpen = (confirmModal && !confirmModal.classList.contains('hidden')) ||
                (picModal && !picModal.classList.contains('hidden'));
            if (!isModalOpen) {
                loadUnits(unitCurrentPage, unitSearchQuery, true /* isSilent */);
            }
        }
    }, 10000);
}

function stopUnitPolling() {
    if (unitPollingInterval) {
        clearInterval(unitPollingInterval);
        unitPollingInterval = null;
    }
}

function renderUnitsTable() {
    const tbody = document.getElementById('tbody-unit');
    const infoEl = document.getElementById('unit-page-info');
    const badgeEl = document.getElementById('unit-page-indicator');
    const prevBtn = document.getElementById('btn-unit-prev');
    const nextBtn = document.getElementById('btn-unit-next');

    if (!tbody) return;
    tbody.innerHTML = '';
    
    if (!currentUnitsData || currentUnitsData.length === 0) {
        const mhsJur = (window.statusAuthData && window.statusAuthData.user && window.statusAuthData.user.jurusan) ? window.statusAuthData.user.jurusan : '';
        const jurMsg = mhsJur ? ` untuk Program Studi <strong>${escapeHtml(mhsJur)}</strong>` : '';
        tbody.innerHTML = `
            <tr class="table-state-row">
                <td colspan="6" class="table-state-cell" style="text-align: center; padding: 36px 20px; color: #64748b;">
                    <div style="max-width: 420px; margin: 0 auto; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center;">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" style="margin-bottom: 8px;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <div style="font-weight: 700; color: #1e293b; font-size: 0.95rem; margin-bottom: 4px;">Tidak Ada Unit yang Ditemukan</div>
                        <div style="font-size: 0.825rem; color: #64748b; line-height: 1.4;">Tidak ada unit magang yang sesuai dengan kata kunci pencarian atau alokasi kuota${jurMsg} pada periode ini.</div>
                    </div>
                </td>
            </tr>
        `;
        if (infoEl) infoEl.innerText = 'Menampilkan 0 unit';
        if (badgeEl) badgeEl.innerText = 'Hal 1 / 1';
        if (prevBtn) prevBtn.disabled = true;
        if (nextBtn) nextBtn.disabled = true;
        return;
    }

    const offset = (unitCurrentPage - 1) * unitPerPage;

    currentUnitsData.forEach((u, idx) => {
        const tr = document.createElement('tr');
        const isRejectedPrevUnit = Boolean(
            u.is_rejected_before ||
            (window.statusAuthData &&
             window.statusAuthData.unit_ditolak_sebelumnya_upp_id &&
             parseInt(u.upp_id, 10) === parseInt(window.statusAuthData.unit_ditolak_sebelumnya_upp_id, 10))
        );

        const canSelect = (u.can_select === 1 || u.can_select === '1' || u.can_select === true) && !isRejectedPrevUnit;
        const canPengajuan = !canSelect && !isRejectedPrevUnit && (u.can_pengajuan === 1 || u.can_pengajuan === '1' || u.can_pengajuan === true);
        const sisaEfektif = (u.sisa_kuota_efektif !== undefined) ? parseInt(u.sisa_kuota_efektif, 10) : 0;
        const totalEfektif = (u.total_kuota_efektif !== undefined) ? parseInt(u.total_kuota_efektif, 10) : 0;
        const unitMenerima = u.unit_menerima !== false;
        const isProdiLuar = Boolean(u.is_prodi_luar);
        const statusKuota = u.status_kuota || (canSelect ? 'tersedia' : (canPengajuan ? 'bisa_pengajuan' : (!unitMenerima ? 'tidak_menerima' : 'penuh')));

        if (!canSelect && !canPengajuan) {
            tr.classList.add('row-disabled');
        }

        let actionHtml = '';
        if (isRejectedPrevUnit) {
            actionHtml = `<button type="button" class="btn btn-secondary" disabled style="padding: 0.35rem 0.9rem; font-size: 0.8rem; background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; cursor: not-allowed;" title="Anda telah ditolak dari unit ini pada periode ini. Silakan pilih unit lain.">Ditolak</button>`;
        } else if (canSelect) {
            actionHtml = `<button type="button" class="btn btn-primary btn-pilih-unit" style="padding: 0.35rem 0.9rem; font-size: 0.85rem; font-weight: 600;" onclick="window.pilihUnit(${u.upp_id}, '${escapeHtml(u.nama_unit).replace(/'/g, "\\'")}')">Pilih</button>`;
        } else if (canPengajuan) {
            actionHtml = `<button type="button" class="btn-ajukan-unit" onclick="window.openPengajuanModal(${u.upp_id})" title="Ajukan penambahan kuota dengan menyertakan kontak PIC unit">Ajukan</button>`;
        } else if (statusKuota === 'tidak_menerima' || !unitMenerima) {
            actionHtml = `<button type="button" class="btn btn-secondary" disabled style="padding: 0.35rem 0.75rem; font-size: 0.74rem; font-weight: 600; background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; cursor: not-allowed;" title="Unit ini tidak membuka penerimaan magang pada periode ini">Tidak Menerima</button>`;
        } else if (statusKuota === 'pengajuan_penuh') {
            actionHtml = `<button type="button" class="btn btn-secondary" disabled style="padding: 0.35rem 0.75rem; font-size: 0.74rem; font-weight: 600; background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; cursor: not-allowed;" title="Kuota reguler dan kuota pengajuan unit ini sudah habis">Pengajuan Penuh</button>`;
        } else if (statusKuota === 'penuh' || (sisaEfektif <= 0 && u.has_prodi !== false)) {
            actionHtml = `<button type="button" class="btn btn-secondary" disabled style="padding: 0.35rem 0.9rem; font-size: 0.85rem; font-weight: 600; background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; cursor: not-allowed;" title="Kuota untuk unit / program studi ini sudah penuh">Penuh</button>`;
        } else {
            actionHtml = `<button type="button" class="btn btn-secondary" disabled style="padding: 0.35rem 0.9rem; font-size: 0.75rem; font-weight: 600; background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; cursor: not-allowed;" title="Unit ini tidak membuka kuota untuk Program Studi Anda">Prodi Tidak Sesuai</button>`;
        }

        const noUrut = offset + idx + 1;

        let kuotaCellHtml = '';
        if (canSelect) {
            kuotaCellHtml = `
                <div style="text-align: right;">
                    <span style="font-weight: 700; color: #047857; font-family: monospace; font-size: 0.95rem; font-variant-numeric: tabular-nums;">
                        ${String(sisaEfektif).padStart(2, '0')} / ${String(totalEfektif).padStart(2, '0')}
                    </span>
                </div>
            `;
        } else if (canPengajuan) {
            kuotaCellHtml = `
                <div style="text-align: right;">
                    <div style="font-weight: 700; color: #991b1b; font-family: monospace; font-size: 0.85rem; font-variant-numeric: tabular-nums;">
                        ${isProdiLuar ? 'Prodi Khusus' : `00 / ${String(totalEfektif).padStart(2, '0')}`}
                    </div>
                    <div style="display: inline-block; margin-top: 3px; font-size: 0.72rem; font-weight: 700; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; padding: 2px 6px; border-radius: 5px;">
                        Dapat Diajukan
                    </div>
                </div>
            `;
        } else if (statusKuota === 'tidak_menerima' || !unitMenerima) {
            kuotaCellHtml = `
                <div style="text-align: right;">
                    <span style="font-weight: 700; color: #64748b; font-family: monospace; font-size: 0.9rem; font-variant-numeric: tabular-nums;">00 / 00</span>
                    <div style="font-size: 0.7rem; color: #64748b; font-weight: 600; margin-top: 1px;">Tidak Menerima Magang</div>
                </div>
            `;
        } else if (statusKuota === 'pengajuan_penuh') {
            kuotaCellHtml = `
                <div style="text-align: right;">
                    <span style="font-weight: 700; color: #991b1b; font-family: monospace; font-size: 0.9rem; font-variant-numeric: tabular-nums;">
                        00 / ${String(totalEfektif).padStart(2, '0')}
                    </span>
                    <div style="font-size: 0.7rem; color: #991b1b; font-weight: 600; margin-top: 1px;">Kuota Penuh</div>
                </div>
            `;
        } else if (statusKuota === 'penuh' || (sisaEfektif <= 0 && u.has_prodi !== false)) {
            kuotaCellHtml = `
                <div style="text-align: right;">
                    <span style="font-weight: 700; color: #991b1b; font-family: monospace; font-size: 0.95rem; font-variant-numeric: tabular-nums;">
                        00 / ${String(totalEfektif).padStart(2, '0')}
                    </span>
                    <div style="font-size: 0.7rem; color: #991b1b; font-weight: 600; margin-top: 1px;">Kuota Penuh</div>
                </div>
            `;
        } else {
            kuotaCellHtml = `
                <div style="text-align: right;">
                    <span style="font-weight: 700; color: #64748b; font-family: monospace; font-size: 0.95rem; font-variant-numeric: tabular-nums;">
                        00 / ${String(totalEfektif).padStart(2, '0')}
                    </span>
                    <div style="font-size: 0.7rem; color: #64748b; font-weight: 500; margin-top: 1px;">Prodi Tidak Buka</div>
                </div>
            `;
        }

        const isActiveRow = canSelect || canPengajuan;
        const jarakText = (isActiveRow && u.jarak !== null)
            ? `<span title="Estimasi jarak garis lurus dari titik domisili ke koordinat kantor" style="font-variant-numeric: tabular-nums; white-space: nowrap;">${formatEstimasiJarak(u.jarak)}</span>`
            : '-';
        const peminatanHtml = isActiveRow
            ? `<span class="badge badge-gold">${u.kecocokan} Sesuai</span>`
            : `<span class="text-abu">-</span>`;

        const rejectedBadge = isRejectedPrevUnit
            ? `<div style="margin-top: 4px;"><span style="background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; font-size: 0.7rem; font-weight: 700; padding: 2px 7px; border-radius: 4px; display: inline-flex; align-items: center; gap: 4px;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>Ditolak Sebelumnya</span></div>`
            : '';

        const prodiLuarBadge = (canPengajuan && isProdiLuar)
            ? `<div style="margin-top: 4px;"><span style="background: #fffbeb; color: #92400e; border: 1px solid #fde68a; font-size: 0.7rem; font-weight: 700; padding: 2px 7px; border-radius: 4px; display: inline-block;">Pengajuan Prodi Khusus</span></div>`
            : '';

        tr.innerHTML = `
            <td data-label="No" style="text-align: center; font-weight: 600; color: #64748b;">${noUrut}</td>
            <td data-label="Unit Magang">
                <div>
                    <strong style="color: ${isActiveRow ? '#0b3d6b' : '#475569'};">${escapeHtml(u.nama_unit)}</strong>
                    ${u.nama_parent ? `<div style="font-size: 0.78rem; color: #334155; font-weight: 600; margin-top: 2px;">Induk: ${escapeHtml(u.nama_parent)}</div>` : ''}
                    <span class="text-sm" style="display: block; margin-top: 2px; color: #475569; line-height: 1.45;">${escapeHtml(u.alamat || '-')}</span>
                    ${rejectedBadge}
                    ${prodiLuarBadge}
                </div>
            </td>
            <td data-label="Estimasi Jarak">${jarakText}</td>
            <td data-label="Peminatan">${peminatanHtml}</td>
            <td data-label="Sisa Kuota" class="table-monospace">
                ${kuotaCellHtml}
            </td>
            <td data-label="Aksi" style="text-align: center;">${actionHtml}</td>
        `;
        tbody.appendChild(tr);
    });

    const start = unitTotalItems === 0 ? 0 : offset + 1;
    const end = Math.min(offset + unitPerPage, unitTotalItems);

    if (infoEl) infoEl.innerText = `Menampilkan ${start}–${end} dari ${unitTotalItems} unit magang`;
    if (badgeEl) badgeEl.innerText = `Hal ${unitCurrentPage} / ${unitTotalPages}`;
    if (prevBtn) prevBtn.disabled = (unitCurrentPage <= 1);
    if (nextBtn) nextBtn.disabled = (unitCurrentPage >= unitTotalPages);
}

// ----------------------------------------------------
// Load Units (Step 4) - Server-Side Pagination & Search & Live Sync
// ----------------------------------------------------
async function loadUnits(page = 1, search = unitSearchQuery, isSilent = false) {
    const tbody = document.getElementById('tbody-unit');
    if (tbody && !isSilent) {
        tbody.innerHTML = `
            <tr class="table-state-row">
                <td colspan="6" class="table-state-cell" style="text-align: center; padding: 24px 20px; color: #64748b;">
                    <div class="table-loading-container">
                        <svg class="table-spinner" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#00A2B9" stroke-width="2.5" stroke-linecap="round">
                            <circle cx="12" cy="12" r="10" stroke-opacity="0.2" stroke="currentColor"/>
                            <path d="M12 2a10 10 0 0 1 10 10"/>
                        </svg>
                        <span>Memuat unit magang...</span>
                    </div>
                </td>
            </tr>
        `;
    }
    
    unitCurrentPage = page;
    unitSearchQuery = search;
    const reqId = ++currentUnitRequestId;

    try {
        const res = await fetch('/api/unit/list.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({
                lat: formData.lat,
                lng: formData.lng,
                periode_id: formData.periode_id,
                peminatan_ids: formData.peminatan,
                page: unitCurrentPage,
                search: unitSearchQuery,
                wilayah_id: unitWilayahId || '',
                include_wilayah: !unitWilayahLoaded
            })
        });
        
        if (res.status === 401) {
            handleSessionExpired();
            return false;
        }

        const data = await res.json();
        if (reqId !== currentUnitRequestId) {
            return false;
        }

        if (!res.ok) {
            if (!isSilent) {
                showError(data.error || 'Gagal memuat data unit magang.', null, 'Gagal Memuat Unit');
            }
            return false;
        }
        
        currentUnitsData = data.data || [];
        if (!unitWilayahLoaded && Array.isArray(data.wilayah_options)) {
            populateStep4WilayahOptions(data.wilayah_options);
        }
        lastPengajuanConfig = data.pengajuan_config || { aktif: false };
        const pengInfoBanner = document.getElementById('pengajuan-info-banner');
        if (pengInfoBanner) {
            pengInfoBanner.classList.toggle('hidden', !lastPengajuanConfig.aktif);
        }

        if (data.pagination) {
            unitCurrentPage = data.pagination.current_page || page;
            unitTotalPages = data.pagination.total_pages || 1;
            unitTotalItems = data.pagination.total_items || 0;
        } else {
            unitTotalPages = 1;
            unitTotalItems = currentUnitsData.length;
        }
        
        renderUnitsTable();
        return true;
    } catch (err) {
        if (reqId !== currentUnitRequestId) return false;
        console.error(err);
        if (!isSilent) {
            showError('Gagal memuat unit magang. Periksa jaringan Anda.', null, 'Kesalahan Jaringan');
        }
        return false;
    }
}

// Listener Pencarian Live Unit (Debounce 500ms ke Server) & Pagination Buttons
document.addEventListener('input', (e) => {
    if (e.target && e.target.id === 'search-unit-input') {
        clearTimeout(unitSearchTimeout);
        unitSearchTimeout = setTimeout(() => {
            unitSearchQuery = (e.target.value || '').trim();
            loadUnits(1, unitSearchQuery);
        }, 500);
    }
});

document.addEventListener('change', (e) => {
    if (e.target && e.target.id === 'filter-unit-wilayah') {
        unitWilayahId = e.target.value || '';
        loadUnits(1, unitSearchQuery);
    }
});

document.addEventListener('click', (e) => {
    if (e.target && (e.target.id === 'btn-unit-prev' || e.target.closest('#btn-unit-prev'))) {
        if (unitCurrentPage > 1) {
            loadUnits(unitCurrentPage - 1, unitSearchQuery);
            scrollToFormTop();
        }
    } else if (e.target && (e.target.id === 'btn-unit-next' || e.target.closest('#btn-unit-next'))) {
        if (unitCurrentPage < unitTotalPages) {
            loadUnits(unitCurrentPage + 1, unitSearchQuery);
            scrollToFormTop();
        }
    }
});

// Terpaksa di scope global karena dipanggil dari onclick atribut HTML string
window.pilihUnit = function(upp_id, nama_unit) {
    showModal('Konfirmasi Pilihan', `Anda akan memilih unit ${nama_unit}. Kuota akan ditahan sementara selama ${reservationMinutes} menit untuk melengkapi data resume dan konfirmasi. Lanjutkan?`, async () => {
        showError(null);
        try {
            formData.is_pengajuan = false;
            formData.pengajuan_pic_nama = '';
            formData.pengajuan_pic_kontak = '';
            formData.pengajuan_pic_jabatan = '';
            formData.pengajuan_bukti_link = '';
            formData.pengajuan_catatan = '';
            saveFormData(true);
            formData.upp_id = upp_id;
            formData.nama_unit_dipilih = nama_unit;

            const res = await fetch('/api/mahasiswa/reservasi.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ 
                    upp_id: upp_id,
                    is_pengajuan: false,
                    draft: formData
                })
            });
            
            const data = await res.json();
            if (!res.ok) {
                showError(data.error || 'Gagal melakukan reservasi unit.', null, 'Reservasi Unit Gagal');
                await loadUnits(unitCurrentPage, unitSearchQuery); 
                return;
            }

            if (data.data && data.data.reservation_minutes) {
                reservationMinutes = parseInt(data.data.reservation_minutes, 10) || reservationMinutes;
            }

            // Berhasil reservasi
            formData.upp_id = upp_id;
            formData.reservasi_id = data.data.reservasi_id;
            formData.nama_unit_dipilih = nama_unit;
            formData.is_pengajuan = false;
            
            try {
                const jsonStr = JSON.stringify(formData);
                localStorage.setItem(getDraftKey(), jsonStr);
                sessionStorage.setItem('magang_draft_form', jsonStr);
            } catch (e) {}

            const expireMs = data.data.expired_at_ms || new Date(data.data.expired_at).getTime();
            startTimer(expireMs);
            
            // Pindah ke step 5
            currentStep = 5;
            updateUI();

        } catch (err) {
            showError('Terjadi kesalahan jaringan saat reservasi unit.', null, 'Kesalahan Jaringan');
        }
    });
};

function closePengajuanModal() {
    const modal = document.getElementById('modal-pengajuan-pic');
    if (modal) modal.classList.add('hidden');
    pendingPengajuanUnit = null;
}

window.openPengajuanModal = function(upp_id) {
    const unit = currentUnitsData.find(u => parseInt(u.upp_id, 10) === parseInt(upp_id, 10));
    if (!unit) return;
    pendingPengajuanUnit = unit;

    const modal = document.getElementById('modal-pengajuan-pic');
    const errBox = document.getElementById('pic-modal-error');
    const unitNameEl = document.getElementById('pic-modal-unit-name');
    const slotInfoEl = document.getElementById('pic-modal-slot-info');
    const prodiNoteEl = document.getElementById('pic-modal-prodi-luar-note');

    if (errBox) {
        errBox.classList.add('hidden');
        errBox.innerText = '';
    }
    if (unitNameEl) unitNameEl.innerText = unit.nama_unit || '-';
    if (slotInfoEl) {
        slotInfoEl.innerText = 'Jalur pengajuan konfirmasi PIC unit tujuan';
    }
    if (prodiNoteEl) {
        prodiNoteEl.classList.toggle('hidden', !unit.is_prodi_luar);
    }

    const namaEl = document.getElementById('pengajuan_pic_nama');
    const kontakEl = document.getElementById('pengajuan_pic_kontak');
    const jabatanEl = document.getElementById('pengajuan_pic_jabatan');
    const buktiEl = document.getElementById('pengajuan_bukti_link');
    const catatanEl = document.getElementById('pengajuan_catatan');

    if (namaEl) namaEl.value = formData.pengajuan_pic_nama || '';
    if (kontakEl) kontakEl.value = formData.pengajuan_pic_kontak || '';
    if (jabatanEl) jabatanEl.value = formData.pengajuan_pic_jabatan || '';
    if (buktiEl) buktiEl.value = formData.pengajuan_bukti_link || '';
    if (catatanEl) catatanEl.value = formData.pengajuan_catatan || '';

    if (modal) {
        modal.classList.remove('hidden');
        if (namaEl) setTimeout(() => namaEl.focus(), 40);
    }
};

function showPicModalError(msg) {
    const errBox = document.getElementById('pic-modal-error');
    if (!errBox) return;
    errBox.innerText = msg;
    errBox.classList.remove('hidden');
}

(function bindPengajuanModalEvents() {
    const modal = document.getElementById('modal-pengajuan-pic');
    const btnCancel = document.getElementById('btn-pic-cancel');
    const btnCloseX = document.getElementById('btn-pic-close-x');
    const btnSubmitPic = document.getElementById('btn-pic-submit');
    const kontakEl = document.getElementById('pengajuan_pic_kontak');

    if (kontakEl) {
        kontakEl.addEventListener('input', (e) => {
            e.target.value = e.target.value.replace(/\D/g, '');
        });
    }
    if (btnCancel) btnCancel.addEventListener('click', closePengajuanModal);
    if (btnCloseX) btnCloseX.addEventListener('click', closePengajuanModal);
    if (modal) {
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closePengajuanModal();
        });
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
            closePengajuanModal();
        }
    });

    if (btnSubmitPic) {
        btnSubmitPic.addEventListener('click', async () => {
            if (!pendingPengajuanUnit) return;
            const errBox = document.getElementById('pic-modal-error');
            if (errBox) errBox.classList.add('hidden');

            const picNama = (document.getElementById('pengajuan_pic_nama')?.value || '').trim();
            const picKontak = (document.getElementById('pengajuan_pic_kontak')?.value || '').trim();
            const picJabatan = (document.getElementById('pengajuan_pic_jabatan')?.value || '').trim();
            const buktiLink = (document.getElementById('pengajuan_bukti_link')?.value || '').trim();
            const catatan = (document.getElementById('pengajuan_catatan')?.value || '').trim();

            if (picNama.length < 3) {
                showPicModalError('Nama PIC unit wajib diisi minimal 3 karakter.');
                document.getElementById('pengajuan_pic_nama')?.focus();
                return;
            }
            if (!/^(08|628)[0-9]{8,13}$/.test(picKontak)) {
                showPicModalError('Nomor HP/WhatsApp PIC tidak valid. Gunakan angka diawali 08 atau 628 (10-15 digit).');
                document.getElementById('pengajuan_pic_kontak')?.focus();
                return;
            }
            if (buktiLink !== '') {
                try {
                    const u = new URL(buktiLink);
                    if (u.protocol !== 'http:' && u.protocol !== 'https:') throw new Error('invalid');
                } catch (_) {
                    showPicModalError('Tautan bukti konfirmasi tidak valid. Awali dengan https:// atau http://.');
                    document.getElementById('pengajuan_bukti_link')?.focus();
                    return;
                }
            }

            btnSubmitPic.disabled = true;
            const oldLabel = btnSubmitPic.innerText;
            btnSubmitPic.innerText = 'Menahan Slot...';

            try {
                formData.is_pengajuan = true;
                formData.pengajuan_pic_nama = picNama;
                formData.pengajuan_pic_kontak = picKontak;
                formData.pengajuan_pic_jabatan = picJabatan;
                formData.pengajuan_bukti_link = buktiLink;
                formData.pengajuan_catatan = catatan;
                formData.upp_id = pendingPengajuanUnit.upp_id;
                formData.nama_unit_dipilih = pendingPengajuanUnit.nama_unit;
                saveFormData(true);

                const res = await fetch('/api/mahasiswa/reservasi.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({
                        upp_id: pendingPengajuanUnit.upp_id,
                        is_pengajuan: true,
                        draft: formData
                    })
                });
                const data = await res.json();
                if (!res.ok) {
                    formData.is_pengajuan = false;
                    showPicModalError(data.error || 'Gagal menahan slot pengajuan.');
                    await loadUnits(unitCurrentPage, unitSearchQuery, true);
                    return;
                }

                if (data.data && data.data.reservation_minutes) {
                    reservationMinutes = parseInt(data.data.reservation_minutes, 10) || reservationMinutes;
                }

                formData.reservasi_id = data.data.reservasi_id;
                formData.upp_id = pendingPengajuanUnit.upp_id;
                formData.nama_unit_dipilih = pendingPengajuanUnit.nama_unit;
                formData.is_pengajuan = true;

                try {
                    const jsonStr = JSON.stringify(formData);
                    localStorage.setItem(getDraftKey(), jsonStr);
                    sessionStorage.setItem('magang_draft_form', jsonStr);
                } catch (e) {}

                closePengajuanModal();
                const expireMs = data.data.expired_at_ms || new Date(data.data.expired_at).getTime();
                startTimer(expireMs);
                currentStep = 5;
                updateUI();
            } catch (err) {
                showPicModalError('Terjadi kesalahan jaringan saat menahan slot pengajuan.');
            } finally {
                btnSubmitPic.disabled = false;
                btnSubmitPic.innerText = oldLabel;
            }
        });
    }
})();

// ----------------------------------------------------
// Timer & Resume (Step 5)
// ----------------------------------------------------
function populateResume() {
    document.getElementById('resume-unit').innerText = formData.nama_unit_dipilih || '-';
    const progMap = {
        '1_bulan': 'Magang 1 Bulan',
        '3_bulan': 'Magang 3 Bulan',
        '4_bulan': 'Magang 4 Bulan',
        '5_bulan': 'Magang 5 Bulan (KRS)'
    };
    const progText = progMap[formData.program] || formData.program || '-';
    const periodeDisplay = formData.periode_nama || window.statusAuthData?.periode_aktif?.nama || '';
    document.getElementById('resume-program').innerText = periodeDisplay ? `${progText} (${periodeDisplay})` : progText;
    
    const namaDisplay = formData.nama || document.getElementById('nama')?.value || window.statusAuthData?.user?.nama || '-';
    document.getElementById('resume-nama').innerText = namaDisplay;
    document.getElementById('resume-nim').innerText = document.getElementById('nim')?.value || window.statusAuthData?.user?.nim || '-';
    document.getElementById('resume-hp').innerText = formData.no_hp || '-';
    
    let alamatParts = [];
    if (formData.alamat_lengkap) alamatParts.push(formData.alamat_lengkap);
    let rtrw = [];
    if (formData.rt) rtrw.push(`RT ${formData.rt}`);
    if (formData.rw) rtrw.push(`RW ${formData.rw}`);
    if (rtrw.length) alamatParts.push(rtrw.join('/'));
    if (formData.kelurahan) alamatParts.push(formData.kelurahan);
    if (formData.kecamatan) alamatParts.push(formData.kecamatan);
    if (formData.kota_kabupaten) alamatParts.push(formData.kota_kabupaten);
    if (formData.provinsi) alamatParts.push(formData.provinsi);
    
    document.getElementById('resume-alamat').innerText = alamatParts.length ? alamatParts.join(', ') : '-';
    
    const formatLinkResume = (url) => {
        if (!url) return '-';
        if (url.startsWith('http://') || url.startsWith('https://')) {
            const displayUrl = url.length > 50 ? url.substring(0, 47) + '...' : url;
            return `<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" style="color: #0369a1; text-decoration: underline; word-break: break-all; font-weight: 600;">${escapeHtml(displayUrl)} &nearr;</a>`;
        }
        return escapeHtml(url);
    };

    const resumeTranskripEl = document.getElementById('resume-transkrip-name');
    if (resumeTranskripEl) {
        resumeTranskripEl.innerHTML = formatLinkResume(formData.transkrip_link || window.transkripUploadedPath);
    }
    const resumeCvEl = document.getElementById('resume-cv-name');
    if (resumeCvEl) {
        resumeCvEl.innerHTML = formatLinkResume(formData.cv_link || window.cvUploadedPath);
    }
    const resumePortoEl = document.getElementById('resume-porto-name');
    if (resumePortoEl) {
        resumePortoEl.innerHTML = formatLinkResume(formData.porto_link || window.portoUploadedPath);
    }
    const resumeLinkedinEl = document.getElementById('resume-linkedin-name');
    if (resumeLinkedinEl) {
        resumeLinkedinEl.innerHTML = formatLinkResume(formData.linkedin_link);
    }

    const isPeng = Boolean(formData.is_pengajuan);
    const pengBanner = document.getElementById('resume-pengajuan-banner');
    const picSection = document.getElementById('resume-pic-section');
    if (pengBanner) pengBanner.classList.toggle('hidden', !isPeng);
    if (picSection) picSection.classList.toggle('hidden', !isPeng);

    if (isPeng) {
        const setTxt = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.innerText = val || '-';
        };
        setTxt('resume-pic-nama', formData.pengajuan_pic_nama);
        setTxt('resume-pic-kontak', formData.pengajuan_pic_kontak);
        setTxt('resume-pic-jabatan', formData.pengajuan_pic_jabatan || '-');
        setTxt('resume-pic-catatan', formData.pengajuan_catatan || '-');
        const buktiEl = document.getElementById('resume-pic-bukti');
        if (buktiEl) buktiEl.innerHTML = formatLinkResume(formData.pengajuan_bukti_link);
    }

    if (btnSubmit) {
        btnSubmit.innerText = isPeng ? 'Kirim Pengajuan Magang' : 'Kirim Pendaftaran';
    }
}

function startTimer(expireTimeMs) {
    if (reservasiTimerInterval) clearInterval(reservasiTimerInterval);
    
    const el = document.getElementById('reservasi-timer');
    
    reservasiTimerInterval = setInterval(() => {
        const now = new Date().getTime();
        const diff = expireTimeMs - now;
        
        if (diff <= 0) {
            clearInterval(reservasiTimerInterval);
            el.innerText = '00:00';
            handleExpiredReservation();
        } else {
            const m = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
            const s = Math.floor((diff % (1000 * 60)) / 1000);
            el.innerText = `${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
        }
    }, 1000);
}

async function handleExpiredReservation() {
    const expiredResId = formData.reservasi_id;
    if (reservasiTimerInterval) clearInterval(reservasiTimerInterval);
    
    formData.reservasi_id = null;
    formData.upp_id = null;
    formData.nama_unit_dipilih = null;
    formData.is_pengajuan = false;
    try { sessionStorage.removeItem('magang_draft_form'); } catch(e){}

    if (expiredResId) {
        try {
            await fetch('/api/mahasiswa/batal_reservasi.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ reservasi_id: expiredResId })
            });
        } catch (e) {
            console.warn('[daftar.js] Gagal auto-cancel expired reservation:', e);
        }
    }

    showToast(`Batas waktu reservasi unit (${reservationMinutes} menit) telah habis. Kuota telah dikembalikan, silakan pilih kembali unit yang tersedia.`, 'warning', 'Waktu Reservasi Habis');
    showError(`Batas waktu konfirmasi reservasi unit (${reservationMinutes} menit) telah habis. Silakan pilih kembali unit pelaksana.`, null, 'Waktu Reservasi Habis');
    currentStep = 4;
    await loadUnits();
    updateUI();
}

async function handleSubmit() {
    showError(null);

    const transkripVal = formData.transkrip_link || window.transkripUploadedPath;
    const cvVal = formData.cv_link || window.cvUploadedPath;
    const portoVal = formData.porto_link || window.portoUploadedPath;

    if (window.syaratTranskrip && !transkripVal) {
        showError('Tautan berkas transkrip nilai belum diisi. Silakan kembali ke tahap Data Diri.', null, 'Transkrip Wajib Diisi');
        btnSubmit.disabled = false;
        return;
    }

    if (window.syaratCv && !cvVal) {
        showError('Tautan berkas CV belum diisi. Silakan kembali ke tahap Data Diri.', null, 'CV Wajib Diisi');
        btnSubmit.disabled = false;
        return;
    }

    if (window.syaratPorto && !portoVal) {
        showError('Tautan berkas Portofolio belum diisi. Silakan kembali ke tahap Data Diri.', null, 'Portofolio Wajib Diisi');
        btnSubmit.disabled = false;
        return;
    }

    const linkedinVal = formData.linkedin_link;
    if (window.syaratLinkedin !== false && !linkedinVal) {
        showError('Tautan profil LinkedIn belum diisi. Silakan kembali ke tahap Data Diri.', null, 'LinkedIn Wajib Diisi');
        btnSubmit.disabled = false;
        return;
    }

    btnSubmit.disabled = true;
    btnSubmit.innerText = 'Menyimpan...';

    try {
        const payload = {
            ...formData,
            transkrip_path: transkripVal || null,
            transkrip_link: transkripVal || null,
            cv_path: cvVal || null,
            cv_link: cvVal || null,
            porto_path: portoVal || null,
            porto_link: portoVal || null,
            linkedin_link: linkedinVal || null
        };

        const res = await fetch('/api/mahasiswa/submit.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify(payload)
        });
        
        const defaultSubmitText = formData.is_pengajuan ? 'Kirim Pengajuan Magang' : 'Kirim Pendaftaran';
        let data;
        const resText = await res.text();
        try {
            data = JSON.parse(resText);
        } catch (jsonErr) {
            console.error('[submit.php] Non-JSON response:', resText);
            showError('Terjadi kesalahan pada respons server. Silakan coba beberapa saat lagi.', null, 'Kesalahan Server');
            btnSubmit.disabled = false;
            btnSubmit.innerText = defaultSubmitText;
            return;
        }
        
        if (!res.ok) {
            showError(data.error || 'Gagal mengirim pendaftaran.', null, 'Pengiriman Gagal');
            btnSubmit.disabled = false;
            btnSubmit.innerText = defaultSubmitText;
            return;
        }

        // Sukses
        if (reservasiTimerInterval) clearInterval(reservasiTimerInterval);
        try {
            localStorage.removeItem(getDraftKey());
            sessionStorage.removeItem('magang_draft_form');
        } catch(e) {}
        window.location.href = '/status.html';
        
    } catch (err) {
        console.error(err);
        showError('Gagal mengirim pendaftaran. Periksa koneksi internet.', null, 'Kesalahan Jaringan');
        btnSubmit.disabled = false;
        btnSubmit.innerText = formData.is_pengajuan ? 'Kirim Pengajuan Magang' : 'Kirim Pendaftaran';
    }
}

// ----------------------------------------------------
// Setup Dokumen Persyaratan Berdasarkan Periode Aktif
// ----------------------------------------------------
function setupDokumenInputs() {
    ['transkrip_link', 'cv_link', 'porto_link', 'linkedin_link'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', () => {
                formData[id] = el.value.trim();
                saveFormData();
            });
        }
    });
}

function setupDokumenSyarat(periode) {
    if (!periode) return;
    window.syaratTranskrip = (periode.syarat_transkrip !== false && periode.syarat_transkrip != 0);
    window.syaratCv = (periode.syarat_cv === true || periode.syarat_cv == 1);
    window.syaratPorto = (periode.syarat_porto === true || periode.syarat_porto == 1);
    window.syaratLinkedin = (periode.syarat_linkedin !== false && periode.syarat_linkedin != 0);

    const wrapTranskrip = document.getElementById('wrapper-upload-transkrip');
    const wrapCv = document.getElementById('wrapper-upload-cv');
    const wrapPorto = document.getElementById('wrapper-upload-porto');
    const wrapLinkedin = document.getElementById('wrapper-upload-linkedin');

    const resTranskrip = document.getElementById('resume-group-transkrip');
    const resCv = document.getElementById('resume-group-cv');
    const resPorto = document.getElementById('resume-group-porto');
    const resLinkedin = document.getElementById('resume-group-linkedin');

    if (wrapTranskrip) wrapTranskrip.classList.toggle('hidden', !window.syaratTranskrip);
    if (wrapCv) wrapCv.classList.toggle('hidden', !window.syaratCv);
    if (wrapPorto) wrapPorto.classList.toggle('hidden', !window.syaratPorto);
    if (wrapLinkedin) wrapLinkedin.classList.toggle('hidden', !window.syaratLinkedin);

    if (resTranskrip) resTranskrip.classList.toggle('hidden', !window.syaratTranskrip);
    if (resCv) resCv.classList.toggle('hidden', !window.syaratCv);
    if (resPorto) resPorto.classList.toggle('hidden', !window.syaratPorto);
    if (resLinkedin) resLinkedin.classList.toggle('hidden', !window.syaratLinkedin);

    setupDokumenInputs();
}


// ----------------------------------------------------
// Modal Utility
// ----------------------------------------------------
function showModal(title, desc, onConfirm) {
    const modal = document.getElementById('confirm-modal');
    document.getElementById('modal-title').innerText = title;
    document.getElementById('modal-desc').innerText = desc;
    modal.classList.remove('hidden');

    const btnCancel = document.getElementById('modal-btn-cancel');
    const btnConfirm = document.getElementById('modal-btn-confirm');
    
    // Clean up old listeners by replacing nodes
    const newCancel = btnCancel.cloneNode(true);
    const newConfirm = btnConfirm.cloneNode(true);
    btnCancel.parentNode.replaceChild(newCancel, btnCancel);
    btnConfirm.parentNode.replaceChild(newConfirm, btnConfirm);

    newCancel.addEventListener('click', () => {
        modal.classList.add('hidden');
    });

    newConfirm.addEventListener('click', async () => {
        const oldText = newConfirm.innerText;
        newConfirm.innerText = 'Memproses...';
        newConfirm.disabled = true;
        
        await onConfirm();
        
        modal.classList.add('hidden');
        newConfirm.innerText = oldText;
        newConfirm.disabled = false;
    });
}

// Global real logout function
window.logout = async function() {
    try {
        await fetch('/api/auth/logout.php', { method: 'POST', credentials: 'same-origin' });
    } catch (err) {
        console.error('Logout error:', err);
    } finally {
        sessionStorage.clear();
        localStorage.clear();
        window.location.replace('/login.html');
    }
};

// --- API Wilayah Indonesia 2025 (Kepmendagri) Dropdowns ---
async function initWilayahDropdowns(prefillData = null) {
    const provSelect = document.getElementById('provinsi');
    const kotaSelect = document.getElementById('kota_kabupaten');
    const kecSelect = document.getElementById('kecamatan');
    const kelSelect = document.getElementById('kelurahan');

    if (!provSelect) return;

    // Load Provinces
    try {
        const res = await fetch('/api/wilayah.php?endpoint=provinces&limit=100');
        const json = await res.json();
        if (json.status === 'success' && json.data) {
            provSelect.innerHTML = '<option value="">Pilih Provinsi...</option>';
            json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach(p => {
                const opt = document.createElement('option');
                opt.value = p.name;
                opt.dataset.code = p.code;
                opt.innerText = p.name;
                provSelect.appendChild(opt);
            });

            // If we have prefill data, select and trigger change cascade
            if (prefillData && prefillData.provinsi) {
                provSelect.value = prefillData.provinsi;
                await triggerProvinceChange(prefillData);
            }
        }
    } catch (e) {
        console.error('Gagal memuat data provinsi:', e);
    }

    async function triggerProvinceChange(prefill = null) {
        const selectedOpt = provSelect.options[provSelect.selectedIndex];
        const code = selectedOpt ? selectedOpt.dataset.code : '';

        kotaSelect.innerHTML = '<option value="">Pilih Kota/Kabupaten...</option>';
        kotaSelect.disabled = true;
        kecSelect.innerHTML = '<option value="">Pilih Kecamatan...</option>';
        kecSelect.disabled = true;
        kelSelect.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSelect.disabled = true;

        if (!code) return;

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=regencies&param=${code}&limit=200`);
            const json = await res.json();
            if (json.status === 'success' && json.data) {
                kotaSelect.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach(r => {
                    const opt = document.createElement('option');
                    opt.value = r.name;
                    opt.dataset.code = r.code;
                    opt.innerText = r.name;
                    kotaSelect.appendChild(opt);
                });

                if (prefill && prefill.kota_kabupaten) {
                    kotaSelect.value = prefill.kota_kabupaten;
                    await triggerKotaChange(prefill);
                }
            }
        } catch (e) {
            console.error('Gagal memuat data kota:', e);
        }
    }

    async function triggerKotaChange(prefill = null) {
        const selectedOpt = kotaSelect.options[kotaSelect.selectedIndex];
        const code = selectedOpt ? selectedOpt.dataset.code : '';

        kecSelect.innerHTML = '<option value="">Pilih Kecamatan...</option>';
        kecSelect.disabled = true;
        kelSelect.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSelect.disabled = true;

        if (!code) return;

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=districts&param=${code}&limit=200`);
            const json = await res.json();
            if (json.status === 'success' && json.data) {
                kecSelect.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach(d => {
                    const opt = document.createElement('option');
                    opt.value = d.name;
                    opt.dataset.code = d.code;
                    opt.innerText = d.name;
                    kecSelect.appendChild(opt);
                });

                if (prefill && prefill.kecamatan) {
                    kecSelect.value = prefill.kecamatan;
                    await triggerKecamatanChange(prefill);
                }
            }
        } catch (e) {
            console.error('Gagal memuat data kecamatan:', e);
        }
    }

    async function triggerKecamatanChange(prefill = null) {
        const selectedOpt = kecSelect.options[kecSelect.selectedIndex];
        const code = selectedOpt ? selectedOpt.dataset.code : '';

        kelSelect.innerHTML = '<option value="">Pilih Kelurahan...</option>';
        kelSelect.disabled = true;

        if (!code) return;

        try {
            const res = await fetch(`/api/wilayah.php?endpoint=villages&param=${code}&limit=300`);
            const json = await res.json();
            if (json.status === 'success' && json.data) {
                kelSelect.disabled = false;
                json.data.sort((a, b) => a.name.localeCompare(b.name)).forEach(v => {
                    const opt = document.createElement('option');
                    opt.value = v.name;
                    opt.innerText = v.name;
                    kelSelect.appendChild(opt);
                });

                if (prefill && prefill.kelurahan) {
                    kelSelect.value = prefill.kelurahan;
                }
            }
        } catch (e) {
            console.error('Gagal memuat data kelurahan:', e);
        }
    }

    provSelect.addEventListener('change', () => triggerProvinceChange());
    kotaSelect.addEventListener('change', () => triggerKotaChange());
    kecSelect.addEventListener('change', () => triggerKecamatanChange());
}
