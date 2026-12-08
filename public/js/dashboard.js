/**
 * public/js/dashboard.js
 * Halaman Dashboard Mahasiswa (/dashboard.html)
 */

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
    return d.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
}

function renderStepper(stepper, showStepper) {
    const section = document.getElementById('dash-stepper-section');
    const grid = document.getElementById('dash-stepper-grid');
    if (section) {
        section.classList.toggle('hidden', !showStepper);
    }
    if (!showStepper || !grid || !stepper || !Array.isArray(stepper.steps)) return;

    const shortTitles = {
        1: 'Profil',
        2: 'Daftar',
        3: 'Seleksi',
        4: 'Penetapan',
    };

    grid.innerHTML = stepper.steps.map((s) => {
        const cls = s.state === 'done' ? 'is-done' : (s.state === 'active' ? 'is-active' : '');
        const numContent = s.state === 'done'
            ? '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>'
            : escapeHtml(s.number);
        const shortLabel = shortTitles[s.number] || s.title;
        return `
            <div class="sp-step-card ${cls}">
                <div class="sp-step-num tabular-nums">${numContent}</div>
                <div class="sp-step-text">
                    <div class="sp-step-title sp-step-title-desktop">${escapeHtml(s.title)}</div>
                    <div class="sp-step-title sp-step-title-mobile">${escapeHtml(shortLabel)}</div>
                    <div class="sp-step-desc">${escapeHtml(s.desc)}</div>
                </div>
            </div>
        `;
    }).join('');

    const capEl = document.getElementById('dash-stepper-mobile-caption');
    if (capEl) {
        const activeStep = stepper.steps.find((s) => s.state === 'active') || stepper.steps[stepper.steps.length - 1];
        if (activeStep) {
            capEl.textContent = `Tahap ${activeStep.number}/4: ${activeStep.title} (${activeStep.desc})`;
        }
    }
}

