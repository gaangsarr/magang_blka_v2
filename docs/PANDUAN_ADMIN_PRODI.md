# Panduan Admin Program Studi (Prodi)

## INTERN ITPLN: Sistem Magang Terpadu ITPLN dan PT PLN (Persero)

---

## 1. Tentang Panduan Ini

Panduan ini ditujukan untuk Admin atau Pengelola Program Studi (Prodi) di lingkungan Institut Teknologi PLN yang memantau pelaksanaan magang mahasiswa di unit-unit PT PLN (Persero). Isinya mencakup cara masuk ke portal, pemantauan statistik pendaftar prodi, pemeriksaan berkas mahasiswa, pemantauan kuota unit PLN yang tersedia untuk prodi Anda, pengelolaan bidang peminatan, serta pengunduhan rekap laporan Excel.

Penanda seperti **[Gambar 1: ...]** adalah tempat tangkapan layar yang akan ditambahkan pada versi cetak atau dokumen Word.

---

## 2. Mengenal INTERN ITPLN dan Peran Admin Prodi

INTERN ITPLN adalah aplikasi web yang mengelola seluruh rangkaian pendaftaran dan penempatan magang mahasiswa ITPLN ke unit-unit PT PLN (Persero) di seluruh Indonesia. Aplikasi ini digunakan oleh empat peran:

| Pihak | Peran di aplikasi |
|---|---|
| Mahasiswa ITPLN | Mendaftar magang, melampirkan tautan berkas, dan memilih unit PLN sesuai kuota prodinya |
| Admin Unit PLN | Menentukan kuota serta prodi yang diterima dan memverifikasi pendaftar pada unitnya |
| Admin Program Studi (Anda) | Memantau pendaftar khusus dari Program Studi Anda, memeriksa berkas dan status seleksi, melihat formasi unit PLN bagi prodi, dan mengunduh rekap Excel |
| Admin BLKA & Super Admin ITPLN | Mengelola periode magang, master prodi dan peminatan, akun admin, serta membuka pengumuman resmi |

Portal Admin Program Studi berfokus pada **pemantauan, peninjauan dokumen pendukung, dan pelaporan akademik**. Seluruh data yang tampil di portal Anda otomatis disaring sehingga hanya menampilkan mahasiswa dan formasi yang terhubung dengan Program Studi Anda. Admin Prodi tidak mengubah keputusan penerimaan mahasiswa atau mengubah kuota unit PLN secara langsung, karena kewenangan seleksi berada di Admin Unit PLN dan BLKA ITPLN.

**[Gambar 1: Halaman utama Portal Program Studi setelah login]**

---

## 3. Akun dan Login

### 3.1 Mendapatkan Akun dan Kredensial Awal

Setiap Program Studi yang terdaftar di master data ITPLN dibuatkan satu akun khusus oleh Super Admin BLKA ITPLN. Username dan kata sandi awal untuk Program Studi Anda tercantum pada **lembar kredensial resmi** yang dikirimkan oleh BLKA ITPLN.

Sebagai acuan penamaan bawaan sistem:
- **Username awal** dibentuk dari nama Program Studi dalam huruf kecil tanpa spasi maupun simbol (diawali `d3` untuk jenjang D3), contohnya `teknikinformatika` untuk S1 Teknik Informatika atau `d3teknikmesin` untuk D3 Teknik Mesin.
- **Kata sandi awal** dibentuk dari kode singkat Program Studi sesuai daftar kredensial BLKA.

Jika Program Studi Anda belum menerima lembar kredensial, baru dibuka sebagai prodi baru, atau mengalami kendala akun, hubungi Admin BLKA ITPLN:

> **Walid Sukarna Hambali**
> WhatsApp: +62 812-9046-2178

Saat menghubungi Admin BLKA, sebutkan **jenjang**, **kode prodi**, **nama Program Studi**, serta **nama dan kontak penanggung jawab prodi**.

### 3.2 Cara Login

1. Buka browser versi terbaru (Google Chrome, Microsoft Edge, atau Mozilla Firefox).
2. Kunjungi alamat **https://intern.itpln.ac.id/admin/login.html**
3. Gulir ke bagian formulir login manual (di bawah garis pembatas *"atau login manual"*).
   - Tombol **Masuk via Akun Kampus (@itpln.ac.id)** di bagian paling atas dikhususkan untuk staf BLKA / Super Admin yang terdaftar melalui SSO. Akun resmi Admin Program Studi masuk melalui formulir username dan kata sandi.
