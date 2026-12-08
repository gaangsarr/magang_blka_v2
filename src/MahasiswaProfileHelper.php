<?php

declare(strict_types=1);

namespace App;

/**
 * Helper terpusat untuk validasi profil & tautan berkas mahasiswa,
 * perhitungan checklist kelengkapan (mengikuti syarat periode aktif; portofolio selalu opsional),
 * serta penentuan tahap progres 4-step di Dashboard Mahasiswa.
 */
class MahasiswaProfileHelper
{
    /**
     * Validasi & normalisasi payload pembaruan profil mahasiswa.
     * Mendukung penyimpanan parsial (kolom kosong disimpan sebagai null, kolom terisi wajib valid).
     *
     * @return array{
     *   nama:?string,
     *   jenis_kelamin:?string,
     *   no_hp:?string,
     *   ipk:?float,
     *   jumlah_sks:?int,
     *   transkrip_link:?string,
     *   cv_link:?string,
     *   porto_link:?string,
     *   linkedin_link:?string,
     *   alamat:?string,
     *   rt:?string,
     *   rw:?string,
     *   kelurahan:?string,
     *   kecamatan:?string,
     *   kota_kabupaten:?string,
     *   provinsi:?string,
     *   latitude:?float,
     *   longitude:?float
     * }
     */
    public static function validateAndNormalize(array $input): array
    {
        // Nama lengkap
        $nama = isset($input['nama']) ? trim((string)$input['nama']) : null;
        if ($nama === '') {
            $nama = null;
        }
        if ($nama !== null) {
            if (mb_strlen($nama) < 3) {
                throw new UserException('Nama lengkap minimal 3 karakter.');
            }
            if (mb_strlen($nama) > 150) {
                throw new UserException('Nama lengkap maksimal 150 karakter.');
            }
        }

        // Jenis kelamin
        $jkRaw = strtoupper(trim((string)($input['jenis_kelamin'] ?? '')));
        $jk = $jkRaw === '' ? null : $jkRaw;
        if ($jk !== null && !in_array($jk, ['L', 'P'], true)) {
            throw new UserException('Jenis kelamin harus Laki-Laki (L) atau Perempuan (P).');
        }

        // Nomor HP / WhatsApp
        $hpRaw = trim((string)($input['no_hp'] ?? ''));
        $noHp = null;
        if ($hpRaw !== '') {
            $digits = preg_replace('/[^0-9]/', '', $hpRaw) ?? '';
            if (strlen($digits) < 9 || strlen($digits) > 15) {
                throw new UserException('Nomor HP / WhatsApp harus terdiri dari 9 hingga 15 digit angka.');
            }
            if (!str_starts_with($digits, '08') && !str_starts_with($digits, '628')) {
                throw new UserException('Nomor HP / WhatsApp harus diawali 08 atau 628.');
            }
            $noHp = $digits;
        }

        // IPK Terakhir
        $ipkRaw = trim((string)($input['ipk'] ?? ''));
        $ipk = null;
        if ($ipkRaw !== '') {
            $ipkNormalized = str_replace(',', '.', $ipkRaw);
            if (!is_numeric($ipkNormalized)) {
                throw new UserException('Format IPK tidak valid (contoh: 3.50).');
            }
            $ipkVal = round((float)$ipkNormalized, 2);
            if ($ipkVal < 0.0 || $ipkVal > 4.0) {
                throw new UserException('Nilai IPK harus berada di antara 0.00 sampai 4.00.');
            }
            $ipk = $ipkVal;
        }

        // Jumlah SKS
        $sksRaw = trim((string)($input['jumlah_sks'] ?? ''));
        $sks = null;
        if ($sksRaw !== '') {
            if (!ctype_digit($sksRaw)) {
                throw new UserException('Jumlah SKS harus berupa bilangan bulat.');
            }
            $sksVal = (int)$sksRaw;
            if ($sksVal < 0 || $sksVal > 150) {
                throw new UserException('Jumlah SKS harus berada di antara 0 sampai 150.');
            }
            $sks = $sksVal;
        }

        $transkrip = self::validatePublicDocUrl($input['transkrip_link'] ?? null, 'Transkrip Nilai');
        $cv        = self::validatePublicDocUrl($input['cv_link'] ?? null, 'Curriculum Vitae (CV)');
        $porto     = self::validatePublicDocUrl($input['porto_link'] ?? null, 'Portofolio');
        $linkedin  = self::validateLinkedInUrl($input['linkedin_link'] ?? null);

        // Domisili (semua nullable agar mendukung simpan parsial; tervalidasi bila diisi)
        $alamatRaw = trim((string)($input['alamat_lengkap'] ?? $input['alamat'] ?? ''));
        $alamat = $alamatRaw === '' ? null : $alamatRaw;
        if ($alamat !== null && mb_strlen($alamat) > 1000) {
            throw new UserException('Alamat lengkap maksimal 1000 karakter.');
        }

        $rt = self::validateRtRw($input['rt'] ?? null, 'RT');
        $rw = self::validateRtRw($input['rw'] ?? null, 'RW');

        $provinsi      = self::validateWilayahField($input['provinsi'] ?? null, 'Provinsi');
        $kotaKabupaten = self::validateWilayahField($input['kota_kabupaten'] ?? null, 'Kota/Kabupaten');
        $kecamatan     = self::validateWilayahField($input['kecamatan'] ?? null, 'Kecamatan');
        $kelurahan     = self::validateWilayahField($input['kelurahan'] ?? null, 'Kelurahan');

        $latRaw = trim((string)($input['lat'] ?? $input['latitude'] ?? ''));
        $lngRaw = trim((string)($input['lng'] ?? $input['longitude'] ?? ''));
        $latitude = null;
        $longitude = null;

        if ($latRaw !== '' || $lngRaw !== '') {
            if ($latRaw === '' || $lngRaw === '') {
                throw new UserException('Koordinat Latitude dan Longitude harus diisi berpasangan melalui peta domisili.');
            }
            $latNorm = str_replace(',', '.', $latRaw);
            $lngNorm = str_replace(',', '.', $lngRaw);
            if (!is_numeric($latNorm) || !is_numeric($lngNorm)) {
                throw new UserException('Format koordinat peta domisili tidak valid.');
            }
            $latVal = round((float)$latNorm, 7);
            $lngVal = round((float)$lngNorm, 7);
            if ($latVal < -90.0 || $latVal > 90.0 || $lngVal < -180.0 || $lngVal > 180.0) {
                throw new UserException('Koordinat peta domisili berada di luar rentang geografis yang valid.');
            }
            $latitude = $latVal;
            $longitude = $lngVal;
        }

        return [
            'nama'           => $nama,
            'jenis_kelamin'  => $jk,
            'no_hp'          => $noHp,
            'ipk'            => $ipk,
            'jumlah_sks'     => $sks,
            'transkrip_link' => $transkrip,
            'cv_link'        => $cv,
            'porto_link'     => $porto,
            'linkedin_link'  => $linkedin,
            'alamat'         => $alamat,
            'rt'             => $rt,
            'rw'             => $rw,
            'kelurahan'      => $kelurahan,
            'kecamatan'      => $kecamatan,
            'kota_kabupaten' => $kotaKabupaten,
            'provinsi'       => $provinsi,
            'latitude'       => $latitude,
            'longitude'      => $longitude,
        ];
    }

