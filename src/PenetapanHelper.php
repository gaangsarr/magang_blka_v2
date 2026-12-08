<?php
declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

class PenetapanHelper
{
    /**
     * Setujui pendaftaran mahasiswa (status: diterima)
     */
    public static function terimaPeserta(
        PDO $pdo,
        int $pendaftaranId,
        string $catatan,
        int $adminId,
        string $role = 'admin_blka',
        ?int $companyEntitasId = null
    ): void {
        // Lock pendaftaran
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id, p.unit_pelaksana_periode_asal_id,
                   p.status, p.is_dipindahkan, p.is_pengajuan, m.jurusan_id, upp.entitas_id, upp.tipe_kuota
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            WHERE p.id = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $pendaftaranId]);
        $pdft = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pdft) {
            throw new RuntimeException("Data pendaftaran #{$pendaftaranId} tidak ditemukan.");
        }

        if ($pdft['status'] === 'pengajuan') {
            throw new UserException('Pendaftaran berstatus pengajuan wajib diproses melalui halaman Tinjauan Pengajuan.');
        }

        if ($pdft['status'] === 'dibatalkan') {
            throw new UserException('Pendaftaran ini berstatus dibatalkan dan tidak dapat diterima langsung. Gunakan Reset Aksi terlebih dahulu bila Admin BLKA ingin memulihkannya.');
        }

        if ($companyEntitasId !== null && (int)$pdft['entitas_id'] !== $companyEntitasId) {
            throw new RuntimeException("Akses ditolak: mahasiswa bukan pendaftar di unit Anda.");
        }

        $currentUppId = (int)$pdft['unit_pelaksana_periode_id'];
        $jurusanId = (int)$pdft['jurusan_id'];
        $isPengajuan = (int)($pdft['is_pengajuan'] ?? 0) === 1;

        // Update status pendaftaran terlebih dahulu, lalu hitung ulang kuota jika sebelumnya 'ditolak'
        $prevStatus = (string)$pdft['status'];
        $stmtUpd = $pdo->prepare("
            UPDATE pendaftaran
            SET status = 'diterima',
                catatan_admin = :catatan,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUpd->execute([
            ':catatan' => $catatan ?: 'Ditetapkan diterima.',
            ':id'      => $pendaftaranId
        ]);

        if ($prevStatus === 'ditolak' && $currentUppId > 0) {
            PengajuanHelper::recalculateUnitQuota($pdo, $currentUppId);
        }

        // Sinkronisasi notifikasi in-app apabila pengumuman periode sudah dibuka
        try {
            NotifikasiHelper::syncPenetapanJikaPengumumanDibuka($pdo, $pendaftaranId);
        } catch (\Throwable $e) {
            error_log('[terimaPeserta] Gagal sinkron notifikasi penetapan: ' . $e->getMessage());
        }
    }

    /**
     * Tolak pendaftaran mahasiswa (status: ditolak)
     * Mengembalikan 1 kuota unit dan 1 kuota prodi (jika breakdown)
     */
    public static function tolakPeserta(
        PDO $pdo,
        int $pendaftaranId,
        string $catatan,
        int $adminId,
        string $role = 'admin_blka',
        ?int $companyEntitasId = null
    ): void {
        // Lock pendaftaran
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id, p.unit_pelaksana_periode_asal_id,
                   p.status, p.is_dipindahkan, m.jurusan_id, upp.entitas_id, upp.tipe_kuota
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            WHERE p.id = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $pendaftaranId]);
        $pdft = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pdft) {
            throw new RuntimeException("Data pendaftaran #{$pendaftaranId} tidak ditemukan.");
        }

        if ($companyEntitasId !== null && (int)$pdft['entitas_id'] !== $companyEntitasId) {
            throw new RuntimeException("Akses ditolak: mahasiswa bukan pendaftar di unit Anda.");
        }

        $currentUppId = (int)$pdft['unit_pelaksana_periode_id'];
        $jurusanId = (int)$pdft['jurusan_id'];

        if ($pdft['status'] === 'pengajuan') {
            throw new UserException('Pendaftaran berstatus pengajuan wajib diproses melalui halaman Tinjauan Pengajuan.');
        }

        if ($pdft['status'] === 'dibatalkan') {
            throw new UserException('Pendaftaran ini berstatus dibatalkan dan tidak dapat ditolak.');
        }

        // Update status pendaftaran terlebih dahulu, lalu hitung ulang kuota aktual (aman untuk Over Kuota)
        $stmtUpd = $pdo->prepare("
            UPDATE pendaftaran
            SET status = 'ditolak',
                is_dipindahkan = 0,
                catatan_admin = :catatan,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUpd->execute([
            ':catatan' => $catatan ?: 'Formasi Anda belum memenuhi kebutuhan kami',
            ':id'      => $pendaftaranId
        ]);

        if ($pdft['status'] !== 'ditolak' && $currentUppId > 0) {
            PengajuanHelper::recalculateUnitQuota($pdo, $currentUppId);
        }

        // Antrekan email notifikasi penolakan ke antrean pengiriman
        try {
            EmailQueue::pushPenolakan($pdo, $pendaftaranId, $catatan ?: 'Formasi Anda belum memenuhi kebutuhan kami');
        } catch (\Throwable $e) {
            error_log('[tolakPeserta] Gagal antrekan email penolakan: ' . $e->getMessage());
        }

        // Kirim notifikasi in-app penolakan realtime agar mahasiswa bisa segera daftar ulang
        try {
            NotifikasiHelper::pushPenolakan($pdo, $pendaftaranId, $catatan ?: 'Formasi Anda belum memenuhi kebutuhan kami', false);
        } catch (\Throwable $e) {
            error_log('[tolakPeserta] Gagal buat notifikasi penolakan: ' . $e->getMessage());
        }
    }

    /**
     * Ajukan pemindahan mahasiswa ke unit baru
     */
    public static function ajukanPemindahan(
        PDO $pdo,
        int $pendaftaranId,
        int $newUppId,
        string $alasan,
        int $adminId,
        string $role = 'admin_perusahaan',
        ?int $companyEntitasId = null
    ): void {
        // Lock pendaftaran
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id, p.unit_pelaksana_periode_asal_id,
                   p.status, p.is_dipindahkan, m.jurusan_id, upp.entitas_id, upp.tipe_kuota
            FROM pendaftaran p
            JOIN mahasiswa m ON p.mahasiswa_id = m.id
            JOIN unit_pelaksana_periode upp ON p.unit_pelaksana_periode_id = upp.id
            WHERE p.id = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $pendaftaranId]);
        $pdft = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pdft) {
            throw new RuntimeException("Data pendaftaran #{$pendaftaranId} tidak ditemukan.");
        }

        if ($companyEntitasId !== null && (int)$pdft['entitas_id'] !== $companyEntitasId) {
            throw new RuntimeException("Akses ditolak: mahasiswa bukan pendaftar di unit Anda.");
        }

        $currentUppId = (int)$pdft['unit_pelaksana_periode_id'];
        $periodeId = (int)$pdft['periode_id'];
        $mhsId = (int)$pdft['mahasiswa_id'];
        $jurusanId = (int)$pdft['jurusan_id'];

        if ($pdft['status'] === 'pengajuan') {
            throw new UserException('Pendaftaran berstatus pengajuan belum dapat dipindahkan sebelum diverifikasi di halaman Tinjauan Pengajuan.');
        }

        if ($pdft['status'] === 'dibatalkan') {
            throw new UserException('Pendaftaran ini berstatus dibatalkan dan tidak dapat dipindahkan.');
        }

        if ($newUppId === $currentUppId) {
            throw new RuntimeException("Unit tujuan tidak boleh sama dengan unit saat ini.");
        }

        // Lock & Cek unit tujuan
        $stmtNew = $pdo->prepare("SELECT id, kuota_tersisa, tipe_kuota, entitas_id FROM unit_pelaksana_periode WHERE id = :id AND periode_id = :pid FOR UPDATE");
        $stmtNew->execute([':id' => $newUppId, ':pid' => $periodeId]);
        $newUpp = $stmtNew->fetch(PDO::FETCH_ASSOC);

        if (!$newUpp) {
            throw new RuntimeException("Unit pelaksana tujuan tidak ditemukan pada periode ini.");
        }

        if ((int)$newUpp['kuota_tersisa'] <= 0 && $role !== 'admin_blka') {
            throw new RuntimeException("Kuota keseluruhan pada unit tujuan sudah penuh.");
        }

        // Cek kuota prodi jika unit tujuan adalah breakdown
        if ($newUpp['tipe_kuota'] === 'breakdown') {
            $stmtUpj = $pdo->prepare("SELECT kuota_tersisa FROM unit_periode_jurusan WHERE unit_pelaksana_periode_id = :upp_id AND jurusan_id = :jid FOR UPDATE");
            $stmtUpj->execute([':upp_id' => $newUppId, ':jid' => $jurusanId]);
            $upjRow = $stmtUpj->fetch(PDO::FETCH_ASSOC);

            if ($role !== 'admin_blka') {
                if (!$upjRow || (int)$upjRow['kuota_tersisa'] <= 0) {
                    throw new RuntimeException("Unit tujuan tidak memiliki sisa kuota untuk Program Studi mahasiswa ini.");
                }
            } else {
                // Untuk Admin BLKA (Pindahkan Paksa):
                // Jika snapshot prodi belum ada di unit tujuan, tambahkan baris prodi
                if (!$upjRow) {
                    $stmtInsUpj = $pdo->prepare("INSERT INTO unit_periode_jurusan (unit_pelaksana_periode_id, jurusan_id, kuota_total, kuota_tersisa) VALUES (:upp_id, :jid, 1, 1)");
                    $stmtInsUpj->execute([':upp_id' => $newUppId, ':jid' => $jurusanId]);
                }
            }
        } else {
            // Cek apakah unit tujuan (mode keseluruhan) membuka kuota untuk Program Studi mahasiswa ini
            $stmtUpj = $pdo->prepare("SELECT 1 FROM unit_periode_jurusan WHERE unit_pelaksana_periode_id = :upp_id AND jurusan_id = :jid");
            $stmtUpj->execute([':upp_id' => $newUppId, ':jid' => $jurusanId]);
            $upjExists = $stmtUpj->fetchColumn();

            if ($role !== 'admin_blka') {
                if (!$upjExists) {
                    throw new RuntimeException("Unit tujuan tidak membuka kuota untuk Program Studi mahasiswa ini.");
                }
            }
        }

        // Batalkan pending pemindahan lama jika ada untuk mencegah kebocoran kuota
        $stmtPending = $pdo->prepare("
            SELECT id, unit_tujuan_id 
            FROM pemindahan_peserta 
            WHERE pendaftaran_id = :pid AND status_approval = 'menunggu_approval'
            FOR UPDATE
        ");
        $stmtPending->execute([':pid' => $pendaftaranId]);
        $pendings = $stmtPending->fetchAll(PDO::FETCH_ASSOC);

        $affectedUppIds = [$currentUppId, $newUppId];

        foreach ($pendings as $pend) {
            $pTujuanId = (int)$pend['unit_tujuan_id'];
            if ($pTujuanId > 0) {
                $affectedUppIds[] = $pTujuanId;
            }

            $pdo->prepare("
                UPDATE pemindahan_peserta 
                SET status_approval = 'ditolak',
                    approval_catatan = 'Dibatalkan oleh pemindahan baru.',
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([(int)$pend['id']]);
        }

        $asalToSave = $pdft['unit_pelaksana_periode_asal_id'] ? (int)$pdft['unit_pelaksana_periode_asal_id'] : $currentUppId;

        // Tentukan status approval pemindahan
        $isForceBlka = ($role === 'admin_blka');
        $statusApproval = $isForceBlka ? 'force_blka' : 'menunggu_approval';

        // Buat record audit pemindahan_peserta
        $stmtAudit = $pdo->prepare("
            INSERT INTO pemindahan_peserta (
                pendaftaran_id, periode_id, mahasiswa_id, unit_asal_id, unit_tujuan_id,
                diajukan_oleh_role, diajukan_oleh_admin_id, alasan_pemindahan, status_approval,
                approval_oleh_admin_id, approval_catatan, approved_at,
                created_at, updated_at
            ) VALUES (
                :p_id, :pid, :mid, :asal_id, :tujuan_id,
                :role, :admin_id, :alasan, :status_app,
                :app_admin_id, :app_catatan, :app_at,
                NOW(), NOW()
            )
        ");
        $stmtAudit->execute([
            ':p_id'         => $pendaftaranId,
            ':pid'          => $periodeId,
            ':mid'          => $mhsId,
            ':asal_id'      => $currentUppId,
            ':tujuan_id'    => $newUppId,
            ':role'         => $role,
            ':admin_id'     => $adminId,
            ':alasan'       => $alasan ?: 'Dipindahkan ke unit lain.',
            ':status_app'   => $statusApproval,
            ':app_admin_id' => $isForceBlka ? $adminId : null,
            ':app_catatan'  => $isForceBlka ? ($alasan ?: 'Ditetapkan langsung oleh Admin BLKA.') : null,
            ':app_at'       => $isForceBlka ? date('Y-m-d H:i:s') : null,
        ]);

        // Update record pendaftaran
        $stmtUpdP = $pdo->prepare("
            UPDATE pendaftaran
            SET status = 'dipindahkan',
                unit_pelaksana_periode_id = :new_upp,
                unit_pelaksana_periode_asal_id = :asal_upp,
                is_dipindahkan = 1,
                catatan_admin = :catatan,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmtUpdP->execute([
            ':new_upp'  => $newUppId,
            ':asal_upp' => $asalToSave,
            ':catatan'  => $alasan ?: 'Pemindahan unit dalam proses verifikasi.',
            ':id'       => $pendaftaranId
        ]);

        // Hitung ulang kuota aktual pada seluruh unit terdampak secara terurut (anti-deadlock & aman Over Kuota)
        $uniqueUpps = array_values(array_unique(array_map('intval', array_filter($affectedUppIds))));
        sort($uniqueUpps);
        foreach ($uniqueUpps as $uidRecalc) {
            PengajuanHelper::recalculateUnitQuota($pdo, $uidRecalc);
        }

        // Jika relokasi paksa BLKA terjadi saat pengumuman sudah dibuka, langsung kirim notifikasi pembaruan
        if ($isForceBlka) {
            try {
                NotifikasiHelper::syncPenetapanJikaPengumumanDibuka($pdo, $pendaftaranId);
            } catch (\Throwable $e) {
                error_log('[ajukanPemindahan] Gagal sinkron notifikasi pemindahan: ' . $e->getMessage());
            }
        }
    }

    /**
     * Respon approval pemindahan oleh perusahaan penerima (Setuju / Tolak)
     */
    public static function responPemindahan(
        PDO $pdo,
        int $pemindahanId,
        bool $isApprove,
        string $catatan,
        int $adminId,
        int $companyEntitasId,
        ?string $overrideStatus = null
    ): void {
        // Lock record pemindahan
        $stmtPem = $pdo->prepare("
            SELECT pem.id, pem.pendaftaran_id, pem.periode_id, pem.mahasiswa_id,
                   pem.unit_asal_id, pem.unit_tujuan_id, pem.status_approval,
                   upp_tujuan.entitas_id AS tujuan_entitas_id, upp_tujuan.tipe_kuota AS tujuan_tipe_kuota,
                   upp_asal.entitas_id AS asal_entitas_id, upp_asal.tipe_kuota AS asal_tipe_kuota,
                   m.jurusan_id
            FROM pemindahan_peserta pem
            JOIN unit_pelaksana_periode upp_tujuan ON pem.unit_tujuan_id = upp_tujuan.id
            JOIN unit_pelaksana_periode upp_asal ON pem.unit_asal_id = upp_asal.id
            JOIN mahasiswa m ON pem.mahasiswa_id = m.id
            WHERE pem.id = :id
            FOR UPDATE
        ");
        $stmtPem->execute([':id' => $pemindahanId]);
        $pem = $stmtPem->fetch(PDO::FETCH_ASSOC);

        if (!$pem) {
            throw new RuntimeException("Data permohonan pemindahan #{$pemindahanId} tidak ditemukan.");
        }

        if ((int)$pem['tujuan_entitas_id'] !== $companyEntitasId) {
            throw new RuntimeException("Akses ditolak: unit Anda bukan tujuan pemindahan untuk peserta ini.");
        }

        if ($pem['status_approval'] !== 'menunggu_approval') {
            throw new RuntimeException("Permohonan pemindahan ini sudah pernah diproses sebelumnya.");
        }

        $pendaftaranId = (int)$pem['pendaftaran_id'];
        $unitAsalId = (int)$pem['unit_asal_id'];
        $unitTujuanId = (int)$pem['unit_tujuan_id'];
        $jurusanId = (int)$pem['jurusan_id'];

        if ($isApprove) {
            $approvalStatus = $overrideStatus ?? 'disetujui';
            // 1. SETUJUI PEMINDAHAN
            // Update status audit
            $stmtUpdPem = $pdo->prepare("
                UPDATE pemindahan_peserta
                SET status_approval = :stat_app,
                    approval_oleh_admin_id = :admin_id,
                    approval_catatan = :catatan,
                    approved_at = NOW(),
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmtUpdPem->execute([
                ':stat_app' => $approvalStatus,
                ':admin_id' => $adminId,
                ':catatan'  => $catatan ?: 'Pemindahan disetujui oleh unit penerima.',
                ':id'       => $pemindahanId
            ]);

            // Update status pendaftaran menjadi 'diajukan' agar masuk ke antrean verifikasi unit penerima
            $stmtUpdP = $pdo->prepare("
                UPDATE pendaftaran
                SET status = 'diajukan',
                    catatan_admin = :catatan,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmtUpdP->execute([
                ':catatan' => $catatan ?: 'Pemindahan resmi disetujui oleh unit penerima.',
                ':id'      => $pendaftaranId
            ]);

            // Hitung ulang kuota aktual unit asal & tujuan (aman untuk Over Kuota)
            PengajuanHelper::recalculateUnitQuota($pdo, $unitAsalId);
            PengajuanHelper::recalculateUnitQuota($pdo, $unitTujuanId);

        } else {
            // 2. TOLAK PEMINDAHAN (Kembalikan mahasiswa ke unit asal)
            // Update status audit
            $stmtUpdPem = $pdo->prepare("
                UPDATE pemindahan_peserta
                SET status_approval = 'ditolak',
                    approval_oleh_admin_id = :admin_id,
                    approval_catatan = :catatan,
                    approved_at = NOW(),
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmtUpdPem->execute([
                ':admin_id' => $adminId,
                ':catatan'  => $catatan ?: 'Pemindahan ditolak oleh unit penerima.',
                ':id'       => $pemindahanId
            ]);

            // Kembalikan pendaftaran ke unit asal
            $stmtRestore = $pdo->prepare("
                UPDATE pendaftaran
                SET unit_pelaksana_periode_id = :asal_id,
                    is_dipindahkan = 0,
                    status = 'diajukan',
                    catatan_admin = :catatan,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $alasanTolak = $catatan ? "Pemindahan ditolak oleh unit tujuan: {$catatan}" : "Pemindahan ditolak oleh unit tujuan. Mahasiswa dikembalikan ke unit asal.";
            $stmtRestore->execute([
                ':asal_id' => $unitAsalId,
                ':catatan' => $alasanTolak,
                ':id'      => $pendaftaranId
            ]);

            // Hitung ulang kuota aktual unit tujuan & asal
            PengajuanHelper::recalculateUnitQuota($pdo, $unitTujuanId);
            PengajuanHelper::recalculateUnitQuota($pdo, $unitAsalId);
        }
    }

    /**
     * Hitung jumlah permohonan pemindahan masuk yang berstatus 'menunggu_approval' untuk sebuah entitas
     */
    public static function getPendingTransferCount(PDO $pdo, int $entitasId, ?int $periodeId = null): int
    {
        $sql = "
            SELECT COUNT(*)
            FROM pemindahan_peserta pem
            JOIN unit_pelaksana_periode upp ON pem.unit_tujuan_id = upp.id
            WHERE upp.entitas_id = :eid
              AND pem.status_approval = 'menunggu_approval'
        ";
        $params = [':eid' => $entitasId];

        if ($periodeId !== null && $periodeId > 0) {
            $sql .= " AND pem.periode_id = :pid";
            $params[':pid'] = $periodeId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Nonaktifkan notifikasi penetapan lama agar kotak masuk mahasiswa tidak kontradiktif saat dibatalkan atau di-reset.
     */
    private static function deactivatePenetapanNotifications(PDO $pdo, int $pendaftaranId): void
    {
        try {
            $pdo->prepare("
                UPDATE notifikasi
                SET status = 'nonaktif', updated_at = NOW()
                WHERE ref_tipe = 'pengumuman_penetapan'
                  AND ref_id = ?
                  AND status = 'tayang'
            ")->execute([$pendaftaranId]);
        } catch (\Throwable $e) {
            error_log('[PenetapanHelper] Gagal nonaktifkan notifikasi penetapan lama: ' . $e->getMessage());
        }
    }

    /**
     * Batalkan pendaftaran oleh mahasiswa (saat periode dibuka & status diajukan/pengajuan)
     * atau oleh Admin BLKA (dari status aktif mana pun selain ditolak/dibatalkan).
     * Mengembalikan kuota unit secara idempoten melalui PengajuanHelper::recalculateUnitQuota().
     */
    public static function batalkanPendaftaran(
        PDO $pdo,
        int $pendaftaranId,
        int $actorId,
        string $actorRole = 'mahasiswa',
        ?string $catatan = null
    ): array {
        // 1. Kunci baris pendaftaran terlebih dahulu (urutan lock seragam anti-deadlock)
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id,
                   p.unit_pelaksana_periode_asal_id, p.status, p.is_dipindahkan,
                   p.is_pengajuan, p.nama_snapshot,
                   pr.nama AS periode_nama, pr.status AS periode_status,
                   pr.tanggal_selesai, pr.jam_selesai, pr.pengumuman_dibuka
            FROM pendaftaran p
            JOIN periode pr ON p.periode_id = pr.id
            WHERE p.id = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $pendaftaranId]);
        $pdft = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pdft) {
            throw new UserException('Data pendaftaran tidak ditemukan.');
        }

        $prevStatus = strtolower(trim((string)$pdft['status']));
        $mahasiswaId = (int)$pdft['mahasiswa_id'];
        $periodeId = (int)$pdft['periode_id'];

        if ($prevStatus === 'dibatalkan') {
            throw new UserException('Pendaftaran ini sudah dibatalkan sebelumnya.');
        }

        if ($actorRole === 'mahasiswa') {
            if ($mahasiswaId !== $actorId) {
                throw new UserException('Anda tidak memiliki izin untuk membatalkan pendaftaran ini.');
            }
            if (($pdft['periode_status'] ?? '') !== 'dibuka') {
                throw new UserException('Periode pendaftaran sudah ditutup sehingga pendaftaran tidak dapat dibatalkan.');
            }
            if (PeriodeHelper::isPeriodeExpired([
                'tanggal_selesai' => $pdft['tanggal_selesai'] ?? null,
                'jam_selesai'     => $pdft['jam_selesai'] ?? null,
            ])) {
                PeriodeHelper::closeExpiredPeriodes($pdo);
                throw new UserException('Batas waktu pendaftaran periode ini telah berakhir.');
            }
            if (!in_array($prevStatus, ['diajukan', 'pengajuan'], true)) {
                throw new UserException('Pendaftaran Anda sudah diproses oleh admin sehingga tidak dapat dibatalkan sendiri. Hubungi BLKA ITPLN bila membutuhkan bantuan.');
            }
        } elseif ($actorRole === 'admin_blka') {
            if ($prevStatus === 'ditolak') {
                throw new UserException('Pendaftaran berstatus ditolak sudah membuka akses daftar ulang ke unit lain. Gunakan Reset Aksi jika ingin mengembalikannya ke antrean.');
            }
        } else {
            throw new UserException('Peran Anda tidak diizinkan membatalkan pendaftaran.');
        }

        // 2. Kumpulkan seluruh UPP terdampak & batalkan transfer pending bila ada
        $affectedUppIds = [];
        if (!empty($pdft['unit_pelaksana_periode_id'])) {
            $affectedUppIds[] = (int)$pdft['unit_pelaksana_periode_id'];
        }
        if (!empty($pdft['unit_pelaksana_periode_asal_id'])) {
            $affectedUppIds[] = (int)$pdft['unit_pelaksana_periode_asal_id'];
        }

        $stmtPending = $pdo->prepare("
            SELECT id, unit_asal_id, unit_tujuan_id
            FROM pemindahan_peserta
            WHERE pendaftaran_id = :pid AND status_approval = 'menunggu_approval'
            FOR UPDATE
        ");
        $stmtPending->execute([':pid' => $pendaftaranId]);
        foreach ($stmtPending->fetchAll(PDO::FETCH_ASSOC) as $pend) {
            if (!empty($pend['unit_asal_id'])) {
                $affectedUppIds[] = (int)$pend['unit_asal_id'];
            }
            if (!empty($pend['unit_tujuan_id'])) {
                $affectedUppIds[] = (int)$pend['unit_tujuan_id'];
            }
            $pdo->prepare("
                UPDATE pemindahan_peserta
                SET status_approval = 'ditolak',
                    approval_catatan = 'Dibatalkan karena pendaftaran dibatalkan.',
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([(int)$pend['id']]);
        }

        // 3. Jika mahasiswa membatalkan, pastikan tidak ada reservasi 'ditahan' & draft tersisa
        if ($actorRole === 'mahasiswa') {
            $stmtHeld = $pdo->prepare("
                SELECT id, unit_pelaksana_periode_id
                FROM reservasi
                WHERE mahasiswa_id = ? AND status = 'ditahan'
                FOR UPDATE
            ");
            $stmtHeld->execute([$mahasiswaId]);
            foreach ($stmtHeld->fetchAll(PDO::FETCH_ASSOC) as $hr) {
                $pdo->prepare("UPDATE reservasi SET status = 'dibatalkan' WHERE id = ?")->execute([(int)$hr['id']]);
                if (!empty($hr['unit_pelaksana_periode_id'])) {
                    $affectedUppIds[] = (int)$hr['unit_pelaksana_periode_id'];
                }
            }
            $pdo->prepare("UPDATE mahasiswa SET draft_data = NULL, updated_at = NOW() WHERE id = ?")
                ->execute([$mahasiswaId]);
        }

        $cleanCatatan = trim((string)($catatan ?? ''));
        if ($cleanCatatan === '') {
            $cleanCatatan = $actorRole === 'mahasiswa'
                ? 'Dibatalkan oleh mahasiswa.'
                : 'Dibatalkan oleh Admin BLKA.';
        }

        // 4. Ubah status pendaftaran menjadi 'dibatalkan'
        $pdo->prepare("
            UPDATE pendaftaran
            SET status = 'dibatalkan',
                is_dipindahkan = 0,
                catatan_admin = :catatan,
                updated_at = NOW()
            WHERE id = :id
        ")->execute([
            ':catatan' => $cleanCatatan,
            ':id'      => $pendaftaranId,
        ]);

        // 5. Nonaktifkan notifikasi penetapan lama (jika sebelumnya sudah terbit)
        self::deactivatePenetapanNotifications($pdo, $pendaftaranId);

        // 6. Hitung ulang kuota seluruh unit terdampak secara terurut (anti-deadlock & idempoten)
        $uniqueUpps = array_values(array_unique(array_map('intval', array_filter($affectedUppIds))));
        sort($uniqueUpps);
        $quotaMap = [];
        foreach ($uniqueUpps as $uidRecalc) {
            $quotaMap[$uidRecalc] = PengajuanHelper::recalculateUnitQuota($pdo, $uidRecalc);
        }

        // 7. Catat log aktivitas audit
        try {
            $aksi = $actorRole === 'mahasiswa' ? 'batal_pendaftaran_mahasiswa' : 'batal_pendaftaran_admin';
            $stmtLog = $pdo->prepare("
                INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address)
                VALUES (?, ?, 'pendaftaran', ?, ?, ?)
            ");
            $stmtLog->execute([
                $actorRole === 'admin_blka' ? $actorId : null,
                $aksi,
                $pendaftaranId,
                json_encode([
                    'pendaftaran_id'    => $pendaftaranId,
                    'mahasiswa_id'      => $mahasiswaId,
                    'mahasiswa'         => $pdft['nama_snapshot'],
                    'periode_id'        => $periodeId,
                    'status_sebelumnya' => $prevStatus,
                    'upp_terdampak'     => $uniqueUpps,
                    'catatan'           => $cleanCatatan,
                ], JSON_UNESCAPED_UNICODE),
                Auth::getClientIp(),
            ]);
        } catch (\Throwable $e) {
            error_log('[batalkanPendaftaran] Gagal tulis log_aktivitas: ' . $e->getMessage());
        }

        return [
            'pendaftaran_id'    => $pendaftaranId,
            'status'            => 'dibatalkan',
            'status_sebelumnya' => $prevStatus,
            'quota_recalculated'=> $quotaMap,
        ];
    }

    /**
     * Reset aksi penetapan oleh Admin BLKA: mengembalikan status ke antrean menunggu ('diajukan',
     * atau 'pengajuan' jika Pengajuan Mandiri belum memiliki UPP) beserta sinkronisasi kuota.
     */
    public static function resetStatusKeMenunggu(
        PDO $pdo,
        int $pendaftaranId,
        int $adminId,
        ?string $catatan = null
    ): array {
        $stmt = $pdo->prepare("
            SELECT p.id, p.mahasiswa_id, p.periode_id, p.unit_pelaksana_periode_id,
                   p.unit_pelaksana_periode_asal_id, p.status, p.is_dipindahkan,
                   p.is_pengajuan, p.nama_snapshot
            FROM pendaftaran p
            WHERE p.id = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $pendaftaranId]);
        $pdft = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pdft) {
            throw new UserException("Data pendaftaran #{$pendaftaranId} tidak ditemukan.");
        }

        $prevStatus = strtolower(trim((string)$pdft['status']));
        if (in_array($prevStatus, ['diajukan', 'pengajuan'], true)) {
            throw new UserException('Status pendaftaran sudah berada di antrean menunggu verifikasi.');
        }

        $currentUppId = !empty($pdft['unit_pelaksana_periode_id']) ? (int)$pdft['unit_pelaksana_periode_id'] : null;
        $asalUppId = !empty($pdft['unit_pelaksana_periode_asal_id']) ? (int)$pdft['unit_pelaksana_periode_asal_id'] : null;
        $isPengajuan = (int)($pdft['is_pengajuan'] ?? 0) === 1;

        // Guard krusial: Pengajuan Mandiri yang belum punya UPP wajib kembali ke 'pengajuan'
        $targetStatus = ($isPengajuan && $currentUppId === null) ? 'pengajuan' : 'diajukan';

        $affectedUppIds = [];
        if ($currentUppId !== null) {
            $affectedUppIds[] = $currentUppId;
        }
        if ($asalUppId !== null) {
            $affectedUppIds[] = $asalUppId;
        }

        // Batalkan pemindahan pending jika ada
        $stmtPending = $pdo->prepare("
            SELECT id, unit_asal_id, unit_tujuan_id
            FROM pemindahan_peserta
            WHERE pendaftaran_id = :pid AND status_approval = 'menunggu_approval'
            FOR UPDATE
        ");
        $stmtPending->execute([':pid' => $pendaftaranId]);
        foreach ($stmtPending->fetchAll(PDO::FETCH_ASSOC) as $pend) {
            if (!empty($pend['unit_asal_id'])) {
                $affectedUppIds[] = (int)$pend['unit_asal_id'];
            }
            if (!empty($pend['unit_tujuan_id'])) {
                $affectedUppIds[] = (int)$pend['unit_tujuan_id'];
            }
            $pdo->prepare("
                UPDATE pemindahan_peserta
                SET status_approval = 'ditolak',
                    approval_catatan = 'Dibatalkan oleh Reset Aksi Admin BLKA.',
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([(int)$pend['id']]);
        }

        // Jika sebelumnya dipindahkan dan punya unit asal, kembalikan ke unit asal
        $wasMoved = ((int)$pdft['is_dipindahkan'] === 1 || $prevStatus === 'dipindahkan');
        $finalUppId = ($wasMoved && $asalUppId !== null) ? $asalUppId : $currentUppId;
        $cleanCatatan = trim((string)($catatan ?? ''));

        $pdo->prepare("
            UPDATE pendaftaran
            SET status = :status,
                unit_pelaksana_periode_id = :upp_id,
                unit_pelaksana_periode_asal_id = NULL,
                is_dipindahkan = 0,
                catatan_admin = :catatan,
                updated_at = NOW()
            WHERE id = :id
        ")->execute([
            ':status'  => $targetStatus,
            ':upp_id'  => $finalUppId,
            ':catatan' => $cleanCatatan !== '' ? $cleanCatatan : null,
            ':id'      => $pendaftaranId,
        ]);

        // Nonaktifkan notifikasi penetapan lama
        self::deactivatePenetapanNotifications($pdo, $pendaftaranId);

        // Hitung ulang kuota seluruh unit terdampak (urut ascending, anti-deadlock)
        $uniqueUpps = array_values(array_unique(array_map('intval', array_filter($affectedUppIds))));
        sort($uniqueUpps);
        $quotaMap = [];
        $overKuotaDetected = false;
        foreach ($uniqueUpps as $uidRecalc) {
            $q = PengajuanHelper::recalculateUnitQuota($pdo, $uidRecalc);
            $quotaMap[$uidRecalc] = $q;
            if (($q['over_kuota'] ?? 0) > 0) {
                $overKuotaDetected = true;
            }
        }

        // Catat log aktivitas audit
        try {
            $pdo->prepare("
                INSERT INTO log_aktivitas (admin_id, aksi, entitas_tipe, entitas_id, detail_json, ip_address)
                VALUES (?, 'reset_penetapan_admin', 'pendaftaran', ?, ?, ?)
            ")->execute([
                $adminId,
                $pendaftaranId,
                json_encode([
                    'pendaftaran_id'    => $pendaftaranId,
                    'mahasiswa_id'      => (int)$pdft['mahasiswa_id'],
                    'mahasiswa'         => $pdft['nama_snapshot'],
                    'periode_id'        => (int)$pdft['periode_id'],
                    'status_sebelumnya' => $prevStatus,
                    'status_baru'       => $targetStatus,
                    'upp_terdampak'     => $uniqueUpps,
                    'over_kuota'        => $overKuotaDetected,
                    'catatan'           => $cleanCatatan,
                ], JSON_UNESCAPED_UNICODE),
                Auth::getClientIp(),
            ]);
        } catch (\Throwable $e) {
            error_log('[resetStatusKeMenunggu] Gagal tulis log_aktivitas: ' . $e->getMessage());
        }

        return [
            'pendaftaran_id'     => $pendaftaranId,
            'status'             => $targetStatus,
            'status_sebelumnya'  => $prevStatus,
            'over_kuota'         => $overKuotaDetected,
            'quota_recalculated' => $quotaMap,
        ];
    }
}