4. Pada kolom **Email Kampus atau Username Kantor**, masukkan **username Program Studi** Anda.
5. Pada kolom **Kata Sandi**, masukkan **kata sandi** dari lembar kredensial BLKA (atau kata sandi terbaru jika sudah pernah diganti).
6. Klik tombol **Masuk ke Portal**. Sistem akan langsung mengarahkan Anda ke Portal Program Studi (`/admin/prodi/index.html`).

**[Gambar 2: Halaman login Admin INTERN ITPLN]**

### 3.3 Login Pertama: Wajib Mengganti Kata Sandi Awal

Apabila akun Anda masih menggunakan kata sandi bawaan dari BLKA, sesaat setelah berhasil login jendela **Ubah Password Akun Prodi** akan langsung muncul secara otomatis dengan peringatan merah di bagian atas. Anda wajib mengganti kata sandi sebelum bisa menggunakan seluruh tab portal.

Isi kolom yang diminta:

| Kolom | Wajib | Keterangan |
|---|---|---|
| **Password Saat Ini** | Ya | Kata sandi awal dari lembar kredensial BLKA |
| **Password Baru** | Ya | Minimal 8 karakter (gunakan kombinasi huruf dan angka yang aman) |
| **Konfirmasi Password Baru** | Ya | Ketik ulang kata sandi baru yang sama persis |

Klik **Simpan Password**. Setelah tersimpan, kata sandi awal tidak lagi berlaku dan Anda dapat langsung mengakses Dashboard Program Studi.

**[Gambar 3: Jendela wajib ubah kata sandi awal pada login pertama]**

---

## 4. Mengenal Tampilan Portal Program Studi

### 4.1 Bilah Atas dan Header Eksekutif

Pada bagian paling atas layar (**Bilah Navigasi**) tampil:

- **Identitas Portal & Prodi:** Logo PLN dan ITPLN, label **Portal Program Studi**, serta badge jenjang (`S1` / `D3`) dan nama Program Studi Anda.
- **Tombol Ubah Password:** Untuk mengganti kata sandi akun prodi kapan saja.
- **Tombol Keluar:** Untuk mengakhiri sesi dengan aman, terutama jika menggunakan komputer kantor bersama.

Di bawah bilah atas terdapat **Header Eksekutif** yang berisi:

- **Judul dan Identitas Prodi:** Nama Program Studi beserta Kode Program Studi.
- **Pemilih Periode (`Periode:`):** Dropdown untuk memilih gelombang magang yang ingin dipantau. Secara bawaan sistem memilih periode aktif (`Dibuka` atau `Persiapan`) terbaru. Mengganti pilihan periode di sini langsung memperbarui isi seluruh tab di portal.
- **Badge Status Periode:** Menunjukkan apakah periode terpilih berstatus `Persiapan`, `Dibuka`, atau `Ditutup`.
- **Tombol Export Rekap Excel:** Mengunduh rekap data pendaftar mahasiswa prodi Anda ke file `.xlsx`.

**[Gambar 4: Bilah navigasi atas dan Header Eksekutif Portal Program Studi]**

### 4.2 Empat Tab Utama

Di bawah Header Eksekutif terdapat empat tab navigasi:

| Tab | Fungsi |
|---|---|
| **Dashboard & Ringkasan** | Ringkasan angka KPI, grafik sebaran durasi program, unit PLN terfavorit, sebaran peminatan, dan pendaftar terbaru |
| **Data Mahasiswa** | Daftar lengkap seluruh pendaftar dari prodi Anda lengkap dengan pencarian, filter, tautan berkas cepat, dan detail profil |
| **Formasi & Kuota Unit PLN** | Daftar unit PLN yang membuka formasi magang bagi prodi Anda beserta kuota, sisa kuota, pelamar, dan tingkat penyerapan |
| **Bidang Peminatan** | Daftar seluruh bidang peminatan yang terhubung ke Program Studi Anda beserta jumlah peminatnya di periode terpilih |