    /**
     * Validasi & normalisasi RT atau RW (hanya angka 1-5 digit, opsional bila kosong).
     */
    private static function validateRtRw(mixed $raw, string $label): ?string
    {
        $str = trim((string)($raw ?? ''));
        if ($str === '') {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $str) ?? '';
        if ($digits === '' || strlen($digits) > 5) {
            throw new UserException("Nomor {$label} harus berupa 1 hingga 5 digit angka (contoh: 001).");
        }
        return $digits;
    }

    /**
     * Validasi nama wilayah administratif (opsional bila kosong, maksimal 100 karakter).
     */
    private static function validateWilayahField(mixed $raw, string $label): ?string
    {
        $str = trim((string)($raw ?? ''));
        if ($str === '') {
            return null;
        }
        if (mb_strlen($str) > 100) {
            throw new UserException("Nama {$label} maksimal 100 karakter.");
        }
        return $str;
    }

    /**
     * Validasi URL publik untuk Transkrip / CV / Portofolio (opsional bila kosong).
     */
    public static function validatePublicDocUrl(mixed $raw, string $label): ?string
    {
        $url = trim((string)($raw ?? ''));
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 500) {
            throw new UserException("Tautan {$label} maksimal 500 karakter.");
        }
        if (!preg_match('/^https?:\/\/.+/i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new UserException("Format tautan {$label} tidak valid. Pastikan diawali https:// atau http://.");
        }
        return $url;
    }

