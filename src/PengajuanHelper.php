<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Single source of truth untuk perhitungan slot pengajuan tambahan kuota,
 * normalisasi kontak PIC, dan transaksi ACC / Tolak pengajuan oleh Admin BLKA.
 */
class PengajuanHelper
{
    /**
     * Ambil konfigurasi global fitur pengajuan dari tabel pengaturan.
     * @return array{aktif: bool, persen: int}
     */
    public static function getSettings(PDO $pdo): array
    {
        $stmt = $pdo->query("
            SELECT kunci, nilai
            FROM pengaturan
            WHERE kunci IN ('pengajuan_kuota_aktif', 'pengajuan_kuota_persen')
        ");
        $map = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        $aktifRaw = strtolower(trim((string)($map['pengajuan_kuota_aktif'] ?? '1')));
        $aktif = in_array($aktifRaw, ['1', 'true', 'yes', 'on'], true);

        $persen = isset($map['pengajuan_kuota_persen']) ? (int)$map['pengajuan_kuota_persen'] : 50;
        $persen = max(0, min(100, $persen));

        if ($persen === 0) {
            $aktif = false;
        }

        return ['aktif' => $aktif, 'persen' => $persen];
    }

    /**
     * Hitung batas maksimal slot pengajuan dari kuota asli.
     * Minimal 1 slot jika kuota asli = 1 (dan persen > 0).
     */
    public static function computeMaxPengajuan(int $kuotaAsli, int $persen): int
    {
        if ($kuotaAsli <= 0 || $persen <= 0) {
            return 0;
        }
        return max(1, (int)floor($kuotaAsli * $persen / 100));
    }

    /**
     * Normalisasi nomor HP/WA PIC menjadi format 08... (untuk simpan DB).
     */
    public static function normalizeKontak(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', trim($raw)) ?? '';
        if (str_starts_with($digits, '62')) {
            $digits = '0' . substr($digits, 2);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '0' . $digits;
        }
        return $digits;
    }

    /**
     * Format nomor WA menjadi tautan https://wa.me/62...
     */
    public static function formatWaUrl(string $raw, string $text = ''): string
    {
        $digits = preg_replace('/[^0-9]/', '', trim($raw)) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62' . $digits;
        }
        $url = 'https://wa.me/' . $digits;
        if ($text !== '') {
            $url .= '?text=' . rawurlencode($text);
        }
        return $url;
    }