Angka kecil pada tab **Data Mahasiswa**, **Formasi & Kuota Unit PLN**, dan **Bidang Peminatan** menunjukkan jumlah data yang tercatat pada periode terpilih.

**[Gambar 5: Navigasi empat tab utama Portal Program Studi]**

---

## 5. Istilah yang Perlu Anda Ketahui

### 5.1 Periode dan Statusnya

| Status Periode | Artinya | Aktivitas Pemantauan Prodi |
|---|---|---|
| **Persiapan** | Admin PLN sedang mengisi kuota dan daftar prodi/peminatan yang diterima | Memeriksa tab Formasi & Kuota Unit PLN serta memastikan bidang peminatan prodi sudah terhubung dengan benar |
| **Dibuka** | Pendaftaran mahasiswa aktif berjalan | Memantau jumlah mahasiswa prodi yang sudah mendaftar, sebaran durasi (1/3/4/5 bulan), dan mahasiswa yang berstatus Ditolak agar segera dibantu mendaftar ulang |
| **Ditutup** | Pendaftaran ditutup dan verifikasi akhir diselesaikan sebelum pengumuman | Memeriksa daftar akhir peserta diterima dan mengunduh Rekap Excel untuk proses akademik prodi (pembimbing dan KRS 5 bulan) |

### 5.2 Arti Status Seleksi Mahasiswa

| Status Seleksi | Arti |
|---|---|
| **Diterima** (*Lolos Seleksi*) | Mahasiswa telah ditetapkan lolos dan resmi ditempatkan di unit PLN terkait |
| **Dalam Proses** (`Menunggu` / `Diproses`) | Berkas pengajuan mahasiswa masih menunggu review atau belum diputuskan oleh Admin Unit PLN / BLKA |
| **Cadangan** | Mahasiswa masuk daftar cadangan penempatan |
| **Dipindahkan** | Mahasiswa dialihkan oleh Admin Unit PLN atau BLKA ke unit PLN lain yang lebih sesuai atau masih memiliki kuota |
| **Ditolak** (*Tidak Lolos*) | Pengajuan mahasiswa ditolak karena berkas belum memenuhi syarat atau kuota habis; mahasiswa dapat mendaftar ulang ke unit lain selama periode masih Dibuka |

### 5.3 Arti Tipe Kuota Unit PLN

| Tipe Kuota | Arti |
|---|---|
| **Khusus Prodi (Alokasi Terdedikasi)** | Unit PLN memakai skema **Breakdown**, yaitu menyiapkan jatah angka kuota khusus hanya untuk Program Studi Anda |
| **Umum / Terbuka** | Unit PLN memakai skema **Keseluruhan (Pool)**, yaitu satu angka kuota gabungan yang diperebutkan bersama beberapa Program Studi yang diizinkan unit tersebut |

---

## 6. Menggunakan Tab 1: Dashboard & Ringkasan

Tab ini tampil pertama kali setelah Anda masuk dan memberikan gambaran menyeluruh kondisi mahasiswa Program Studi Anda pada periode yang dipilih.

### 6.1 Lima Kartu KPI

Di bagian atas tampil lima kartu ringkasan angka:

1. **Total Pendaftar:** Seluruh mahasiswa dari Program Studi Anda yang telah mengirim pendaftaran pada periode terpilih.
2. **Lolos Seleksi (Diterima):** Jumlah mahasiswa prodi Anda yang sudah resmi berstatus Diterima di unit PLN.
3. **Dalam Proses Seleksi:** Jumlah mahasiswa yang pengajuannya masih menunggu verifikasi unit PLN atau BLKA.
4. **Cadangan / Pindah:** Jumlah mahasiswa yang berstatus Cadangan atau sedang dalam proses/riwayat pemindahan unit.
5. **Tidak Lolos (Ditolak):** Jumlah mahasiswa prodi Anda yang pengajuannya ditolak.

**[Gambar 6: Lima kartu KPI pada Dashboard Program Studi]**

### 6.2 Empat Kartu Analitik

Di bawah kartu KPI terdapat empat panel informasi:

- **Sebaran Durasi Program Magang:** Menampilkan rincian jumlah dan persentase mahasiswa prodi Anda yang mengambil Magang 1 Bulan, 3 Bulan, 4 Bulan, atau 5 Bulan (KRS).
- **Unit PLN Paling Banyak Diminati:** Mengurutkan unit PLN dengan jumlah pelamar terbanyak dari prodi Anda.
- **Sebaran Pilihan Peminatan Bidang:** Menampilkan bidang peminatan mana yang paling banyak dipilih oleh mahasiswa prodi Anda.
- **Pendaftar Terbaru:** Menampilkan 5 pendaftar paling baru lengkap dengan unit tujuan dan status seleksinya. Klik tombol **Lihat Semua** di kanan atas kartu ini untuk langsung berpindah ke Tab **Data Mahasiswa**.

**[Gambar 7: Empat kartu analitik dan pendaftar terbaru di Dashboard]**

---

## 7. Menggunakan Tab 2: Data Mahasiswa

Tab ini digunakan untuk memeriksa daftar seluruh mahasiswa dari Program Studi Anda yang mendaftar pada periode terpilih.

### 7.1 Mencari dan Menyaring Data

Gunakan bilah filter di atas tabel untuk menemukan data secara cepat:

1. **Kotak Pencarian:** Ketik **NIM**, **Nama Mahasiswa**, **Email**, atau nama **Unit PLN** tujuan. Tabel akan diperbarui otomatis.
2. **Filter Status Seleksi:** Pilih *Semua Status Seleksi*, *Lolos Seleksi (Diterima)*, *Dalam Proses Seleksi*, *Cadangan*, *Dipindahkan*, atau *Tidak Lolos (Ditolak)*.
3. **Filter Program Magang:** Pilih *Semua Program Magang*, *1 Bulan*, *3 Bulan*, *4 Bulan*, *5 Bulan*, atau *6 Bulan*.
4. Klik **Reset** jika ingin menghapus seluruh pencarian dan filter.

Tabel menampilkan maksimal **25 data per halaman**. Gunakan tombol **Sebelumnya** dan **Berikutnya** di bagian bawah untuk berpindah halaman.

**[Gambar 8: Bilah filter dan tabel Data Mahasiswa Program Studi]**

### 7.2 Membaca Kolom Tabel dan Membuka Berkas Cepat

Setiap baris mahasiswa menampilkan kolom:
- **No** dan **NIM & Mahasiswa** (Nama, NIM, Email)
- **L/P** (Jenis Kelamin) dan **Angk.** (Angkatan)
- **IPK / SKS** (nilai IPK terakhir dan total SKS lulus)
- **Program** (durasi magang yang dipilih)
- **Unit PLN Pilihan**
- **Peminatan** (daftar bidang peminatan yang dipilih mahasiswa)
- **Berkas:** Tombol pintas berwarna untuk langsung membuka dokumen di tab baru: **CV** (Curriculum Vitae), **Trx** (Transkrip Nilai), **Porto** (Portofolio), dan **In** (Profil LinkedIn)
- **Status Seleksi:** Badge status beserta pratinjau catatan admin jika ada
- **Aksi:** Tombol **Detail**

### 7.3 Memeriksa Detail Profil Mahasiswa

Klik tombol **Detail** pada salah satu baris mahasiswa untuk membuka jendela **Detail Pendaftar Mahasiswa**. Di dalamnya Anda dapat memeriksa:

1. **Status Bar:** Badge Status Seleksi dan Tanggal Daftar pengajuan.
2. **Catatan Seleksi / Review:** Muncul otomatis bila Admin Unit PLN atau BLKA meninggalkan catatan (misalnya alasan penolakan atau keterangan pemindahan).
3. **Data Akademik & Kontak:** Nama Lengkap, NIM, Jenis Kelamin, Angkatan, IPK Terakhir, SKS Selesai, Email Kampus, dan Nomor WhatsApp mahasiswa.
4. **Pilihan Magang & Unit PLN:** Nama Unit PLN Tujuan, Program Magang, Alamat Unit PLN, dan seluruh Peminatan Bidang yang dipilih.
5. **Domisili Mahasiswa:** Alamat Domisili, Kota/Kabupaten, dan Provinsi tempat tinggal mahasiswa.
6. **Berkas Dokumen Pelamar:** Tombol penuh untuk membuka **Lihat Curriculum Vitae (CV)**, **Lihat Transkrip Nilai**, **Lihat Portofolio**, dan **Buka Profil LinkedIn**.