function renderHeroStatus(data) {
    const pillEl = document.getElementById('dash-hero-pill');
    const titleEl = document.getElementById('dash-hero-title');
    const descEl = document.getElementById('dash-hero-desc');
    const actionsEl = document.getElementById('dash-hero-actions');

    const user = data.user || {};
    const firstName = (user.nama || 'Mahasiswa').split(' ')[0];
    const per = data.periode_aktif;
    const reg = data.pendaftaran_terbaru;
    const resv = data.active_reservasi;

    // Banner pengingat reservasi aktif (timer berjalan)
    const alertBar = document.getElementById('dash-reservasi-alert');
    const alertText = document.getElementById('dash-reservasi-text');
    if (alertBar && resv) {
        if (alertText) {
            alertText.textContent = `Slot ${resv.is_pengajuan ? 'pengajuan' : 'unit'} di ${resv.nama_unit} masih ditahan sementara. Segera selesaikan konfirmasi di halaman Pendaftaran sebelum waktu reservasi habis.`;
        }
        alertBar.classList.remove('hidden');
    }

    // Callout Pengajuan Mandiri: tampil jika periode dibuka, angkatan eligible, fitur aktif, dan belum terdaftar aktif
    const pengCallout = document.getElementById('dash-pengajuan-callout');
    if (pengCallout) {
        const hasActiveLockedReg = Boolean(reg && reg.is_periode_aktif && !reg.bisa_daftar_ulang);
        const showPengCallout = Boolean(per && per.is_eligible_angkatan && data.pengajuan_aktif !== false && !hasActiveLockedReg);
        pengCallout.classList.toggle('hidden', !showPengCallout);
    }

    let pillText = 'Belum Ada Periode Aktif';
    let pillClass = 'neutral';
    let heading = `Halo, ${firstName}. Belum ada periode dibuka.`;
    let desc = 'Lengkapi profil, berkas, dan domisili terlebih dahulu agar otomatis terisi saat pendaftaran dibuka.';
    let actionsHtml = `
        <a href="/profil.html" class="sp-btn-primary">Lengkapi Profil</a>
        <a href="/unit.html" class="sp-btn-secondary">Lihat Unit PLN</a>
    `;

    // 1. Sudah mendaftar pada periode aktif yang sedang dibuka
    if (reg && reg.is_periode_aktif) {
        if (reg.can_download_surat) {
            pillText = reg.is_dipindahkan ? 'Penetapan Dipindahkan' : 'Diterima Magang';
            pillClass = 'open';
            heading = `Selamat ${firstName}, Anda ditetapkan di ${reg.unit_nama}`;
            desc = `Pengumuman ${reg.periode_nama} telah dibuka. Lihat PIC Narahubung dan unduh Surat Pengantar.`;
            actionsHtml = `
                <a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-primary">Lihat Hasil &amp; Unduh Surat</a>
            `;
        } else if (reg.bisa_daftar_ulang && reg.display_status === 'dibatalkan') {
            pillText = 'Pendaftaran Dibatalkan';
            pillClass = 'neutral';
            heading = `Pendaftaran di ${reg.unit_nama} telah dibatalkan`;
            desc = `Periode ${per ? per.nama : reg.periode_nama} masih dibuka. Anda dapat mendaftar ulang di unit yang sama maupun unit PLN lain.`;
            actionsHtml = `
                <a href="/daftar.html" class="sp-btn-primary">Daftar Ulang</a>
                <a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-secondary">Lihat Riwayat</a>
            `;
        } else if (reg.bisa_daftar_ulang) {
            pillText = 'Perlu Daftar Ulang';
            pillClass = 'danger';
            heading = `Pendaftaran di ${reg.unit_nama} belum dapat diterima`;
            desc = `Periode ${per ? per.nama : reg.periode_nama} masih dibuka. Anda dapat memilih unit PLN lain.`;
            actionsHtml = `
                <a href="/daftar.html" class="sp-btn-primary">Daftar Ulang ke Unit Lain</a>
                <a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-secondary">Lihat Detail</a>
            `;
        } else {
            pillText = reg.display_status === 'pengajuan' ? 'Menunggu Verifikasi Pengajuan' : 'Tahap Seleksi / Menunggu Pengumuman';
            pillClass = 'wait';
            heading = `Pendaftaran ${reg.periode_nama} telah tercatat`;
            desc = reg.display_status === 'pengajuan'
                ? `Pengajuan mandiri di ${reg.unit_nama} sedang dalam proses verifikasi Admin BLKA.`
                : `Pendaftaran di ${reg.unit_nama} sedang dalam tahap seleksi dan menunggu pengumuman resmi.`;
            actionsHtml = `
                <a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-primary">Lihat Status</a>
                <a href="/notifikasi.html" class="sp-btn-secondary">Cek Notifikasi</a>
            `;
        }
    }
    // 2. Ada periode baru yang dibuka & angkatan eligible (fresh untuk siklus baru meski punya riwayat lama)
    else if (per && per.is_eligible_angkatan) {
        const deadline = per.tanggal_selesai ? ` (tutup ${formatDateWib(per.tanggal_selesai)})` : '';
        pillText = 'Pendaftaran Dibuka';
        pillClass = 'open';
        heading = `Periode ${per.nama} sedang dibuka`;
        desc = `Daftar magang ke unit PT PLN (Persero)${deadline}. Data Profil otomatis terisi ke formulir.`;
        const secondaryBtn = reg && reg.can_download_surat
            ? `<a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-secondary">Lihat Riwayat &amp; Surat</a>`
            : (reg
                ? '<a href="/status.html" class="sp-btn-secondary">Lihat Riwayat</a>'
                : '<a href="/unit.html" class="sp-btn-secondary">Cek Unit PLN</a>');
        actionsHtml = `
            <a href="/daftar.html" class="sp-btn-primary">${resv ? 'Lanjutkan Pendaftaran' : 'Mulai Pendaftaran'}</a>
            ${secondaryBtn}
        `;
    }
    // 3. Tidak ada periode dibuka (atau tidak eligible), tapi pendaftaran terakhir sedang tahap tunggu pengumuman
    else if (reg && reg.is_menunggu_pengumuman) {
        pillText = reg.display_status === 'pengajuan' ? 'Tahap Verifikasi Pengajuan' : 'Tahap Pengumuman (Menunggu Hasil)';
        pillClass = 'wait';
        heading = `Pendaftaran ${reg.periode_nama} sedang diproses`;
        desc = reg.display_status === 'pengajuan'
            ? `Pengajuan mandiri di ${reg.unit_nama} sedang dalam proses verifikasi Admin BLKA.`
            : `Pendaftaran di ${reg.unit_nama} berada di tahap seleksi. Pengumuman resmi belum dibuka.`;
        actionsHtml = `
            <a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-primary">Lihat Status Pendaftaran</a>
            <a href="/notifikasi.html" class="sp-btn-secondary">Cek Notifikasi</a>
        `;
    }
    // 4. Tidak ada periode dibuka, dan pendaftaran terakhir sudah diumumkan (Diterima / Dipindahkan)
    else if (reg && reg.can_download_surat) {
        pillText = reg.is_dipindahkan ? 'Penetapan Dipindahkan' : 'Diterima Magang';
        pillClass = 'open';
        heading = `Selamat ${firstName}, Anda ditetapkan di ${reg.unit_nama}`;
        desc = `Pengumuman ${reg.periode_nama} telah dibuka. Lihat PIC Narahubung dan unduh Surat Pengantar.`;
        actionsHtml = `
            <a href="/status.html?id=${encodeURIComponent(reg.id)}" class="sp-btn-primary">Lihat Hasil &amp; Unduh Surat</a>
        `;
    }
    // 5. Ada periode dibuka tetapi khusus angkatan tertentu
    else if (per && !per.is_eligible_angkatan) {
        pillText = 'Khusus Angkatan Tertentu';
        pillClass = 'wait';
        heading = `Periode ${per.nama} khusus Angkatan ${per.angkatan_eligible_text || '-'}`;
        desc = 'Angkatan Anda belum masuk gelombang ini. Anda tetap dapat menyiapkan profil dan cek unit PLN.';
        actionsHtml = `
            <a href="/profil.html" class="sp-btn-primary">Siapkan Profil</a>
            <a href="/unit.html" class="sp-btn-secondary">Lihat Unit PLN</a>
        `;
    }
    // 6. Idle / antara gelombang (fresh) dengan riwayat lama
    else if (reg) {
        pillText = 'Belum Ada Periode Aktif';
        pillClass = 'neutral';
        heading = `Halo, ${firstName}. Belum ada periode baru dibuka.`;
        desc = `Riwayat terakhir: ${reg.periode_nama} di ${reg.unit_nama}.`;
        actionsHtml = `
            <a href="/status.html" class="sp-btn-primary">Lihat Riwayat</a>
            <a href="/profil.html" class="sp-btn-secondary">Perbarui Profil</a>
        `;
    }

    if (pillEl) {
        pillEl.className = `sp-status-pill ${pillClass}`;
        pillEl.textContent = pillText;
    }
    if (titleEl) titleEl.textContent = heading;
    if (descEl) descEl.textContent = desc;
    if (actionsEl) actionsEl.innerHTML = actionsHtml;
}