    /**
     * Validasi & normalisasi tautan profil LinkedIn (opsional bila kosong).
     */
    public static function validateLinkedInUrl(mixed $raw): ?string
    {
        $url = trim((string)($raw ?? ''));
        if ($url === '') {
            return null;
        }
        if (!preg_match('/^https?:\/\//i', $url)) {
            if (preg_match('/^(?:www\.)?(?:linkedin\.com|linked\.in|lnkd\.in)\/.+/i', $url)) {
                $url = 'https://' . ltrim($url, '/');
            }
        }
        if (strlen($url) > 500) {
            throw new UserException('Tautan profil LinkedIn maksimal 500 karakter.');
        }
        if (
            !filter_var($url, FILTER_VALIDATE_URL)
            || !preg_match('/^https?:\/\/(?:[a-zA-Z0-9-]+\.)?(?:linkedin\.com|linked\.in|lnkd\.in)\/.+/i', $url)
        ) {
            throw new UserException('Format tautan profil LinkedIn tidak valid (contoh: https://www.linkedin.com/in/username).');
        }
        return $url;
    }

    /**
     * Hitung kelengkapan profil & berkas mahasiswa.
     * Menyesuaikan toggle syarat berkas dari periode aktif (default: Transkrip, CV, LinkedIn aktif),
     * sedangkan Portofolio selalu bersifat opsional pada halaman Profil.
     */
    public static function computeReadiness(array $mhsRow, ?array $activePeriode = null): array
    {
        $reqTranskrip = $activePeriode !== null ? (bool)($activePeriode['syarat_transkrip'] ?? true) : true;
        $reqCv        = $activePeriode !== null ? (bool)($activePeriode['syarat_cv'] ?? true) : true;
        $reqLinkedin  = $activePeriode !== null ? (!isset($activePeriode['syarat_linkedin']) || (bool)$activePeriode['syarat_linkedin']) : true;

        $hasNama = trim((string)($mhsRow['nama'] ?? '')) !== '' && empty($mhsRow['needs_nama']);
        $hasJk   = in_array((string)($mhsRow['jenis_kelamin'] ?? ''), ['L', 'P'], true);
        $hasHp   = trim((string)($mhsRow['no_hp'] ?? '')) !== '';
        $hasIpk  = isset($mhsRow['ipk']) && $mhsRow['ipk'] !== '' && $mhsRow['ipk'] !== null;
        $hasSks  = isset($mhsRow['jumlah_sks']) && $mhsRow['jumlah_sks'] !== '' && $mhsRow['jumlah_sks'] !== null;

        $hasLat = isset($mhsRow['latitude']) && $mhsRow['latitude'] !== '' && $mhsRow['latitude'] !== null;
        $hasLng = isset($mhsRow['longitude']) && $mhsRow['longitude'] !== '' && $mhsRow['longitude'] !== null;
        $hasDomisili = $hasLat
            && $hasLng
            && trim((string)($mhsRow['alamat'] ?? '')) !== ''
            && trim((string)($mhsRow['rt'] ?? '')) !== ''
            && trim((string)($mhsRow['rw'] ?? '')) !== ''
            && trim((string)($mhsRow['provinsi'] ?? '')) !== ''
            && trim((string)($mhsRow['kota_kabupaten'] ?? '')) !== ''
            && trim((string)($mhsRow['kecamatan'] ?? '')) !== ''
            && trim((string)($mhsRow['kelurahan'] ?? '')) !== '';

        $items = [
            ['key' => 'nama', 'label' => 'Nama Lengkap', 'done' => $hasNama, 'required' => true],
            ['key' => 'jenis_kelamin', 'label' => 'Jenis Kelamin', 'done' => $hasJk, 'required' => true],
            ['key' => 'no_hp', 'label' => 'Nomor HP / WhatsApp', 'done' => $hasHp, 'required' => true],
            ['key' => 'ipk', 'label' => 'IPK Terakhir', 'done' => $hasIpk, 'required' => true],
            ['key' => 'jumlah_sks', 'label' => 'Jumlah SKS', 'done' => $hasSks, 'required' => true],
            ['key' => 'domisili', 'label' => 'Lokasi & Alamat Domisili', 'done' => $hasDomisili, 'required' => true],
        ];

        if ($reqTranskrip) {
            $items[] = [
                'key'      => 'transkrip_link',
                'label'    => 'Tautan Transkrip Nilai',
                'done'     => trim((string)($mhsRow['transkrip_link'] ?? '')) !== '',
                'required' => true,
            ];
        }
        if ($reqCv) {
            $items[] = [
                'key'      => 'cv_link',
                'label'    => 'Tautan Curriculum Vitae (CV)',
                'done'     => trim((string)($mhsRow['cv_link'] ?? '')) !== '',
                'required' => true,
            ];
        }
        if ($reqLinkedin) {
            $items[] = [
                'key'      => 'linkedin_link',
                'label'    => 'Tautan Profil LinkedIn',
                'done'     => trim((string)($mhsRow['linkedin_link'] ?? '')) !== '',
                'required' => true,
            ];
        }

        $totalRequired = count($items);
        $filledRequired = 0;
        foreach ($items as $it) {
            if ($it['done']) {
                $filledRequired++;
            }
        }

        $percent = $totalRequired > 0 ? (int)round(($filledRequired / $totalRequired) * 100) : 100;
        $portoFilled = trim((string)($mhsRow['porto_link'] ?? '')) !== '';

        return [
            'filled_count'   => $filledRequired,
            'total_required' => $totalRequired,
            'percent'        => $percent,
            'is_complete'    => ($filledRequired >= $totalRequired),
            'porto_filled'   => $portoFilled,
            'items'          => $items,
        ];
    }