Jika telah selesai memeriksa, klik **Tutup**.

**[Gambar 9: Jendela Detail Pendaftar Mahasiswa lengkap dengan berkas dan catatan seleksi]**

---

## 8. Menggunakan Tab 3: Formasi & Kuota Unit PLN

Tab ini membantu Program Studi melihat unit-unit kerja PT PLN (Persero) mana saja yang membuka pintu penerimaan bagi mahasiswa prodi Anda pada periode terpilih.

### 8.1 Mencari dan Menyaring Formasi Unit

- Ketik nama unit PLN, singkatan, kota, atau alamat pada kotak pencarian.
- Gunakan dropdown **Tipe Formasi** untuk memfilter antara *Semua Tipe Formasi*, *Khusus Prodi (Alokasi Terdedikasi)*, atau *Umum / Terbuka*.
- Klik **Reset** untuk menampilkan semua unit kembali.

### 8.2 Membaca Kolom Tabel Formasi

| Kolom | Keterangan |
|---|---|
| **Unit PLN** | Nama resmi dan singkatan unit PLN |
| **Alamat / Wilayah** | Alamat fisik unit PLN |
| **Tipe Kuota** | **Khusus Prodi** (mode Breakdown) atau **Umum / Terbuka** (mode Keseluruhan) |
| **Kuota Prodi** | Jatah kuota prodi (pada mode Breakdown) atau total kuota gabungan unit (pada mode Keseluruhan) |
| **Sisa Kuota** | Sisa kuota tersedia khusus prodi Anda pada mode Breakdown; pada mode Umum/Terbuka ditampilkan tanda `-` karena berbagi kuota dengan prodi lain |
| **Pelamar Prodi** | Jumlah mahasiswa prodi Anda yang mendaftar ke unit tersebut |
| **Lolos (Diterima)** | Jumlah mahasiswa prodi Anda yang sudah berstatus Diterima di unit tersebut |
| **Penyerapan** | Persentase keterisian antara jumlah mahasiswa prodi yang Diterima terhadap Kuota Prodi |

**[Gambar 10: Tabel Formasi & Kuota Unit PLN untuk Program Studi]**

---

## 9. Menggunakan Tab 4: Bidang Peminatan

Tab **Bidang Peminatan** menampilkan seluruh daftar bidang peminatan magang yang sudah ditautkan ke Program Studi Anda dalam master data sistem.

Setiap kartu peminatan menampilkan:
- **Nama Bidang Peminatan**
- **Badge Status (`AKTIF` atau `NON-AKTIF`)**
- **Deskripsi** singkat mengenai ruang lingkup bidang tersebut
- **Peminat dari Prodi:** Jumlah mahasiswa prodi Anda yang memilih bidang peminatan ini pada periode terpilih

> **Catatan:** Data bidang peminatan pada tab ini dikelola terpusat oleh BLKA ITPLN agar selaras saat dipilih oleh Admin Unit PLN maupun Mahasiswa. Jika di kurikulum Program Studi Anda ada peminatan baru yang perlu ditambahkan atau peminatan lama yang perlu diperbarui, hubungi Admin BLKA untuk pembaruan di Master Peminatan.

**[Gambar 11: Kartu daftar Bidang Peminatan Program Studi]**

---

## 10. Mengunduh Laporan (Export Rekap Excel)

Anda dapat mengunduh rekapitulasi data pendaftar Program Studi dalam format file Excel (`.xlsx`) melalui tombol **Export Rekap Excel** berwarna biru di pojok kanan atas Header Eksekutif.

### 10.1 Cara Kerja Filter saat Export

File Excel yang diunduh otomatis menyesuaikan:
1. **Periode** yang sedang dipilih pada dropdown di kanan atas.
2. **Filter Status Seleksi** yang sedang aktif pada Tab Data Mahasiswa.
3. **Filter Program Magang** yang sedang aktif pada Tab Data Mahasiswa.