function renderProfileChecklist(kel) {
    if (!kel) return;
    const pct = kel.percent || 0;
    const pctEl = document.getElementById('dash-profil-pct');
    const fillEl = document.getElementById('dash-profil-fill');
    const subEl = document.getElementById('dash-profil-sub');
    const listEl = document.getElementById('dash-profil-checklist');
    const portoEl = document.getElementById('dash-porto-note');
    const btnProfil = document.getElementById('dash-btn-profil');
    const mobileSumEl = document.getElementById('dash-profil-mobile-summary');
    const toggleBtn = document.getElementById('btn-toggle-checklist');

    if (pctEl) {
        pctEl.textContent = `${pct}% (${kel.filled_count}/${kel.total_required})`;
        pctEl.className = `sp-status-pill tabular-nums ${kel.is_complete ? 'open' : 'wait'}`;
    }
    if (fillEl) fillEl.style.width = `${pct}%`;
    if (subEl) {
        subEl.textContent = kel.is_complete
            ? 'Semua data wajib sudah lengkap untuk auto-fill pendaftaran.'
            : 'Lengkapi data yang belum tercentang agar otomatis terisi saat mendaftar.';
    }
    if (btnProfil) {
        btnProfil.textContent = kel.is_complete ? 'Perbarui Profil' : 'Lengkapi Profil';
    }
    if (listEl && Array.isArray(kel.items)) {
        listEl.innerHTML = kel.items.map((it) => `
            <li class="sp-check-item">
                <span class="sp-check-mark ${it.done ? 'done' : 'todo'}" aria-hidden="true">${it.done ? '&#10003;' : '&bull;'}</span>
                <span>${escapeHtml(it.label)}</span>
            </li>
        `).join('');

        const missingItems = kel.items.filter((it) => !it.done).map((it) => it.label);
        if (mobileSumEl) {
            if (missingItems.length === 0) {
                mobileSumEl.textContent = 'Semua data wajib siap dipakai otomatis saat mendaftar.';
            } else {
                const preview = missingItems.slice(0, 3).join(', ');
                const rest = missingItems.length > 3 ? ` +${missingItems.length - 3} lainnya` : '';
                mobileSumEl.textContent = `Belum diisi: ${preview}${rest}.`;
            }
        }
        if (toggleBtn) {
            toggleBtn.textContent = `Lihat rincian (${kel.items.length} item)`;
            if (!toggleBtn.dataset.bound) {
                toggleBtn.dataset.bound = '1';
                toggleBtn.addEventListener('click', () => {
                    const expanded = toggleBtn.getAttribute('aria-expanded') === 'true';
                    toggleBtn.setAttribute('aria-expanded', String(!expanded));
                    listEl.classList.toggle('is-open', !expanded);
                    toggleBtn.textContent = !expanded
                        ? 'Sembunyikan rincian'
                        : `Lihat rincian (${kel.items.length} item)`;
                });
            }
        }
    }
    if (portoEl) {
        portoEl.textContent = kel.porto_filled
            ? 'Portofolio (Opsional): Tautan sudah tersimpan.'
            : 'Portofolio bersifat opsional di Profil.';
    }
}

