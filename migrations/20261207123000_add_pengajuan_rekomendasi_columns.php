<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddPengajuanRekomendasiColumns extends AbstractMigration
{
    public function up(): void
    {
        $pendaftaran = $this->table('pendaftaran');
        $changed = false;

        if (!$pendaftaran->hasColumn('pengajuan_entitas_id')) {
            $pendaftaran->addColumn('pengajuan_entitas_id', 'integer', [
                'signed'  => false,
                'null'    => true,
                'after'   => 'pengajuan_catatan',
                'comment' => 'Entitas tujuan pilihan mahasiswa pada jalur Pengajuan (bisa tanpa UPP / kuota 0)',
            ]);
            $changed = true;
        }

        if (!$pendaftaran->hasColumn('pengajuan_unit_baru_nama')) {
            $pendaftaran->addColumn('pengajuan_unit_baru_nama', 'string', [
                'limit'   => 255,
                'null'    => true,
                'after'   => 'pengajuan_entitas_id',
                'comment' => 'Usulan nama unit/kantor baru jika tidak ditemukan di entitas_perusahaan',
            ]);
            $changed = true;
        }

        if (!$pendaftaran->hasColumn('pengajuan_unit_baru_alamat')) {
            $pendaftaran->addColumn('pengajuan_unit_baru_alamat', 'text', [
                'null'    => true,
                'after'   => 'pengajuan_unit_baru_nama',
                'comment' => 'Alamat kantor usulan unit baru dari mahasiswa',
            ]);
            $changed = true;
        }

        if ($changed) {
            if (!$pendaftaran->hasIndex(['pengajuan_entitas_id'])) {
                $pendaftaran->addIndex(['pengajuan_entitas_id'], ['name' => 'idx_pdft_pengajuan_entitas']);
            }
            $pendaftaran->update();
        }

        // Tambah FK ke entitas_perusahaan secara idempoten
        $fkExists = $this->fetchRow("
            SELECT CONSTRAINT_NAME
            FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'pendaftaran'
              AND CONSTRAINT_NAME = 'fk_pdft_pengajuan_entitas'
            LIMIT 1
        ");
        if (!$fkExists) {
            $this->execute("
                ALTER TABLE pendaftaran
                ADD CONSTRAINT fk_pdft_pengajuan_entitas
                FOREIGN KEY (pengajuan_entitas_id) REFERENCES entitas_perusahaan(id)
                ON DELETE SET NULL ON UPDATE CASCADE
            ");
        }

        // Perbarui deskripsi toggle fitur pengajuan
        $this->execute("
            UPDATE pengaturan
            SET deskripsi = 'Aktifkan halaman Pengajuan Mahasiswa (jalur Surat Rekomendasi) saat periode dibuka (1=Aktif, 0=Nonaktif)'
            WHERE kunci = 'pengajuan_kuota_aktif'
        ");
    }

    public function down(): void
    {
        $fkExists = $this->fetchRow("
            SELECT CONSTRAINT_NAME
            FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'pendaftaran'
              AND CONSTRAINT_NAME = 'fk_pdft_pengajuan_entitas'
            LIMIT 1
        ");
        if ($fkExists) {
            $this->execute('ALTER TABLE pendaftaran DROP FOREIGN KEY fk_pdft_pengajuan_entitas');
        }

        $pendaftaran = $this->table('pendaftaran');
        if ($pendaftaran->hasIndex(['pengajuan_entitas_id'])) {
            $pendaftaran->removeIndex(['pengajuan_entitas_id'])->update();
        }

        foreach (['pengajuan_unit_baru_alamat', 'pengajuan_unit_baru_nama', 'pengajuan_entitas_id'] as $col) {
            if ($pendaftaran->hasColumn($col)) {
                $pendaftaran->removeColumn($col);
            }
        }
        $pendaftaran->update();
    }
}
