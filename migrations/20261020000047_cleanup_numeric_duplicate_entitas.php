<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Membersihkan 58 entitas duplikat bernama angka (PLN 37.x.x & PLN 38.x.x) hasil salah kolom impor Excel lama.
 * Seluruh 58 unit tersebut sudah memiliki data asli sebagai unit_layanan (PLN PB.* & PLN ULTG *).
 *
 * Aman & idempoten untuk server lokal maupun produksi:
 * - Jika belum dipakai pendaftaran/reservasi/child: hapus bersih permanen.
 * - Jika sudah pernah dipakai pendaftaran/reservasi di produksi: nonaktifkan saja tanpa menghapus data mahasiswa.
 */
final class CleanupNumericDuplicateEntitas extends AbstractMigration
{
    public function up(): void
    {
        $rows = $this->fetchAll("
            SELECT id
            FROM entitas_perusahaan
            WHERE nama REGEXP '^PLN [0-9]+\\.[0-9]+'
        ");

        if (empty($rows)) {
            return;
        }

        foreach ($rows as $row) {
            $id = (int)$row['id'];

            $hasChild = (int)($this->fetchRow("SELECT COUNT(*) AS c FROM entitas_perusahaan WHERE parent_id = {$id}")['c'] ?? 0) > 0;
            $hasPendaftaran = (int)($this->fetchRow("
                SELECT COUNT(*) AS c
                FROM pendaftaran p
                JOIN unit_pelaksana_periode u ON u.id = p.unit_pelaksana_periode_id
                WHERE u.entitas_id = {$id}
            ")['c'] ?? 0) > 0;
            $hasReservasi = (int)($this->fetchRow("
                SELECT COUNT(*) AS c
                FROM reservasi r
                JOIN unit_pelaksana_periode u ON u.id = r.unit_pelaksana_periode_id
                WHERE u.entitas_id = {$id}
            ")['c'] ?? 0) > 0;

            if ($hasChild || $hasPendaftaran || $hasReservasi) {
                $this->execute("UPDATE unit_pelaksana_periode SET aktif = 0 WHERE entitas_id = {$id}");
                $this->execute("UPDATE entitas_perusahaan SET aktif = 0, menerima_magang = 0 WHERE id = {$id}");
                continue;
            }

            $this->execute("DELETE FROM unit_pelaksana_periode WHERE entitas_id = {$id}");
            $this->execute("DELETE FROM unit_jurusan WHERE entitas_id = {$id}");
            $this->execute("DELETE FROM unit_peminatan WHERE entitas_id = {$id}");
            $this->execute("DELETE FROM admin WHERE entitas_id = {$id} AND role = 'admin_perusahaan'");
            $this->execute("DELETE FROM entitas_perusahaan WHERE id = {$id}");
        }
    }

    public function down(): void
    {
        // Tidak mengembalikan data duplikat salah impor.
    }
}