Sebagai contoh, jika Anda ingin mengunduh daftar khusus mahasiswa **Diterima** pada **Magang 5 Bulan**, buka Tab **Data Mahasiswa**, pilih filter status **Lolos Seleksi (Diterima)** dan filter program **5 Bulan**, lalu klik **Export Rekap Excel**. Jika ingin mengunduh seluruh pendaftar tanpa kecuali, pastikan kedua filter diset ke **Semua**.

**[Gambar 12: Lokasi tombol Export Rekap Excel pada Header Eksekutif]**

### 10.2 Pemanfaatan Data Rekap bagi Program Studi

File rekap Excel dapat dimanfaatkan langsung oleh pengelola Prodi untuk tugas akademik berikut:

1. **Verifikasi KRS dan Konversi SKS (Program 5 Bulan):** Menyaring daftar mahasiswa yang resmi **Diterima** pada program **5 Bulan** sebagai dasar validasi pengisian KRS magang full semester dan penunjukan dosen pembimbing akademik.
2. **Pendampingan Mahasiswa yang Belum Mendapat Unit:** Selama periode masih **Dibuka**, Prodi dapat memantau mahasiswa yang berstatus **Tidak Lolos (Ditolak)** atau masih menumpuk di unit tertentu yang kuotanya sudah penuh, lalu mengarahkan mereka untuk segera memilih unit lain yang masih tersedia di Tab Formasi & Kuota Unit PLN.
3. **Evaluasi Kurikulum dan Pelaporan Akreditasi:** Menghitung tingkat serapan mahasiswa prodi di unit-unit PLN per periode serta peminatan bidang yang paling banyak diminati mitra industri.

---

## 11. Keamanan Akun: Mengganti Kata Sandi dan Lupa Sandi

### 11.1 Mengganti Kata Sandi Secara Mandiri

Selain saat login pertama, Anda disarankan mengganti kata sandi secara berkala:

1. Klik tombol **Ubah Password** di bilah navigasi kanan atas.
2. Isi **Password Saat Ini**.
3. Isi **Password Baru** (minimal 8 karakter).
4. Isi **Konfirmasi Password Baru**.
5. Klik **Simpan Password**.

**[Gambar 13: Jendela modal Ubah Password Akun Prodi]**

### 11.2 Lupa Kata Sandi

Halaman login admin tidak menyediakan fitur pemulihan kata sandi mandiri. Apabila Anda lupa kata sandi akun Program Studi, hubungi Admin BLKA ITPLN:

> **Walid Sukarna Hambali**
> WhatsApp: +62 812-9046-2178

Sebutkan **jenjang**, **nama Program Studi**, dan **username akun** Anda. Setelah kata sandi di-reset oleh Super Admin BLKA, Anda akan diminta kembali mengganti kata sandi saat login berikutnya.

---

## 12. Ringkasan: Hak Akses dan Kewenangan Admin Prodi

| Tindakan | Dapat dilakukan di Portal Prodi? |
|---|---|
| Memantau statistik KPI, sebaran program, unit tujuan, dan peminatan prodi | Ya |
| Melihat data pendaftar, IPK/SKS, dan catatan seleksi khusus mahasiswa prodi Anda | Ya |
| Membuka tautan berkas (CV, Transkrip, Portofolio, LinkedIn) mahasiswa prodi Anda | Ya |
| Melihat daftar unit PLN dan sisa kuota yang terbuka untuk prodi Anda | Ya |
| Mengunduh rekap data mahasiswa prodi ke Excel (`.xlsx`) sesuai filter periode/status/program | Ya |
| Mengganti kata sandi akun Prodi secara mandiri | Ya |
| Melihat data mahasiswa dari Program Studi lain | Tidak (dibatasi sistem) |
| Mengubah status kelulusan mahasiswa (Terima / Pindah / Tolak) | Tidak (kewenangan Unit PLN & BLKA) |
| Mengubah kuota unit PLN atau menambah bidang peminatan secara langsung | Tidak (koordinasikan ke Admin BLKA) |

---

## 13. Bantuan

Untuk permohonan pembuatan akun Prodi baru, kendala akses login, permintaan reset kata sandi, atau usulan penambahan Bidang Peminatan baru bagi Program Studi Anda, hubungi Admin BLKA ITPLN:

> **Walid Sukarna Hambali**
> WhatsApp: +62 812-9046-2178

Alamat portal admin: **https://intern.itpln.ac.id/admin/login.html**