    /**
     * Tentukan posisi Stepper 4 Tahapan Magang untuk Dashboard Mahasiswa.
     * Menjaga aturan kerahasiaan pengumuman_dibuka (tidak membocorkan diterima/dipindahkan sebelum dibuka).
     */
    public static function deriveJourneyStage(
        array $readiness,
        ?array $latestReg,
        bool $isPengumumanDibuka
    ): array {
        $regStatus = $latestReg['status'] ?? null;
        $isDitolak = ($regStatus === 'ditolak');
        $isDibatalkan = ($regStatus === 'dibatalkan');
        $isReopenable = ($isDitolak || $isDibatalkan);
        $hasSubmittedActive = ($latestReg !== null && !$isReopenable);
        $isFinalAnnounced = $hasSubmittedActive
            && $isPengumumanDibuka
            && in_array($regStatus, ['diterima', 'dipindahkan'], true);

        $currentStep = 1;
        if ($isFinalAnnounced) {
            $currentStep = 4;
        } elseif ($hasSubmittedActive) {
            $currentStep = 3;
        } elseif (!empty($readiness['is_complete']) || $isReopenable) {
            $currentStep = 2;
        }

        $steps = [
            [
                'number' => 1,
                'title'  => 'Profil & Berkas',
                'desc'   => !empty($readiness['is_complete'])
                    ? 'Data profil siap dipakai otomatis'
                    : "{$readiness['filled_count']}/{$readiness['total_required']} data terisi",
                'state'  => (!empty($readiness['is_complete']) || $currentStep > 1) ? 'done' : 'active',
            ],
            [
                'number' => 2,
                'title'  => 'Pendaftaran Unit',
                'desc'   => $isDitolak
                    ? 'Silakan pilih unit lain'
                    : ($isDibatalkan
                        ? 'Dibatalkan, silakan daftar ulang'
                        : ($hasSubmittedActive ? 'Formulir telah dikirim' : 'Pilih program & unit PLN')),
                'state'  => $hasSubmittedActive ? 'done' : ($currentStep === 2 ? 'active' : 'pending'),
            ],
            [
                'number' => 3,
                'title'  => 'Verifikasi & Seleksi',
                'desc'   => $isFinalAnnounced
                    ? 'Penetapan selesai'
                    : ($regStatus === 'pengajuan' ? 'Menunggu verifikasi pengajuan' : ($hasSubmittedActive ? 'Menunggu pengumuman resmi' : 'Menunggu pendaftaran')),
                'state'  => $isFinalAnnounced ? 'done' : ($currentStep === 3 ? 'active' : 'pending'),
            ],
            [
                'number' => 4,
                'title'  => 'Penetapan & Surat',
                'desc'   => $isFinalAnnounced ? 'Surat Pengantar siap diunduh' : 'Setelah pengumuman dibuka',
                'state'  => $isFinalAnnounced ? 'done' : 'pending',
            ],
        ];

        return [
            'current_step' => $currentStep,
            'steps'        => $steps,
        ];
    }
}
