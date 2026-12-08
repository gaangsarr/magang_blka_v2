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
     * @return array{aktif: bool}
     */
    public static function getSettings(PDO $pdo): array
    {
        $stmt = $pdo->query("
            SELECT kunci, nilai
            FROM pengaturan
            WHERE kunci = 'pengajuan_kuota_aktif'
        ");
        $map = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        $aktifRaw = strtolower(trim((string)($map['pengajuan_kuota_aktif'] ?? '1')));
        $aktif = in_array($aktifRaw, ['1', 'true', 'yes', 'on'], true);

        return ['aktif' => $aktif];
    }

    /**
     * Hitung ulang kuota_tersisa unit (dan per-prodi jika breakdown) berdasarkan pemakaian aktual.
     * Aman terhadap kondisi Over Kuota (kuota_tersisa tidak pernah negatif dan tidak bocor slot palsu
     * saat pendaftar reguler dipindahkan atau ditolak).
     *
     * @return array{kuota_total: int, kuota_tersisa: int, total_used: int, over_kuota: int}
     */
    public static function recalculateUnitQuota(PDO $pdo, int $uppId): array
    {
        $stmtUpp = $pdo->prepare("
            SELECT id, tipe_kuota, kuota_total, kuota_tersisa
            FROM unit_pelaksana_periode
            WHERE id = ?
            FOR UPDATE
        ");
        $stmtUpp->execute([$uppId]);
        $upp = $stmtUpp->fetch(PDO::FETCH_ASSOC);
        if (!$upp) {
            return ['kuota_total' => 0, 'kuota_tersisa' => 0, 'total_used' => 0, 'over_kuota' => 0];
        }

        // Pastikan reservasi kadaluarsa di unit ini ditandai dulu agar tidak dihitung aktif
        $pdo->prepare("
            UPDATE reservasi
            SET status = 'kadaluarsa'
            WHERE unit_pelaksana_periode_id = ?
              AND status = 'ditahan'
              AND expired_at <= NOW()
        ")->execute([$uppId]);

        // 1. Pendaftaran aktif (bukan ditolak, pengajuan menunggu, atau dibatalkan)
        $stmtP = $pdo->prepare("
            SELECT m.jurusan_id, COUNT(*) AS cnt
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            WHERE p.unit_pelaksana_periode_id = ?
              AND p.status NOT IN ('ditolak', 'pengajuan', 'dibatalkan')
            GROUP BY m.jurusan_id
        ");
        $stmtP->execute([$uppId]);
        $usedByProdi = [];
        $totalUsed = 0;
        foreach ($stmtP->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cnt = (int)$r['cnt'];
            $jid = (int)$r['jurusan_id'];
            $usedByProdi[$jid] = ($usedByProdi[$jid] ?? 0) + $cnt;
            $totalUsed += $cnt;
        }

        // 2. Reservasi reguler yang masih aktif ditahan
        $stmtR = $pdo->prepare("
            SELECT IFNULL(r.jurusan_id, m.jurusan_id) AS eff_jurusan_id, COUNT(*) AS cnt
            FROM reservasi r
            JOIN mahasiswa m ON r.mahasiswa_id = m.id
            WHERE r.unit_pelaksana_periode_id = ?
              AND r.is_pengajuan = 0
              AND r.status = 'ditahan'
              AND r.expired_at > NOW()
            GROUP BY eff_jurusan_id
        ");
        $stmtR->execute([$uppId]);
        foreach ($stmtR->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cnt = (int)$r['cnt'];
            $jid = (int)$r['eff_jurusan_id'];
            $usedByProdi[$jid] = ($usedByProdi[$jid] ?? 0) + $cnt;
            $totalUsed += $cnt;
        }

        // 3. Pemindahan keluar yang masih menunggu approval perusahaan tujuan (masih menahan slot unit asal)
        $stmtPem = $pdo->prepare("
            SELECT m.jurusan_id, COUNT(*) AS cnt
            FROM pemindahan_peserta pp
            JOIN mahasiswa m ON pp.mahasiswa_id = m.id
            WHERE pp.unit_asal_id = ?
              AND pp.status_approval = 'menunggu_approval'
            GROUP BY m.jurusan_id
        ");
        $stmtPem->execute([$uppId]);
        foreach ($stmtPem->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cnt = (int)$r['cnt'];
            $jid = (int)$r['jurusan_id'];
            $usedByProdi[$jid] = ($usedByProdi[$jid] ?? 0) + $cnt;
            $totalUsed += $cnt;
        }

        $kuotaTotal = max(0, (int)$upp['kuota_total']);
        $kuotaTersisa = max(0, $kuotaTotal - $totalUsed);
        $overKuota = max(0, $totalUsed - $kuotaTotal);

        $pdo->prepare("
            UPDATE unit_pelaksana_periode
            SET kuota_tersisa = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([$kuotaTersisa, $uppId]);

        if (($upp['tipe_kuota'] ?? 'keseluruhan') === 'breakdown') {
            $stmtUpj = $pdo->prepare("
                SELECT jurusan_id, kuota_total
                FROM unit_periode_jurusan
                WHERE unit_pelaksana_periode_id = ?
                FOR UPDATE
            ");
            $stmtUpj->execute([$uppId]);
            $stmtUpdUpj = $pdo->prepare("
                UPDATE unit_periode_jurusan
                SET kuota_tersisa = ?
                WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ?
            ");
            foreach ($stmtUpj->fetchAll(PDO::FETCH_ASSOC) as $upj) {
                $jid = (int)$upj['jurusan_id'];
                $prodiTotal = max(0, (int)($upj['kuota_total'] ?? 0));
                $prodiUsed = $usedByProdi[$jid] ?? 0;
                $prodiTersisa = max(0, $prodiTotal - $prodiUsed);
                $stmtUpdUpj->execute([$prodiTersisa, $uppId, $jid]);
            }
        }

        return [
            'kuota_total'   => $kuotaTotal,
            'kuota_tersisa' => $kuotaTersisa,
            'total_used'    => $totalUsed,
            'over_kuota'    => $overKuota,
        ];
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
     * ACC pengajuan mandiri oleh Admin BLKA:
     * - Jika unit baru: wajib $resolvedEntitasId (ditautkan ke entitas existing atau baru dibuat admin)
     * - Jika unit belum punya UPP atau kuota_total = 0 / nonaktif: buat/aktifkan UPP kuota_total = 1, kuota_tersisa = 0
     * - Jika unit punya kuota_tersisa > 0: potong kuota_tersisa - 1 (kuota_total tetap)
     * - Jika unit sudah penuh (kuota_tersisa = 0): kuota_total tetap -> tercatat Over Kuota (terisi > kuota_total)
     * - status -> 'diterima' (ikut pengumuman serentak)
     */
    public static function accPengajuan(
        PDO $pdo,
        int $pendaftaranId,
        int $adminId,
        string $catatan = '',
        ?int $resolvedEntitasId = null
    ): array {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id,
                   p.pengajuan_entitas_id, p.pengajuan_unit_baru_nama,
                   p.status, p.is_pengajuan, p.nama_snapshot, m.jurusan_id,
                   upp.entitas_id AS upp_entitas_id
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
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

        $periodeId = (int)$row['periode_id'];
        $jurusanId = (int)$row['jurusan_id'];

        // 1. Tentukan entitas_id final
        $entitasId = 0;
        if ($resolvedEntitasId !== null && $resolvedEntitasId > 0) {
            $entitasId = $resolvedEntitasId;
        } elseif (!empty($row['pengajuan_entitas_id'])) {
            $entitasId = (int)$row['pengajuan_entitas_id'];
        } elseif (!empty($row['upp_entitas_id'])) {
            $entitasId = (int)$row['upp_entitas_id'];
        }

        if ($entitasId <= 0) {
            throw new UserException('Unit tujuan belum tertaut ke master entitas PLN. Tautkan ke unit yang sudah ada atau buat entitas baru terlebih dahulu sebelum ACC.');
        }

        $stmtEnt = $pdo->prepare("SELECT id, nama, aktif FROM entitas_perusahaan WHERE id = ? LIMIT 1");
        $stmtEnt->execute([$entitasId]);
        $entitasRow = $stmtEnt->fetch(PDO::FETCH_ASSOC);
        if (!$entitasRow) {
            throw new UserException('Entitas PLN tujuan tidak ditemukan di master data.');
        }
        $namaUnitFinal = (string)$entitasRow['nama'];

        // 2. Cari atau buat unit_pelaksana_periode untuk (periode_id, entitas_id)
        $stmtUpp = $pdo->prepare("
            SELECT id, tipe_kuota, kuota_total, kuota_tersisa, aktif
            FROM unit_pelaksana_periode
            WHERE periode_id = ? AND entitas_id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmtUpp->execute([$periodeId, $entitasId]);
        $upp = $stmtUpp->fetch(PDO::FETCH_ASSOC) ?: null;

        $unitAutoActivated = false;
        if (!$upp) {
            $pdo->prepare("
                INSERT INTO unit_pelaksana_periode (periode_id, entitas_id, tipe_kuota, kuota_total, kuota_tersisa, aktif)
                VALUES (?, ?, 'keseluruhan', 1, 0, 1)
            ")->execute([$periodeId, $entitasId]);
            $uppId = (int)$pdo->lastInsertId();
            $tipeKuota = 'keseluruhan';
            $unitAutoActivated = true;
        } else {
            $uppId = (int)$upp['id'];
            $tipeKuota = (string)($upp['tipe_kuota'] ?? 'keseluruhan');
            $existingTotal = (int)$upp['kuota_total'];
            $existingAktif = (int)$upp['aktif'];

            if ($existingTotal <= 0 || $existingAktif !== 1) {
                $newTotal = max(1, $existingTotal);
                $pdo->prepare("
                    UPDATE unit_pelaksana_periode
                    SET kuota_total = ?, aktif = 1, updated_at = NOW()
                    WHERE id = ?
                ")->execute([$newTotal, $uppId]);
                $unitAutoActivated = true;
            }
        }

        // Sinkronkan flag menerima_magang pada master entitas saat unit diaktifkan
        if ($unitAutoActivated) {
            $pdo->prepare("UPDATE entitas_perusahaan SET menerima_magang = 1, updated_at = NOW() WHERE id = ?")->execute([$entitasId]);
        }

        // Pastikan prodi mahasiswa terdaftar di unit_periode_jurusan jika mode breakdown / unit baru diaktifkan
        if ($jurusanId > 0) {
            $stmtUpj = $pdo->prepare("
                SELECT jurusan_id FROM unit_periode_jurusan
                WHERE unit_pelaksana_periode_id = ? AND jurusan_id = ?
                FOR UPDATE
            ");
            $stmtUpj->execute([$uppId, $jurusanId]);
            if (!$stmtUpj->fetch()) {
                if ($tipeKuota === 'breakdown') {
                    $pdo->prepare("
                        INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id, kuota_total, kuota_tersisa)
                        VALUES (?, ?, 1, 0)
                    ")->execute([$uppId, $jurusanId]);
                } elseif ($unitAutoActivated) {
                    $pdo->prepare("
                        INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id)
                        VALUES (?, ?)
                    ")->execute([$uppId, $jurusanId]);
                }
            }
        }

        $finalCatatan = trim($catatan) !== '' ? trim($catatan) : 'Pengajuan mandiri disetujui BLKA.';
        $pdo->prepare("
            UPDATE pendaftaran
            SET unit_pelaksana_periode_id = ?,
                pengajuan_entitas_id = ?,
                status = 'diterima',
                catatan_admin = ?,
                pengajuan_diproses_oleh = ?,
                pengajuan_diproses_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$uppId, $entitasId, $finalCatatan, $adminId, $pendaftaranId]);

        // Hitung ulang kuota_tersisa aktual (memotong -1 jika tersedia, atau menjaga 0 & deteksi Over Kuota)
        $quotaStats = self::recalculateUnitQuota($pdo, $uppId);

        $pdo->prepare("
            INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address)
            VALUES (?, 'acc_pengajuan_kuota', 'pendaftaran', ?, ?, ?)
        ")->execute([
            $adminId,
            $pendaftaranId,
            json_encode([
                'upp_id'              => $uppId,
                'entitas_id'          => $entitasId,
                'nama_unit'           => $namaUnitFinal,
                'mahasiswa'           => $row['nama_snapshot'],
                'unit_auto_activated' => $unitAutoActivated,
                'kuota_total'         => $quotaStats['kuota_total'],
                'kuota_tersisa'       => $quotaStats['kuota_tersisa'],
                'total_used'          => $quotaStats['total_used'],
                'over_kuota'          => $quotaStats['over_kuota'],
                'catatan'             => $finalCatatan,
            ], JSON_UNESCAPED_UNICODE),
            Auth::getClientIp(),
        ]);

        try {
            NotifikasiHelper::pushPengajuanDisetujui($pdo, $pendaftaranId, $finalCatatan);
        } catch (\Throwable $e) {
            error_log('[accPengajuan] Gagal buat notifikasi persetujuan: ' . $e->getMessage());
        }

        return [
            'pendaftaran_id'      => $pendaftaranId,
            'upp_id'              => $uppId,
            'entitas_id'          => $entitasId,
            'nama_unit'           => $namaUnitFinal,
            'status'              => 'diterima',
            'unit_auto_activated' => $unitAutoActivated,
            'kuota_total'         => $quotaStats['kuota_total'],
            'kuota_tersisa'       => $quotaStats['kuota_tersisa'],
            'total_used'          => $quotaStats['total_used'],
            'over_kuota'          => $quotaStats['over_kuota'],
        ];
    }

    /**
     * Tolak pengajuan oleh Admin BLKA:
     * - status -> 'ditolak' (tidak menyentuh kuota reguler)
     * - antrekan email penolakan instan agar mahasiswa bisa daftar ulang
     */
    public static function tolakPengajuan(PDO $pdo, int $pendaftaranId, int $adminId, string $alasan): array
    {
        $alasanClean = trim($alasan);
        if ($alasanClean === '') {
            throw new UserException('Alasan penolakan wajib diisi agar mahasiswa mendapat informasi yang jelas.');
        }

        $stmt = $pdo->prepare("
            SELECT p.id, p.status, p.unit_pelaksana_periode_id, p.nama_snapshot,
                   COALESCE(e.nama, e_peng.nama, p.pengajuan_unit_baru_nama, 'Unit Usulan') AS nama_unit
            FROM pendaftaran p
            LEFT JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            LEFT JOIN entitas_perusahaan e ON upp.entitas_id = e.id
            LEFT JOIN entitas_perusahaan e_peng ON p.pengajuan_entitas_id = e_peng.id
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
                'upp_id'    => !empty($row['unit_pelaksana_periode_id']) ? (int)$row['unit_pelaksana_periode_id'] : null,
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