    /**
     * Hitung kuota pengajuan & sisa pengajuan real-time untuk 1 unit & 1 prodi mahasiswa.
     * Dipakai saat reservasi (dengan $forUpdate = true) agar tidak race condition.
     */
    public static function getUnitPengajuanQuota(PDO $pdo, int $uppId, int $jurusanId, bool $forUpdate = false): array
    {
        $lock = $forUpdate ? ' FOR UPDATE' : '';

        // Kunci baris unit lebih dulu sebelum query non-locking agar snapshot baca selalu mutakhir
        $stmtUpp = $pdo->prepare("
            SELECT id, tipe_kuota, kuota_total, kuota_tersisa, aktif
            FROM unit_pelaksana_periode
            WHERE id = ?
            {$lock}
        ");
        $stmtUpp->execute([$uppId]);
        $upp = $stmtUpp->fetch(PDO::FETCH_ASSOC);

        $settings = self::getSettings($pdo);

        if (!$upp || (int)$upp['aktif'] !== 1 || (int)$upp['kuota_total'] <= 0) {
            return [
                'aktif'          => $settings['aktif'],
                'persen'         => $settings['persen'],
                'unit_menerima'  => false,
                'max_pengajuan'  => 0,
                'used_pengajuan' => 0,
                'sisa_pengajuan' => 0,
                'is_prodi_luar'  => false,
            ];
        }

        // Ambil baris aktif dengan current read (FOR UPDATE saat reservasi) agar kebal snapshot lama di REPEATABLE READ
        $stmtP = $pdo->prepare("
            SELECT p.status, m.jurusan_id
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            WHERE p.unit_pelaksana_periode_id = ?
              AND p.is_pengajuan = 1
              AND p.status != 'ditolak'
            {$lock}
        ");
        $stmtP->execute([$uppId]);
        $usedAllP = 0;
        $accUnit = 0;
        $usedProdiP = 0;
        $accProdi = 0;
        foreach ($stmtP->fetchAll(PDO::FETCH_ASSOC) as $pr) {
            $usedAllP++;
            $isAcc = ($pr['status'] !== 'pengajuan');
            if ($isAcc) {
                $accUnit++;
            }
            if ((int)$pr['jurusan_id'] === $jurusanId) {
                $usedProdiP++;
                if ($isAcc) {
                    $accProdi++;
                }
            }
        }

        $stmtR = $pdo->prepare("
            SELECT IFNULL(r.jurusan_id, m.jurusan_id) AS eff_jurusan_id
            FROM reservasi r
            JOIN mahasiswa m ON r.mahasiswa_id = m.id
            WHERE r.unit_pelaksana_periode_id = ?
              AND r.is_pengajuan = 1
              AND r.status = 'ditahan'
              AND r.expired_at > NOW()
            {$lock}
        ");
        $stmtR->execute([$uppId]);
        $resAll = 0;
        $resProdi = 0;
        foreach ($stmtR->fetchAll(PDO::FETCH_ASSOC) as $rr) {
            $resAll++;
            if ((int)$rr['eff_jurusan_id'] === $jurusanId) {
                $resProdi++;
            }
        }

        $usedUnit = $usedAllP + $resAll;
        $kuotaAsliUnit = max(0, (int)$upp['kuota_total'] - $accUnit);
        $maxUnit = $settings['aktif'] ? self::computeMaxPengajuan($kuotaAsliUnit, $settings['persen']) : 0;
        $sisaUnit = max(0, $maxUnit - $usedUnit);

        $stmtUpj = $pdo->prepare("
            SELECT jurusan_id, kuota_total, kuota_tersisa
            FROM unit_periode_jurusan
            WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ?
            {$lock}
        ");
        $stmtUpj->execute([$uppId, $jurusanId]);
        $upj = $stmtUpj->fetch(PDO::FETCH_ASSOC) ?: null;
        $isProdiLuar = ($upj === null);

        if (($upp['tipe_kuota'] ?? 'keseluruhan') === 'breakdown' && !$isProdiLuar) {
            $usedProdi = $usedProdiP + $resProdi;
            $kuotaAsliProdi = max(0, (int)($upj['kuota_total'] ?? 0) - $accProdi);
            $maxProdi = $settings['aktif'] ? self::computeMaxPengajuan($kuotaAsliProdi, $settings['persen']) : 0;
            $sisaProdi = max(0, $maxProdi - $usedProdi);

            return [
                'aktif'          => $settings['aktif'],
                'persen'         => $settings['persen'],
                'unit_menerima'  => true,
                'max_pengajuan'  => min($maxProdi, $maxUnit),
                'used_pengajuan' => $usedProdi,
                'sisa_pengajuan' => min($sisaProdi, $sisaUnit),
                'is_prodi_luar'  => false,
            ];
        }

        return [
            'aktif'          => $settings['aktif'],
            'persen'         => $settings['persen'],
            'unit_menerima'  => true,
            'max_pengajuan'  => $maxUnit,
            'used_pengajuan' => $usedUnit,
            'sisa_pengajuan' => $sisaUnit,
            'is_prodi_luar'  => $isProdiLuar,
        ];
    }

    /**
     * ACC pengajuan oleh Admin BLKA:
     * - status -> 'diterima' (ikut pengumuman serentak, tanpa email instan)
     * - unit_pelaksana_periode.kuota_total + 1 (dan unit_periode_jurusan jika breakdown)
     */
    public static function accPengajuan(PDO $pdo, int $pendaftaranId, int $adminId, string $catatan = ''): array
    {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id,
                   p.status, p.is_pengajuan, p.nama_snapshot, m.jurusan_id,
                   upp.tipe_kuota, upp.kuota_total, upp.entitas_id, e.nama AS nama_unit
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            WHERE p.id = ?
            FOR UPDATE
        ");
        $stmt->execute([$pendaftaranId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new UserException('Data pengajuan tidak ditemukan.');
        }
        if ($row['status'] !== 'pengajuan') {
            throw new UserException("Pengajuan ini sudah diproses sebelumnya (status saat ini: {$row['status']}).");
        }

        $uppId = (int)$row['unit_pelaksana_periode_id'];
        $jurusanId = (int)$row['jurusan_id'];
        $tipeKuota = (string)($row['tipe_kuota'] ?? 'keseluruhan');

        // Kunci baris kuota unit & tambah kuota_total + 1 (kuota_tersisa tetap karena langsung terpakai)
        $pdo->prepare("SELECT id FROM unit_pelaksana_periode WHERE id = ? FOR UPDATE")->execute([$uppId]);
        $pdo->prepare("
            UPDATE unit_pelaksana_periode
            SET kuota_total = kuota_total + 1, updated_at = NOW()
            WHERE id = ?
        ")->execute([$uppId]);

        if ($tipeKuota === 'breakdown' && $jurusanId > 0) {
            $stmtUpj = $pdo->prepare("
                SELECT jurusan_id FROM unit_periode_jurusan
                WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ?
                FOR UPDATE
            ");
            $stmtUpj->execute([$uppId, $jurusanId]);
            if ($stmtUpj->fetch()) {
                $pdo->prepare("
                    UPDATE unit_periode_jurusan
                    SET kuota_total = COALESCE(kuota_total, 0) + 1
                    WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ?
                ")->execute([$uppId, $jurusanId]);
            } else {
                // Prodi luar yang disetujui lewat pengajuan
                $pdo->prepare("
                    INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id, kuota_total, kuota_tersisa)
                    VALUES (?, ?, 1, 0)
                ")->execute([$uppId, $jurusanId]);
            }
        }

        $finalCatatan = trim($catatan) !== '' ? trim($catatan) : 'Pengajuan tambahan kuota disetujui BLKA.';
        $pdo->prepare("
            UPDATE pendaftaran
            SET status = 'diterima',
                catatan_admin = ?,
                pengajuan_diproses_oleh = ?,
                pengajuan_diproses_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$finalCatatan, $adminId, $pendaftaranId]);

        $pdo->prepare("
            INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address)
            VALUES (?, 'acc_pengajuan_kuota', 'pendaftaran', ?, ?, ?)
        ")->execute([
            $adminId,
            $pendaftaranId,
            json_encode([
                'upp_id'         => $uppId,
                'nama_unit'      => $row['nama_unit'],
                'mahasiswa'      => $row['nama_snapshot'],
                'kuota_total_baru' => (int)$row['kuota_total'] + 1,
                'catatan'        => $finalCatatan,
            ], JSON_UNESCAPED_UNICODE),
            Auth::getClientIp(),
        ]);

        try {
            NotifikasiHelper::pushPengajuanDisetujui($pdo, $pendaftaranId, $finalCatatan);
        } catch (\Throwable $e) {
            error_log('[accPengajuan] Gagal buat notifikasi persetujuan: ' . $e->getMessage());
        }

        return [
            'pendaftaran_id'   => $pendaftaranId,
            'status'           => 'diterima',
            'kuota_total_baru' => (int)$row['kuota_total'] + 1,
        ];
    }

    /**
     * Tolak pengajuan oleh Admin BLKA:
     * - status -> 'ditolak' (slot pengajuan otomatis kembali, tidak menyentuh kuota_tersisa reguler)
     * - antrekan email penolakan instan agar mahasiswa bisa daftar ulang ke unit lain
     */
    public static function tolakPengajuan(PDO $pdo, int $pendaftaranId, int $adminId, string $alasan): array
    {
        $alasanClean = trim($alasan);
        if ($alasanClean === '') {
            throw new UserException('Alasan penolakan wajib diisi agar mahasiswa mendapat informasi yang jelas.');
        }

        $stmt = $pdo->prepare("
            SELECT p.id, p.status, p.unit_pelaksana_periode_id, p.nama_snapshot, e.nama AS nama_unit
            FROM pendaftaran p
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            WHERE p.id = ?
            FOR UPDATE
        ");
        $stmt->execute([$pendaftaranId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new UserException('Data pengajuan tidak ditemukan.');
        }
        if ($row['status'] !== 'pengajuan') {
            throw new UserException("Pengajuan ini sudah diproses sebelumnya (status saat ini: {$row['status']}).");
        }

        $pdo->prepare("
            UPDATE pendaftaran
            SET status = 'ditolak',
                catatan_admin = ?,
                pengajuan_diproses_oleh = ?,
                pengajuan_diproses_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$alasanClean, $adminId, $pendaftaranId]);

        $pdo->prepare("
            INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address)
            VALUES (?, 'tolak_pengajuan_kuota', 'pendaftaran', ?, ?, ?)
        ")->execute([
            $adminId,
            $pendaftaranId,
            json_encode([
                'upp_id'    => (int)$row['unit_pelaksana_periode_id'],
                'nama_unit' => $row['nama_unit'],
                'mahasiswa' => $row['nama_snapshot'],
                'alasan'    => $alasanClean,
            ], JSON_UNESCAPED_UNICODE),
            Auth::getClientIp(),
        ]);

        // Kirim email penolakan instan (mengikuti toggle email_notifikasi_penolakan)
        EmailQueue::pushPenolakan($pdo, $pendaftaranId, $alasanClean);

        try {
            NotifikasiHelper::pushPenolakan($pdo, $pendaftaranId, $alasanClean, true);
        } catch (\Throwable $e) {
            error_log('[tolakPengajuan] Gagal buat notifikasi penolakan: ' . $e->getMessage());
        }

        return [
            'pendaftaran_id' => $pendaftaranId,
            'status'         => 'ditolak',
        ];
    }
}