function renderRecentNotifications(notif) {
    const subEl = document.getElementById('dash-notif-sub');
    const listEl = document.getElementById('dash-notif-list');
    if (!listEl) return;

    const unread = notif?.unread_count || 0;
    const recent = notif?.recent || [];

    if (subEl) {
        subEl.textContent = unread > 0
            ? `${unread} pemberitahuan belum dibaca.`
            : 'Semua pemberitahuan sudah dibaca.';
    }

    if (!recent.length) {
        listEl.innerHTML = `
            <div style="padding: 20px 14px; text-align: center; border: 1px dashed #CBD5E1; border-radius: 12px; color: #475569; font-size: 0.84rem;">
                Belum ada pemberitahuan masuk. Pengumuman resmi BLKA dan pembaruan status seleksi Anda akan tampil di sini.
            </div>
        `;
        return;
    }

    listEl.innerHTML = recent.map((item) => `
        <a href="/notifikasi.html?focus=${encodeURIComponent(item.id)}" class="sp-recent-notif-item ${item.is_read ? '' : 'unread'}">
            <div class="sp-recent-notif-top">
                <span class="notif-cat-pill cat-${escapeHtml(item.kategori)}">${escapeHtml(item.kategori_label)}</span>
                <span class="tabular-nums">${escapeHtml(formatDateWib(item.waktu_tayang))}</span>
            </div>
            <div class="sp-recent-notif-title">${escapeHtml(item.judul)}</div>
            <div class="sp-recent-notif-snip">${escapeHtml(item.ringkasan)}</div>
        </a>
    `).join('');
}

function renderDocuments(dok) {
    if (!dok) return;
    if (dok.pedoman) {
        const p = dok.pedoman;
        const setTxt = (id, v) => { const e = document.getElementById(id); if (e && v) e.textContent = v; };
        setTxt('dash-pedoman-title', p.judul);
        setTxt('dash-pedoman-badge', p.badge);
        setTxt('dash-pedoman-desc', p.deskripsi);
        const link = document.getElementById('dash-pedoman-link');
        if (link) {
            link.href = p.download_url || '#';
            link.textContent = p.btn_text || 'Buka Pedoman';
        }
    }
    if (dok.logbook) {
        const l = dok.logbook;
        const setTxt = (id, v) => { const e = document.getElementById(id); if (e && v) e.textContent = v; };
        setTxt('dash-logbook-title', l.judul);
        setTxt('dash-logbook-badge', l.badge);
        setTxt('dash-logbook-desc', l.deskripsi);
        const link = document.getElementById('dash-logbook-link');
        if (link) {
            link.href = l.download_url || '#';
            link.textContent = l.btn_text || 'Buka Log Book';
        }
    }
}

async function loadDashboard() {
    const stateBox = document.getElementById('dash-state-box');
    const contentEl = document.getElementById('dash-content');

    try {
        const res = await fetch('/api/mahasiswa/dashboard.php', {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
        });

        if (res.status === 401) {
            window.location.replace('/login.html?return_to=/dashboard.html');
            return;
        }

        const data = await res.json();
        if (!res.ok || !data.ok) {
            if (stateBox) {
                stateBox.innerHTML = `
                    <p style="margin: 0 0 6px; font-weight: 700; color: #991B1B;">Gagal Memuat Dashboard</p>
                    <p style="margin: 0 0 14px; font-size: 0.86rem; color: #475569;">${escapeHtml(data.error || 'Terjadi kesalahan saat mengambil data.')}</p>
                    <button type="button" class="sp-btn-secondary" id="btn-dash-retry">Muat Ulang</button>
                `;
                document.getElementById('btn-dash-retry')?.addEventListener('click', loadDashboard);
            }
            return;
        }

        if (window.StudentShell && data.user) {
            window.StudentShell.setProfile(data.user);
        }
        if (window.StudentShell && data.notifikasi) {
            window.StudentShell.refreshNotif({ unread_count: data.notifikasi.unread_count });
        }

        renderStepper(data.stepper, data.show_stepper === true);
        renderHeroStatus(data);
        renderProfileChecklist(data.kelengkapan);
        renderRecentNotifications(data.notifikasi);
        renderDocuments(data.dokumen);

        if (stateBox) stateBox.classList.add('hidden');
        if (contentEl) contentEl.classList.remove('hidden');
    } catch (_) {
        if (stateBox) {
            stateBox.innerHTML = `
                <p style="margin: 0 0 6px; font-weight: 700; color: #991B1B;">Koneksi Terputus</p>
                <p style="margin: 0 0 14px; font-size: 0.86rem; color: #475569;">Periksa jaringan internet Anda lalu muat ulang halaman.</p>
                <button type="button" class="sp-btn-secondary" id="btn-dash-retry">Muat Ulang</button>
            `;
            document.getElementById('btn-dash-retry')?.addEventListener('click', loadDashboard);
        }
    }
}

loadDashboard();
