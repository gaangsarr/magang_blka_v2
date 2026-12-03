# INTERN ITPLN: Sistem Informasi Pendaftaran dan Penempatan Magang

Platform administrasi pendaftaran, seleksi, penempatan, pemindahan unit, dan penerbitan surat magang mahasiswa **Institut Teknologi PLN (BLKA)** bersama **PT PLN (Persero)**, Subholding, Anak Perusahaan, Unit Induk, Unit Pelaksana, dan Unit Layanan di seluruh Indonesia.

[![PHP](https://img.shields.io/badge/PHP-8.1%20%7C%208.2%20%7C%208.3-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![Database](https://img.shields.io/badge/MySQL-8.0%2B%20%7C%20MariaDB%2010.5%2B-4479A1?style=flat-square&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Web Server](https://img.shields.io/badge/Nginx%20%7C%20Apache-2.4%2B-009639?style=flat-square&logo=nginx&logoColor=white)](https://nginx.org/)
[![SSO](https://img.shields.io/badge/SSO-Microsoft%20Entra%20ID-0078D4?style=flat-square&logo=microsoftazure&logoColor=white)](https://portal.azure.com/)
[![Architecture](https://img.shields.io/badge/Architecture-Decoupled%20REST%20API-orange?style=flat-square)](#arsitektur-sistem-dan-tech-stack)
[![License](https://img.shields.io/badge/License-Proprietary%20ITPLN-red?style=flat-square)](#lisensi-dan-kepemilikan)

---

## Daftar Isi

1. [Tentang Sistem](#tentang-sistem)
2. [Arsitektur Sistem dan Tech Stack](#arsitektur-sistem-dan-tech-stack)
3. [Matriks Peran dan Hak Akses (RBAC)](#matriks-peran-dan-hak-akses-rbac)
4. [Fitur Berdasarkan Peran dan Portal](#fitur-berdasarkan-peran-dan-portal)
5. [Alur Bisnis Utama](#alur-bisnis-utama)
6. [Struktur Direktori Proyek](#struktur-direktori-proyek)
7. [Instalasi dan Setup Lokal](#instalasi-dan-setup-lokal)
8. [Database, Migrasi Phinx, dan Seeder](#database-migrasi-phinx-dan-seeder)
9. [Background Worker, Cron Job, dan Packaging Rilis](#background-worker-cron-job-dan-packaging-rilis)
10. [Konfigurasi Environment (.env)](#konfigurasi-environment-env)
11. [Deployment Produksi dan Security Hardening](#deployment-produksi-dan-security-hardening)
12. [Dokumentasi Pendukung](#dokumentasi-pendukung)
13. [Lisensi dan Kepemilikan](#lisensi-dan-kepemilikan)

---

## Tentang Sistem

INTERN ITPLN (v2) mengelola siklus magang mahasiswa ITPLN dari pembukaan periode, penguncian kuota, seleksi oleh unit PLN, penetapan akhir oleh BLKA, hingga pengunduhan surat pengantar oleh mahasiswa.

Masalah operasional yang ditangani sistem ini:
- Menggantikan formulir dan spreadsheet terpisah yang rawan duplikasi pendaftar dan salah hitung kuota.
- Mencegah perebutan kuota (*race condition*) saat pendaftaran dibuka dengan mekanisme reservasi berbasis penguncian baris database (`SELECT ... FOR UPDATE`), baik untuk kuota gabungan (`keseluruhan`) maupun kuota per program studi (`breakdown`).
- Memastikan hanya mahasiswa aktif ITPLN yang dapat mendaftar melalui login SSO Microsoft Entra ID (`@itpln.ac.id`) dengan parsing NIM, angkatan, dan kode prodi secara otomatis.
- Memisahkan operasional 5 peran dalam 4 portal web: Mahasiswa, Admin Perusahaan (Unit PLN), Admin Prodi, Admin BLKA, dan Super Admin.
- Menghasilkan dua dokumen resmi secara otomatis: Surat Penempatan ke unit PLN (`.docx`) dan Surat Pengantar kolektif per unit bertanda tangan digital (`.pdf`).

---

## Arsitektur Sistem dan Tech Stack

Aplikasi memisahkan antarmuka statis (`public/`) dari endpoint REST API (`api/`) dan logika bisnis (`src/`). Frontend tidak membutuhkan Node.js atau proses kompilasi.

```text
┌─────────────────────────────────────────────────────────────────────────────┐
│                             CLIENT / BROWSER                                │
│   4 Portal: Mahasiswa & Publik | Admin BLKA/Super | Mitra PLN | Admin Prodi │
└──────────────────────────────────────┬──────────────────────────────────────┘
                                       │ HTTPS / REST JSON
┌──────────────────────────────────────▼──────────────────────────────────────┐
│                   NGINX / APACHE (.htaccess) / router.php                   │
│   - Menyajikan file statis dari /public/                                    │
│   - Meneruskan /api/*.php ke PHP-FPM                                        │
│   - Memblokir akses publik ke .env, /src, /vendor, /storage, /docs, dll.    │
└───────────────────┬───────────────────────────────────────┬─────────────────┘
                    │ Static Assets                         │ PHP-FPM
┌───────────────────▼───────────────┐     ┌─────────────────▼─────────────────┐
│         FRONTEND STATIS           │     │          BACKEND PHP 8.1+         │
│  - Vanilla HTML5, CSS3, ES6+ JS   │     │  - PSR-4 Namespace App\ (src/)    │
│  - Design tokens di DESIGN.md     │     │  - Sesi Native, RBAC, CSRF Token  │
│  - Leaflet 1.9.4 + OSM/Nominatim  │     │  - PhpSpreadsheet, Dompdf,        │
│  - Zero build step (tanpa Node)   │     │    ZipArchive OpenXML, PHPMailer  │
└───────────────────────────────────┘     └─────────────────┬─────────────────┘
                                                            │ PDO MySQL
┌───────────────────────────────────────────────────────────▼─────────────────┐
│                     MYSQL 8.0+ / MARIADB 10.5+ (InnoDB)                     │
│   - 24 Tabel Aplikasi | Charset utf8mb4_unicode_ci                          │
│   - 45 Skrip Migrasi Terversi (Phinx 0.16)                                  │
│   - Background Worker 1 Menit (scripts/worker.php)                          │
└─────────────────────────────────────────────────────────────────────────────┘
```

### Rincian Teknologi

| Komponen | Teknologi | Keterangan |
| :--- | :--- | :--- |
| Backend Runtime | PHP 8.1+ (terkunci platform `8.1.0` di `composer.json`, kompatibel 8.2 dan 8.3) | Eksekusi FastCGI tanpa dependensi framework besar |
| Pola Arsitektur | PSR-4 (`App\` di `src/`) + REST endpoint per berkas (`api/`) | Pemisahan jelas antara helper transaksi, model, generator dokumen, dan controller API |
| Database | MySQL 8.0+ atau MariaDB 10.5+ (InnoDB, `utf8mb4_unicode_ci`) | Mendukung transaksi ACID, `FOR UPDATE` row locking, dan recursive CTE untuk hierarki unit |
| Migrasi dan Seeder | `robmorgan/phinx` `^0.16` | 45 file migrasi skema dan seeder master data |
| Autentikasi Mahasiswa | Microsoft Azure Entra ID (OAuth 2.0 + Graph API `/v1.0/me`) | SSO langsung ke tenant ITPLN (`@itpln.ac.id`) tanpa layanan pihak ketiga |
| Autentikasi Admin | PHP Native Session + Password Hash (`PASSWORD_BCRYPT`) + SSO Auto-Upgrade | Dilengkapi token CSRF (`X-CSRF-Token`), `force_password_change`, dan tabel `rate_limits` |
| Frontend UI | Vanilla HTML5, CSS3, ES6+ JS (`fetch`), Leaflet 1.9.4 | Mengacu ke sistem desain `DESIGN.md`, tanpa build tools |
| Export Data | `phpoffice/phpspreadsheet` `^3.0` | Export Excel (`.xlsx`) dan arsip berkas (`.zip`), dengan fallback CSV di beberapa endpoint |
| Generator Surat | `ZipArchive` OpenXML (DOCX) + `dompdf/dompdf` `^3.1` (PDF) | `SuratGenerator` (`.docx` dari `docs/Contoh Surat.docx`) dan `SuratPengantarGenerator` (`.pdf` + TTD). `phpoffice/phpword` `^1.4` juga tersedia di `composer.json` |
| Notifikasi Email | `phpmailer/phpmailer` `^7.1` + tabel `email_queue` | Pengiriman SMTP asinkron bertahap melalui cron worker (10 email per menit) |
| Konfigurasi & Testing | `vlucas/phpdotenv` `^5.6`, `phpunit/phpunit` `^10.0` (dev) | Pemisahan konfigurasi sensitif ke `.env` |

---

## Matriks Peran dan Hak Akses (RBAC)

Sistem membagi otoritas ke dalam 5 peran pengguna ditambah akses portal publik berbasis token.

| Modul / Fitur | Publik | Mahasiswa | Admin Prodi | Admin Perusahaan | Admin BLKA | Super Admin |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| Landing page, FAQ, Pedoman Magang & Logbook | Ya | Ya | Ya | Ya | Ya | Ya |
| Rekap penempatan publik (`/penempatan.html?token=...`) | Ya | Ya | Ya | Ya | Ya | Ya |
| Login SSO kampus (`@itpln.ac.id`) | - | Ya | - | - | Ya | Ya |
| Login username/email + password (`/admin/login.html`) | - | - | Ya | Ya | Ya | Ya |
| Wizard pendaftaran 5 langkah, draft cloud, war kuota | - | Ya | - | - | - | - |
| Daftar ulang jika ditolak saat periode masih dibuka | - | Ya | - | - | - | - |
| Tracking status, info PIC unit, unduh Surat Pengantar PDF | - | Ya | - | - | - | - |
| Monitoring dashboard, mahasiswa, formasi, peminatan prodi sendiri | - | - | Ya | - | - | Ya |
| Export Excel data pendaftar prodi sendiri | - | - | Ya | - | - | Ya |
| Atur kuota (`keseluruhan`/`breakdown`) & profil PIC unit sendiri | - | - | - | Ya | Ya | Ya |
| Seleksi pelamar unit sendiri (individu/bulk) & export roster/ZIP | - | - | - | Ya | Ya | Ya |
| Ajukan & setujui/tolak pemindahan peserta antar unit | - | - | - | Ya | Ya | Ya |
| Intervensi pemindahan & *force relocate* (`force_blka`) | - | - | - | - | Ya | Ya |
| Kelola periode, jam batas WIB, syarat dokumen & durasi (1/3/4/5 bln) | - | - | - | - | Ya | Ya |
| Kelola master 6 level entitas PLN, jurusan, peminatan, PIC narahubung | - | - | - | - | Ya | Ya |
| Penetapan akhir & buka/tutup pengumuman hasil (`pengumuman_dibuka`) | - | - | - | - | Ya | Ya |
| Generator Surat Penempatan (`.docx`) & Surat Pengantar (`.pdf` + TTD) | - | - | - | - | Ya | Ya |
| Histori lintas periode & rekapitulasi nasional | - | - | - | - | Ya | Ya |
| Unggah file Pedoman Magang & Logbook landing page | - | - | - | - | Ya | Ya |
| Kelola akun Admin BLKA, Admin Perusahaan (batch), & Admin Prodi | - | - | - | - | - | Ya |
| Toggle notifikasi email global & ubah password Super Admin | - | - | - | - | - | Ya |

---

## Fitur Berdasarkan Peran dan Portal

### 1. Super Admin (`/admin/`)
- Mengelola akun Admin BLKA dan Super Admin (`/admin/kelola-admin.html`) melalui penunjukan dari `mahasiswa_id` maupun email `@itpln.ac.id` (login via SSO yang otomatis menaikkan sesi menjadi admin).
- Membuat akun Admin Perusahaan secara massal (*batch* atau sekaligus) maupun satuan untuk 1.283 entitas PLN, lengkap dengan reset password, reset data PIC, toggle aktif, serta export kredensial Excel dan versi cetak.
- Membuat akun Admin Prodi secara otomatis untuk seluruh 14 program studi ITPLN menggunakan `ProdiCredentialsHelper`, lengkap dengan reset password (default/custom) dan export kredensial.
- Mengatur toggle notifikasi email global (`email_notifikasi_submit`, `email_notifikasi_penolakan`, `email_notifikasi_pengumuman`) dan mengganti password lokal di `/admin/pengaturan.html`.

### 2. Admin BLKA (`/admin/`)
- **Manajemen Periode** (`/admin/periode.html`): membuat dan mengelola periode dengan status `draft`, `persiapan`, `dibuka`, `ditutup`, dan `diarsipkan`; mengatur `tanggal_mulai`, `tanggal_selesai`, `jam_selesai` (WIB), `angkatan_eligible`, skema durasi aktif (`1`, `3`, `4`, `5` bulan), serta syarat wajib dokumen (`transkrip`, `cv`, `porto`, `linkedin`). Mendukung salin konfigurasi kuota dari periode sebelumnya.
- **Master Data & Hierarki PLN 6 Tingkat**: CRUD terpisah di `/admin/holding.html`, `subholding.html`, `anak-perusahaan.html`, `unit-induk.html`, `unit-pelaksana.html`, dan `unit-layanan.html`, plus master `jurusan.html` (termasuk jenjang D3/S1), `peminatan.html` (terhubung ke jurusan melalui `peminatan_jurusan`), dan `pic-narahubung.html` (pewarisan PIC otomatis ke unit turunan).
- **Manajemen Kuota & Penetapan**: mengatur kuota unit (`/admin/unit.html`) mode `keseluruhan` atau `breakdown` per prodi; memantau seluruh pelamar (`/admin/pendaftar.html`), menetapkan status individu/bulk dan *force relocate* (`/admin/penetapan.html`), mengintervensi pengajuan transfer (`/admin/pemindahan.html`), serta membuka/menutup `pengumuman_dibuka`.
- **Dua Generator Surat Resmi**:
  - `/admin/hasilkan-surat.html`: konfigurasi dan unduh **Surat Penempatan (`.docx` / `.zip`)** serta salin tautan publik `/penempatan.html?token=...`.
  - `/admin/surat-mahasiswa.html`: konfigurasi nomor pokok, unggah gambar tanda tangan digital (PNG/JPG/WEBP), serta unduh **Surat Pengantar Kolektif per Unit (`.pdf` / `.zip`)**.
- **Pengaturan Dokumen Publik & Histori**: mengatur batas `min_ipk_5bulan` dan `min_sks_5bulan`, mengunggah berkas Pedoman Magang PDF dan Logbook DOCX untuk halaman depan (`/admin/pengaturan.html`), serta memantau histori antar periode (`/admin/histori.html`, `histori-detail.html`).

### 3. Admin Perusahaan / Mitra Unit PLN (`/perusahaan/`)
Portal Single Page Application (SPA) yang mengikuti alur 3 fase sesuai `DESIGN.md`:
- **Onboarding Login Pertama**: memaksa penggantian password awal dan pengisian data PIC unit melalui modal *force reset* (`first_login_reset.php`).
- **Fase 1, Setup Kuota dan Profil**: memilih mode kuota (`keseluruhan` atau `breakdown` per prodi), menentukan daftar prodi dan peminatan, serta melengkapi alamat, koordinat, dan kontak PIC. Saat periode sudah berstatus `dibuka`, sistem menerapkan kunci *additive-only* (hanya boleh menambah kuota, prodi, atau peminatan; tidak boleh mengurangi atau menghapus).
- **Fase 2, Verifikasi, Seleksi, dan Pemindahan**: memeriksa profil dan tautan berkas pelamar di side drawer tanpa meninggalkan tabel, mengubah status secara satuan maupun massal (`diterima` / `ditolak`), mengajukan pemindahan peserta ke unit PLN lain menggunakan rekomendasi jarak Haversine dan kecocokan prodi/peminatan (`unit_picker.js`), serta menyetujui atau menolak transfer masuk dari unit lain.
- **Fase 3, Finalisasi dan Roster**: melihat daftar final mahasiswa diterima pada unitnya dan mengunduh rekap `.xlsx` atau paket `.zip` berisi Excel dan berkas lokal pelamar.

### 4. Admin Prodi (`/admin/prodi/`)
Portal SPA *read-only* yang terisolasi pada `jurusan_id` masing-masing Program Studi:
- Dashboard KPI prodi (total pendaftar, diterima, diproses, ditolak, dipindahkan), rincian berdasarkan durasi program, unit PLN terbanyak, dan pendaftar terbaru.
- Tabel monitoring mahasiswa prodi dengan pencarian, filter status dan program, modal detail mahasiswa beserta tautan berkas, serta export Excel (`.xlsx`) / CSV.
- Daftar formasi unit PLN yang membuka kuota untuk prodi tersebut dan daftar peminatan terkait.
- Modal ganti password (wajib pada login pertama bila `force_password_change = 1`).

### 5. Mahasiswa ITPLN (`/login.html`, `/daftar.html`, `/status.html`)
- **Login SSO Microsoft 365**: satu klik menggunakan akun `@itpln.ac.id`; nama, NIM, angkatan, dan jurusan terisi otomatis.
- **Wizard Pendaftaran 5 Langkah**:
  1. Pilih durasi magang (`1`, `3`, `4`, atau `5` bulan sesuai periode aktif) dengan validasi `angkatan_eligible`.
  2. Lengkapi data diri, IPK, SKS, maksimal 3 peminatan sesuai prodi, serta tautan berkas publik (Transkrip, CV, Portofolio via Google Drive/OneDrive sesuai syarat periode, dan tautan profil LinkedIn).
  3. Pilih domisili 4 tingkat (provinsi hingga kelurahan via `/api/wilayah.php`) dan titik lokasi di peta Leaflet/OpenStreetMap (pencarian alamat via Nominatim).
  4. Pilih unit PLN yang telah diurutkan berdasarkan ketersediaan kuota, jarak Haversine terdekat, dan kecocokan peminatan (auto-refresh setiap 10 detik), lalu kunci slot kuota.
  5. Tinjau ringkasan pendaftaran dengan *countdown timer* reservasi dan klik submit final (atau batalkan reservasi untuk memilih unit lain).
- **Draft Lintas Perangkat**: isian formulir tersimpan otomatis di browser dan disinkronkan ke database (`/api/mahasiswa/draft.php`) sehingga mahasiswa dapat melanjutkan dari perangkat lain, termasuk langsung kembali ke Langkah 5 jika reservasi masih aktif.
- **Daftar Ulang Pasca-Penolakan**: jika status pendaftaran ditolak saat periode masih `dibuka`, mahasiswa dapat mendaftar ulang ke unit lain; unit yang menolak sebelumnya diblokir melalui catatan `pendaftaran_histori_penolakan`.
- **Tracking Status dan Unduh Surat Pengantar**: memantau riwayat pendaftaran di `/status.html`, melihat kontak PIC Narahubung unit tujuan setelah pengumuman dibuka, dan mengunduh Surat Pengantar PDF resmi langsung dari portal.

---

## Alur Bisnis Utama

### Alur 1: Autentikasi SSO Microsoft Entra ID dan Auto-Upgrade Admin

```text
Mahasiswa / Staf ITPLN        Browser            INTERN Backend            Microsoft Entra ID
          │                      │                      │                          │
          │── Klik Login SSO ───►│                      │                          │
          │                      │── GET login.php ────►│                          │
          │                      │◄── Redirect + State ─│ (Simpan oauth_state)     │
          │                      │                                                 │
          │                      │─────────── Login akun @itpln.ac.id ────────────►│
          │                      │◄────────── Callback ?code=...&state=... ────────│
          │                      │                                                 │
          │                      │── GET callback.php ─►│                          │
          │                      │                      │── Tukar code -> token ──►│
          │                      │                      │── GET Graph /v1.0/me ───►│
          │                      │                      │◄── id, displayName, mail │
          │                      │                      │                          │
          │                      │                      │── Cek tabel admin aktif  │
          │                      │                      │   (email / mahasiswa_id) │
          │                      │                      │── Jika mahasiswa: parse  │
          │                      │                      │   NIM -> angkatan, prodi │
          │                      │◄── Set Session PHP ──│ (HttpOnly, SameSite=Lax) │
          │◄── Redirect Portal ──│ (/daftar, /status, atau /admin)                 │
```

### Alur 2: War Kuota dan Concurrency Locking (`keseluruhan` vs `breakdown`)

```text
Mahasiswa Memilih Unit (POST /api/mahasiswa/reservasi.php)
                        │
                        ▼
Mulai Transaksi Database (Database::transaction)
  1. Jalankan ReservasiHelper::cleanupExpired($pdo)
  2. Batalkan reservasi 'ditahan' lama milik mahasiswa yang sama (jika ada)
  3. Kunci baris unit_pelaksana_periode (SELECT ... FOR UPDATE)
     dan unit_periode_jurusan untuk jurusan mahasiswa (FOR UPDATE)
  4. Validasi periode 'dibuka', belum lewat jam_selesai, angkatan_eligible,
     dan unit belum pernah menolak mahasiswa di periode ini
                        │
          ┌─────────────┴─────────────┐
          ▼                           ▼
  [Kuota UPP > 0 dan          [Kuota habis / prodi
   jika breakdown: UPJ > 0]    tidak sesuai]
          │                           │
          │                           └──► Rollback -> HTTP 409 / 400
          ▼
  Kurangi kuota_tersisa (-1) di UPP (dan UPJ jika breakdown)
  Insert reservasi (status = 'ditahan', expired_at = NOW + RESERVATION_MINUTES)
  Commit Transaksi -> Mahasiswa memegang slot aman + timer hitung mundur
```

### Alur 3: Seleksi, Pemindahan Antar Unit, dan Penetapan

1. Pelamar masuk ke antrean unit dengan status `diajukan`.
2. Admin Perusahaan memverifikasi berkas dan mengubah status menjadi `diterima` atau `ditolak` (kuota dikembalikan +1 dan email penolakan diantrekan ke `email_queue`).
3. Jika pelamar direkomendasikan ke unit lain, Admin Perusahaan mengajukan pemindahan (`pemindahan_peserta.status_approval = 'menunggu_approval'`). Kuota unit tujuan langsung dipotong sementara kuota unit asal tetap ditahan sampai unit tujuan menyetujui (status pelamar menjadi `diajukan` di unit tujuan dan kuota asal dibebaskan) atau menolak (pelamar kembali ke unit asal dan kuota tujuan dikembalikan).
4. Admin BLKA dapat melakukan *force relocate* (`force_blka`) atau mengintervensi pengajuan pemindahan yang masih menunggu.
5. Setelah nomor pokok Surat Pengantar diisi, Admin BLKA membuka `pengumuman_dibuka`. Sistem mengantrekan email pengumuman secara diferensial (`EmailQueue::pushPengumumanPeriode`) berdasarkan kolom snapshot status dan unit agar perubahan status saja yang menerima pembaruan email.

### Alur 4: Dua Mesin Generator Surat Resmi

| Jenis Dokumen | Kelas & Endpoint | Tabel Konfigurasi | Format & Isi |
| :--- | :--- | :--- | :--- |
| Surat Penempatan ke Unit PLN | `src/SuratGenerator.php` (`api/admin/surat/*`) | `konfigurasi_surat` | `.docx` (atau `.zip` seluruh unit) dari template `docs/Contoh Surat.docx`. Halaman 1 portrait surat dinas + tautan rekap publik (`penempatan.html?token=...`), halaman 2+ landscape tabel daftar mahasiswa. |
| Surat Pengantar Kolektif Unit | `src/SuratPengantarGenerator.php` (`api/admin/surat_pengantar/*` dan `api/mahasiswa/surat_pengantar/download.php`) | `konfigurasi_surat_pengantar` | `.pdf` A4 portrait via Dompdf dengan nomor `{nomor_pokok}.{urut_unit}{format_sufiks}/{bulan}/{tahun}`, gambar tanda tangan digital (`storage/signatures/`), dan tabel mahasiswa unit tersebut. Dapat diunduh mandiri oleh mahasiswa diterima pasca-pengumuman. |

---

## Struktur Direktori Proyek

```text
magang_blka/v2/
├── api/                                # Endpoint REST API Backend (100+ berkas)
│   ├── admin/                          # 65 endpoint Admin BLKA, Super Admin & Shared Download
│   │   ├── auth.php, logout.php, me.php, status.php
│   │   ├── dashboard.php, dashboard_export.php
│   │   ├── cv/, porto/, transkrip/     # Unduh / redirect berkas pendaftar (scoped per role)
│   │   ├── entitas/                    # CRUD 6 tingkat hierarki entitas PLN
│   │   ├── histori/                    # Rekap, detail, dan export histori lintas periode
│   │   ├── jurusan/                    # CRUD master program studi dan jenjang
│   │   ├── kelola/                     # Kelola akun BLKA, Perusahaan (batch/export), Prodi
│   │   ├── peminatan/                  # CRUD master peminatan dan pemetaan jurusan
│   │   ├── pemindahan/                 # Monitoring & intervensi transfer peserta
│   │   ├── pendaftar/                  # Daftar dan export Excel seluruh pendaftar
│   │   ├── penetapan/                  # Update satuan/bulk, toggle pengumuman, export
│   │   ├── pengaturan/                 # Setting global, upload pedoman/logbook, ganti password
│   │   ├── periode/                    # CRUD periode dan manajemen status
│   │   ├── pic_narahubung/             # CRUD PIC narahubung dan unit terhubung
│   │   ├── surat/                      # Config & generator DOCX Surat Penempatan
│   │   ├── surat_pengantar/            # Config, upload TTD & generator PDF Surat Pengantar
│   │   └── unit/                       # Daftar unit periode & update kuota
│   ├── auth/                           # Autentikasi Mahasiswa & SSO
│   │   ├── azure/                      # login.php, callback.php, mock.php (lokal)
│   │   ├── logout.php, status.php, verify.php
│   ├── jurusan/list.php                # Master jurusan aktif
│   ├── mahasiswa/                      # Transaksi pendaftaran mahasiswa
│   │   ├── profil.php, draft.php, reservasi.php, batal_reservasi.php
│   │   ├── submit.php, status_pendaftaran.php
│   │   ├── cv/, porto/, transkrip/     # Endpoint upload & download PDF (kompatibilitas)
│   │   └── surat_pengantar/download.php# Unduh Surat Pengantar PDF mandiri
│   ├── peminatan/list.php              # Daftar peminatan terfilter prodi
│   ├── pengaturan/public.php           # Ambang batas IPK/SKS program 5 bulan
│   ├── periode/aktif.php               # Metadata periode aktif, program, dan syarat dokumen
│   ├── perusahaan/                     # 13 endpoint Portal Admin Perusahaan
│   │   ├── auth/first_login_reset.php
│   │   ├── dashboard/summary.php
│   │   ├── kuota/                      # get.php, save.php
│   │   ├── pemindahan/                 # list.php, approval.php
│   │   ├── pendaftar/                  # list, update_status, bulk_update, export, unit_options
│   │   └── profil/                     # get.php, update.php
│   ├── prodi/                          # 6 endpoint Portal Admin Prodi
│   │   ├── dashboard.php
│   │   ├── mahasiswa/                  # list.php, detail.php, export.php
│   │   ├── peminatan/list.php
│   │   └── profil/change_password.php
│   ├── public/                         # Endpoint publik tanpa sesi
│   │   ├── dokumen.php                 # Pedoman Magang & Logbook landing page
│   │   ├── penempatan.php              # Rekap penempatan publik (berbasis token)
│   │   └── penempatan_export.php       # Export Excel rekap penempatan publik
│   ├── unit/list.php                   # Pencarian unit + jarak Haversine + kuota realtime
│   └── wilayah.php                     # Proxy wilayah Indonesia (cache 30 hari di /cache)
│
├── docs/                               # Panduan pengguna, deployment, template surat & data
├── migrations/                         # 45 file migrasi Phinx (20260717000001 - 20261019000046)
├── public/                             # Document root frontend statis
│   ├── admin/                          # Portal Admin BLKA & Super Admin (20 halaman MPA)
│   │   ├── prodi/index.html            # Portal SPA Admin Prodi
│   │   ├── hasilkan-surat.html         # Generator Surat Penempatan (DOCX)
│   │   ├── surat-mahasiswa.html        # Generator Surat Pengantar (PDF + TTD)
│   │   └── index, login, periode, unit, pendaftar, penetapan, pemindahan, ...
│   ├── perusahaan/index.html           # Portal SPA Admin Perusahaan (Mitra PLN)
│   ├── assets/                         # Gambar, font (micross.ttf), pedoman & logbook default
│   ├── css/                            # main.css, admin.css, perusahaan.css
│   ├── js/                             # auth.js, daftar.js, map.js, pdf-modal.js, admin/*, perusahaan/*
│   ├── index.html                      # Splash router berbasis status sesi
│   ├── login.html                      # Landing page publik + tombol Login SSO
│   ├── daftar.html                     # Wizard pendaftaran 5 langkah
│   ├── status.html                     # Tracking status pendaftaran & unduh Surat Pengantar
│   └── penempatan.html                 # Portal publik rekap penempatan berbasis token
│
├── scripts/                            # Skrip CLI, cron worker, backup & packaging BPTI
│   ├── worker.php                      # Cron worker master 1 menit (periode + reservasi + email)
│   ├── cleanup_reservasi.php           # Pembersihan reservasi kadaluarsa mandiri
│   ├── cron_close_periode.php          # Penutupan periode otomatis mandiri
│   ├── process_email_queue.php         # Pemroses antrean email SMTP (10 email/run)
│   ├── backup_db.sh                    # Auto-backup database gzip harian (retensi 14 hari)
│   ├── export_clean_sql.php            # Generator magang_clean_production.sql
│   ├── package_zip.php                 # Pembangun arsip INTERN_ITPLN_BPTI_RELEASE.zip
│   └── production_mysql_user.sql       # Contoh pembuatan user MySQL least privilege
│
├── seeds/                              # Seeder Phinx & master SQL (jurusan, entitas PLN, PIC)
├── src/                                # Core business logic (PSR-4 App\)
│   ├── Auth.php                        # Sesi native, RBAC, CSRF, rate limit, parsing NIM
│   ├── AzureAuth.php                   # Integrasi OAuth2 Microsoft Entra ID & Graph API
│   ├── Database.php                    # Singleton PDO MySQL & helper transaksi
│   ├── EmailQueue.php                  # Antrean & template email notifikasi
│   ├── Mailer.php                      # Wrapper PHPMailer SMTP
│   ├── Models/PicNarahubung.php        # CRUD & resolusi hierarki PIC narahubung
│   ├── PenetapanHelper.php             # Transaksi terima, tolak, dan pemindahan peserta
│   ├── PeriodeHelper.php               # Cek batas waktu WIB & penutupan periode otomatis
│   ├── ProdiCredentialsHelper.php      # Generator username & password default Admin Prodi
│   ├── ReservasiHelper.php             # Cleanup & pembatalan reservasi kuota
│   ├── SuratGenerator.php              # Generator DOCX Surat Penempatan & public_token
│   ├── SuratPengantarGenerator.php     # Generator PDF Surat Pengantar (Dompdf + TTD)
│   ├── SuratMahasiswaGenerator.php     # Generator PDF individual lama (tidak dipakai di API)
│   └── UserException.php               # Exception pesan aman untuk respons pengguna
│
├── storage/                            # Penyimpanan privat (wajib diblokir dari akses web)
│   ├── transkrip/, cv/, porto/         # Berkas upload mahasiswa (kompatibilitas lokal)
│   └── signatures/                     # Unggahan gambar tanda tangan Surat Pengantar
├── .env.example                        # Template konfigurasi environment
├── .htaccess                           # Aturan routing & security headers untuk Apache
├── composer.json                       # Dependensi PHP & autoload PSR-4
├── DESIGN.md                           # Spesifikasi sistem desain & token visual PLN
├── phinx.php                           # Konfigurasi migrasi Phinx
├── REQUIREMENTS.md                     # Spesifikasi server & dependensi produksi BPTI
├── router.php                          # Emulator routing untuk PHP built-in server lokal
└── seed.php                            # Skrip seeder dummy data pengembangan lokal
```

---

## Instalasi dan Setup Lokal

### 1. Prasyarat
- PHP 8.1, 8.2, atau 8.3 dengan ekstensi: `pdo_mysql`, `mbstring`, `openssl`, `curl`, `xml`/`dom`, `gd`, `zip`, `fileinfo`.
- Composer 2.x.
- MySQL 8.0+ atau MariaDB 10.5+.
- Git.

### 2. Kloning dan Pasang Dependensi
```bash
git clone https://github.com/gaangsarr/magang_blka_v2.git
cd magang_blka_v2
composer install
```

### 3. Konfigurasi `.env`
```bash
cp .env.example .env
```
Sesuaikan koneksi database dan mode lokal di `.env`:
```ini
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=magang_itpln_v2
DB_USER=root
DB_PASS=

APP_ENV=local
APP_URL=http://127.0.0.1:8000
APP_DEBUG=true
SESSION_KEY=isi_dengan_64_karakter_hex_acak
RESERVATION_MINUTES=5
MAX_PEMINATAN=3
```

### 4. Migrasi dan Seeder Database
Buat database kosong (misalnya `magang_itpln_v2` dengan collation `utf8mb4_unicode_ci`), lalu jalankan:
```bash
# Jalankan seluruh 45 skrip migrasi Phinx
vendor/bin/phinx migrate

# Isi master data awal (Admin default, 14 Jurusan, 7 Peminatan, 1.283 Entitas PLN)
vendor/bin/phinx seed:run

# Opsional: impor data PIC Narahubung dari docs/DATA PIC MAGANG.xlsx
php seeds/pic_narahubung_seeder.php
```
*Alternatif produksi*: impor langsung file `magang_clean_production.sql` hasil `php scripts/export_clean_sql.php`.

### 5. Jalankan Server Pengembangan Lokal
Gunakan `router.php` agar routing `/api/*` dan file statis `/public/*` berjalan seperti di Nginx/Apache:
```bash
php -S 127.0.0.1:8000 router.php
```

Akses portal di browser:
- Landing Page & Login Mahasiswa: `http://127.0.0.1:8000/login.html`
- Mock SSO Lokal (hanya aktif di `localhost` saat `APP_ENV=local`/`development`): `http://127.0.0.1:8000/api/auth/azure/mock.php`
- Wizard Pendaftaran Mahasiswa: `http://127.0.0.1:8000/daftar.html`
- Status Pendaftaran Mahasiswa: `http://127.0.0.1:8000/status.html`
- Login Admin (BLKA / Super Admin / Perusahaan / Prodi): `http://127.0.0.1:8000/admin/login.html`
- Portal Admin BLKA & Super Admin: `http://127.0.0.1:8000/admin/`
- Portal Admin Perusahaan: `http://127.0.0.1:8000/perusahaan/`
- Portal Admin Prodi: `http://127.0.0.1:8000/admin/prodi/`

---

## Database, Migrasi Phinx, dan Seeder

### Perintah Phinx
```bash
vendor/bin/phinx status                 # Cek status 45 migrasi
vendor/bin/phinx migrate                # Jalankan migrasi tertunda
vendor/bin/phinx rollback               # Batalkan migrasi terakhir
vendor/bin/phinx seed:run               # Jalankan seluruh seeder Phinx
vendor/bin/phinx seed:run -s AdminSeeder
```

### Daftar 24 Tabel Aplikasi

| Kelompok | Tabel | Fungsi Utama |
| :--- | :--- | :--- |
| Master & Akun (9) | `jurusan` | 14 program studi ITPLN, kode 2 digit NIM, dan jenjang (`D3`, `S1`, dll.) |
| | `mahasiswa` | Profil mahasiswa hasil SSO (`uid_firebase`, `email`, `nim`, `angkatan`, `jurusan_id`, `draft_data`) |
| | `admin` | Akun 4 peran admin (`super_admin`, `admin_blka`, `admin_perusahaan`, `admin_prodi`) |
| | `entitas_perusahaan` | 1.283 entitas PLN 6 tingkat (`holding` hingga `unit_layanan`), koordinat, `menerima_magang`, dan profil PIC inline |
| | `pic_narahubung` | PIC terpusat 1-to-1 per unit induk/subholding/holding (`area_hcbp`, `nama_pic`, `no_wa`) |
| | `peminatan` | Master bidang peminatan magang |
| | `peminatan_jurusan` | Pemetaan M2M peminatan terhadap program studi |
| | `unit_peminatan`, `unit_jurusan` | Template master peminatan dan prodi untuk setiap entitas PLN |
| Periode & Kuota (4) | `periode` | Siklus periode, batas `jam_selesai` WIB, status, `pengumuman_dibuka`, eligibilitas angkatan, durasi `1/3/4/5` bulan, syarat berkas |
| | `unit_pelaksana_periode` | Alokasi kuota unit per periode (`tipe_kuota`: `keseluruhan` atau `breakdown`) |
| | `unit_periode_jurusan` | Daftar prodi aktif per unit per periode serta kuota per prodi saat mode `breakdown` |
| | `unit_periode_peminatan` | Daftar peminatan aktif per unit per periode |
| Pendaftaran & Transfer (5) | `reservasi` | Penguncian kuota sementara (`ditahan`, `dikonfirmasi`, `kadaluarsa`, `dibatalkan`), `expired_at`, `jurusan_id`, `draft_data` |
| | `pendaftaran` | Data pendaftaran tetap, berkas (`transkrip_path`, `cv_path`, `porto_path`, `linkedin_link`), status seleksi, relokasi, dan snapshot email |
| | `pendaftaran_peminatan` | Pilihan peminatan peserta (maksimal 3) |
| | `pendaftaran_histori_penolakan` | Riwayat penolakan pada periode berjalan untuk memblokir pemilihan ulang unit penolak |
| | `pemindahan_peserta` | Pengajuan, persetujuan, penolakan, dan intervensi `force_blka` transfer antar unit |
| Surat, Email & Sistem (6) | `konfigurasi_surat` | Konfigurasi Surat Penempatan (`.docx`) dan `public_token` portal penempatan publik |
| | `konfigurasi_surat_pengantar` | Konfigurasi Surat Pengantar (`.pdf`), `nomor_pokok`, NIP pejabat, dan `ttd_image_path` |
| | `email_queue` | Antrean email asinkron (`pending`, `processing`, `sent`, `failed`, retry hingga 3x) |
| | `pengaturan` | Key-value global: batas IPK/SKS 5 bulan, 3 toggle email notifikasi, dan 16 konfigurasi kartu Pedoman & Logbook |
| | `log_aktivitas` | Audit trail aksi penting admin dan cron job |
| | `rate_limits` | Pencatatan rate limiting berbasis IP dan hash identitas (`xxh3`) |

### Seeder Default (`seeds/`)
- `AdminSeeder.php`: membuat akun Super Admin awal `admin@blka.itpln.ac.id` (password awal `admin123`, wajib diganti di produksi).
- `JurusanSeeder.php` + `jurusan.sql`: mengisi 14 program studi ITPLN.
- `PeminatanSeeder.php`: mengisi 7 peminatan awal.
- `EntitasPerusahaanSeeder.php` + `entitas_perusahaan.sql`: mengisi 1.283 entitas PLN dari Holding hingga Unit Layanan.
- `pic_narahubung_seeder.php`: skrip CLI mandiri untuk menyinkronkan data PIC dari `docs/DATA PIC MAGANG.xlsx`.

---

## Background Worker, Cron Job, dan Packaging Rilis

### 1. Cron Job Produksi
Sistem menyediakan satu skrip terpadu `scripts/worker.php` yang menggabungkan penutupan periode otomatis, pembersihan reservasi kadaluarsa, dan pengiriman antrean email (10 email per siklus dengan jeda 2 detik per email).

Tambahkan di `crontab -u www-data -e`:
```cron
# Worker terpadu setiap 1 menit (tutup periode + cleanup reservasi + kirim email queue)
* * * * * /usr/bin/php /var/www/magang_blka/v2/scripts/worker.php >> /var/www/magang_blka/v2/logs/worker.log 2>&1

# Backup database harian pukul 02:00 WIB (retensi otomatis 14 hari)
0 2 * * * /bin/bash /var/www/magang_blka/v2/scripts/backup_db.sh >> /var/www/magang_blka/v2/logs/cron_backup.log 2>&1
```
Jika ingin menjalankan tugas secara terpisah, skrip individual tersedia di `scripts/cron_close_periode.php`, `scripts/cleanup_reservasi.php`, dan `scripts/process_email_queue.php`.

### 2. Packaging Rilis untuk Server BPTI
```bash
# 1. Buat dump SQL produksi steril (tanpa data pendaftar uji coba, menyisakan master data & akun BLKA resmi)
php scripts/export_clean_sql.php

# 2. Kemas arsip rilis lengkap (kode, vendor/, magang_clean_production.sql, dan README_DEPLOY_BPTI.txt)
php scripts/package_zip.php
```
Output dihasilkan di root proyek: `magang_clean_production.sql` dan `INTERN_ITPLN_BPTI_RELEASE.zip`.

---

## Konfigurasi Environment (.env)

Daftar lengkap variabel environment berdasarkan `.env.example` dan implementasi `src/`:

| Variabel | Contoh Nilai | Keterangan |
| :--- | :--- | :--- |
| `DB_HOST` | `127.0.0.1` | Host server MySQL / MariaDB |
| `DB_PORT` | `3306` | Port koneksi database |
| `DB_NAME` | `magang_itpln_v2` | Nama database aplikasi |
| `DB_USER` | `app_magang` | User runtime aplikasi (disarankan hak DML saja: `SELECT, INSERT, UPDATE, DELETE`) |
| `DB_PASS` | `password_kuat` | Password user database runtime |
| `DB_MIGRATION_USER` | *(opsional)* | User khusus migrasi Phinx (DDL). Jika kosong, otomatis memakai `DB_USER` |
| `DB_MIGRATION_PASS` | *(opsional)* | Password user migrasi Phinx |
| `AZURE_TENANT_ID` | `7b388d18-1900-418c-...` | Tenant ID Microsoft Entra ID ITPLN |
| `AZURE_CLIENT_ID` | `xxxxxxxx-xxxx-...` | Application (Client) ID dari Azure App Registration |
| `AZURE_CLIENT_SECRET` | `xxxxxxxxxxxxxxxx` | Client Secret aktif dari Azure Portal |
| `AZURE_REDIRECT_URI` | `https://magang.itpln.ac.id/api/auth/azure/callback.php` | Redirect URI OAuth2 yang didaftarkan di Azure Portal |
| `SESSION_KEY` | `64_hex_chars` | Kunci acak 32-byte hex (`php -r "echo bin2hex(random_bytes(32));"`) |
| `APP_ENV` | `production` / `local` | Mode lingkungan; nilai `production` menonaktifkan mock SSO dan debug |
| `APP_URL` | `https://magang.itpln.ac.id` | URL publik aplikasi tanpa trailing slash (wajib HTTPS di produksi) |
| `APP_DEBUG` | `false` | Wajib `false` di produksi agar pesan error internal tidak bocor |
| `APP_TIMEZONE` | `Asia/Jakarta` | Opsional; timezone PHP (default `Asia/Jakarta` / WIB) |
| `RESERVATION_MINUTES` | `5` | Durasi kunci slot reservasi dalam menit (default fallback di kode: `10`) |
| `MAX_PEMINATAN` | `3` | Batas pilihan peminatan per pendaftaran |
| `SMTP_HOST` | `smtp.gmail.com` | Host server SMTP |
| `SMTP_PORT` | `587` | Port SMTP (`587` untuk `tls`, `465` untuk `ssl`) |
| `SMTP_ENCRYPTION` | `tls` / `ssl` | Protokol enkripsi SMTP |
| `SMTP_USER` | `email@itpln.ac.id` | Username akun SMTP |
| `SMTP_PASS` | `app_password` | Password / App Password SMTP |
| `SMTP_FROM_EMAIL` | `email@itpln.ac.id` | Alamat pengirim email |
| `SMTP_FROM_NAME` | `"INTERN ITPLN - Sistem Magang"` | Nama pengirim email |
| `SMTP_REPLY_TO` | `cdc@itpln.ac.id` | Alamat balas (*Reply-To*) |
| `SMTP_REPLY_TO_NAME` | `"CDC ITPLN"` | Nama penerima balasan |

---

## Deployment Produksi dan Security Hardening

### 1. Rekomendasi Virtual Host Nginx (`/etc/nginx/sites-available/intern.conf`)
```nginx
server {
    listen 80;
    server_name magang.itpln.ac.id;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name magang.itpln.ac.id;

    root /var/www/magang_blka/v2;
    index index.html index.php;
    charset utf-8;

    ssl_certificate /etc/ssl/certs/itpln_wildcard.crt;
    ssl_certificate_key /etc/ssl/private/itpln_wildcard.key;
    ssl_protocols TLSv1.2 TLSv1.3;

    client_max_body_size 12M;

    # 1. Frontend statis dari /public
    location / {
        root /var/www/magang_blka/v2/public;
        try_files $uri $uri/ /index.html;
    }

    # 2. Backend REST API (/api/*.php)
    location /api/ {
        try_files $uri $uri/ =404;

        location ~ \.php$ {
            include fastcgi_params;
            fastcgi_pass unix:/var/run/php/php8.1-fpm.sock; # Sesuaikan versi PHP-FPM server
            fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
            fastcgi_param HTTP_PROXY "";
            fastcgi_buffer_size 128k;
            fastcgi_buffers 4 256k;
            fastcgi_busy_buffers_size 256k;
            fastcgi_read_timeout 120s;
        }
    }

    # 3. Blokir direktori privat dan sensitif
    location ^~ /storage/ {
        deny all;
        return 403;
    }

    location ~ /\.(env|git|gitignore) {
        deny all;
        return 404;
    }

    location ~ /(docs|migrations|seeds|scripts|scratch|src|vendor|cache|logs|backups) {
        deny all;
        return 404;
    }

    location ~ \.(json|lock|sql|md|zip|log)$ {
        deny all;
        return 404;
    }

    location ~ ^/(phinx|seed|router|test_.*)\.php$ {
        deny all;
        return 404;
    }

    # 4. Security headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains; preload" always;

    # 5. Kompresi Gzip
    gzip on;
    gzip_vary on;
    gzip_min_length 1024;
    gzip_types text/plain text/css text/xml text/javascript application/javascript application/xml application/json;
}
```
Untuk deployment di **Apache 2.4**, aktifkan modul `rewrite` dan `headers` (`AllowOverride All`) serta pastikan direktori privat (`storage/`, `docs/`, `src/`, `vendor/`) tidak dapat diakses dari web.

### 2. Pengaturan `php.ini` dan Permission Direktori
Sesuaikan `php.ini` (FPM dan CLI):
```ini
memory_limit = 256M
max_execution_time = 120
date.timezone = Asia/Jakarta
```

Atur hak akses direktori di server Linux:
```bash
sudo chown -R www-data:www-data /var/www/magang_blka/v2
sudo chmod -R 775 /var/www/magang_blka/v2/storage
sudo chmod -R 775 /var/www/magang_blka/v2/logs
sudo chmod -R 775 /var/www/magang_blka/v2/cache
sudo chmod -R 775 /var/www/magang_blka/v2/public/assets/docs
sudo chmod 600 /var/www/magang_blka/v2/.env
```
*Catatan*: `public/assets/docs` membutuhkan izin tulis agar Admin BLKA dapat mengganti file Pedoman Magang dan Logbook langsung dari menu Pengaturan, dan `storage/signatures` membutuhkan izin tulis untuk unggahan tanda tangan Surat Pengantar.

### 3. Akun Database Least Privilege
Gunakan skrip referensi `scripts/production_mysql_user.sql` agar akun database runtime hanya memiliki hak `SELECT, INSERT, UPDATE, DELETE` (bukan `root`).

---

## Dokumentasi Pendukung

Dokumen teknis dan panduan operasional lengkap tersedia di dalam repositori:
- `REQUIREMENTS.md`: spesifikasi lingkungan server, ekstensi PHP, dan dependensi Composer untuk BPTI.
- `DESIGN.md`: spesifikasi sistem desain, palet warna korporat PLN, tipografi, dan alur 3 fase Admin Perusahaan.
- `docs/DEPLOY_NGINX.md` dan `docs/azure-ad-setup.md`: panduan konfigurasi Nginx dan Azure Entra ID SSO.
- `docs/NOTA_DINAS_DEPLOYMENT_TEKNIS.md` dan `docs/RINGKASAN_INFRASTRUKTUR_MEETING_BSI.md`: dokumen koordinasi infrastruktur server kampus.
- `docs/BUKU_PANDUAN_SISTEM_MAGANG_BLKA.md`: panduan penggunaan Admin BLKA.
- `docs/PANDUAN_SUPER_ADMIN.md`: panduan penggunaan Super Admin.
- `docs/PANDUAN_ADMIN_PLN.md` dan `docs/PITCH_DECK_DAN_SOP_PIC_PLN.md`: panduan & SOP Admin Perusahaan / PIC PLN.
- `docs/PANDUAN_ADMIN_PRODI.md` dan `docs/MATERI_PRESENTASI_SOSIALISASI_KAPRODI.md`: panduan & materi sosialisasi Admin Prodi.
- `docs/PANDUAN_MAHASISWA.md`: panduan pendaftaran bagi mahasiswa ITPLN.

---

## Lisensi dan Kepemilikan

Sistem ini dikembangkan untuk kepentingan institusional:
- Pemilik Hak Cipta: Bagian Layanan Karir dan Alumni (BLKA), Institut Teknologi PLN.
- Mitra Kerjasama: PT PLN (Persero) beserta Subholding, Anak Perusahaan, dan seluruh Unit Kerja.
- Status Distribusi: Proprietary / Closed-source. Penggandaan, pendistribusian ulang, atau pemanfaatan kode sumber di luar lingkungan resmi ITPLN tanpa izin tertulis dilarang.

---

<p align="center">
  <b>Institut Teknologi PLN</b><br>
  <i>Menara PLN, Jl. Lingkar Luar Barat, Duri Kosambi, Cengkareng, Jakarta Barat 11750</i><br>
  <a href="https://itpln.ac.id">itpln.ac.id</a> | <a href="https://karirku.itpln.ac.id">karirku.itpln.ac.id</a>
</p>
