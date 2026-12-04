<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddPengajuanKuotaSupport extends AbstractMigration
{
    public function up(): void
    {
        // 1. Tambah penanda is_pengajuan pada reservasi
        $reservasi = $this->table('reservasi');
        if (!$reservasi->hasColumn('is_pengajuan')) {
            $reservasi
                ->addColumn('is_pengajuan', 'boolean', [
                    'default' => 0,
                    'null'    => false,
                    'after'   => 'jurusan_id',
                    'comment' => '1 jika reservasi menahan slot pengajuan 50% (tidak memotong kuota reguler)',
                ])
                ->addIndex(
                    ['unit_pelaksana_periode_id', 'is_pengajuan', 'status', 'expired_at'],
                    ['name' => 'idx_res_upp_pengajuan_status']
                )
                ->update();
        }

        // 2. Tambah kolom data pengajuan & verifikasi PIC pada pendaftaran
        $pendaftaran = $this->table('pendaftaran');
        $changed = false;

        if (!$pendaftaran->hasColumn('is_pengajuan')) {
            $pendaftaran->addColumn('is_pengajuan', 'boolean', [
                'default' => 0,
                'null'    => false,
                'after'   => 'is_dipindahkan',
                'comment' => '1 jika berasal dari jalur pengajuan tambahan kuota mahasiswa',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_pic_nama')) {
            $pendaftaran->addColumn('pengajuan_pic_nama', 'string', [
                'limit' => 150,
                'null'  => true,
                'after' => 'is_pengajuan',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_pic_kontak')) {
            $pendaftaran->addColumn('pengajuan_pic_kontak', 'string', [
                'limit' => 30,
                'null'  => true,
                'after' => 'pengajuan_pic_nama',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_pic_jabatan')) {
            $pendaftaran->addColumn('pengajuan_pic_jabatan', 'string', [
                'limit' => 100,
                'null'  => true,
                'after' => 'pengajuan_pic_kontak',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_bukti_link')) {
            $pendaftaran->addColumn('pengajuan_bukti_link', 'text', [
                'null'  => true,
                'after' => 'pengajuan_pic_jabatan',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_catatan')) {
            $pendaftaran->addColumn('pengajuan_catatan', 'text', [
                'null'  => true,
                'after' => 'pengajuan_bukti_link',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_diproses_oleh')) {
            $pendaftaran->addColumn('pengajuan_diproses_oleh', 'integer', [
                'signed' => false,
                'null'   => true,
                'after'  => 'pengajuan_catatan',
            ]);
            $changed = true;
        }
        if (!$pendaftaran->hasColumn('pengajuan_diproses_at')) {
            $pendaftaran->addColumn('pengajuan_diproses_at', 'datetime', [
                'null'  => true,
                'after' => 'pengajuan_diproses_oleh',
            ]);
            $changed = true;
        }

        if ($changed) {
            if (!$pendaftaran->hasIndex(['periode_id', 'is_pengajuan', 'status'])) {
                $pendaftaran->addIndex(['periode_id', 'is_pengajuan', 'status'], ['name' => 'idx_pdft_periode_pengajuan_status']);
            }
            $pendaftaran->update();
        }

        // 3. Seed pengaturan toggle & persentase pengajuan (idempoten)
        $this->execute("
            INSERT IGNORE INTO pengaturan (kunci, nilai, deskripsi) VALUES
            ('pengajuan_kuota_aktif', '1', 'Aktifkan fitur pengajuan tambahan kuota oleh mahasiswa saat kuota reguler habis atau prodi belum terdaftar (1=Aktif, 0=Nonaktif)'),
            ('pengajuan_kuota_persen', '50', 'Persentase batas maksimal pengajuan tambahan kuota dari kuota asli unit (default 50%, minimal 1 slot jika kuota asli = 1)')
        ");
    }

    public function down(): void
    {
        $this->execute("DELETE FROM pengaturan WHERE kunci IN ('pengajuan_kuota_aktif', 'pengajuan_kuota_persen')");

        $pendaftaran = $this->table('pendaftaran');
        if ($pendaftaran->hasIndex(['periode_id', 'is_pengajuan', 'status'])) {
            $pendaftaran->removeIndex(['periode_id', 'is_pengajuan', 'status'])->update();
        }
        foreach ([
            'pengajuan_diproses_at',
            'pengajuan_diproses_oleh',
            'pengajuan_catatan',
            'pengajuan_bukti_link',
            'pengajuan_pic_jabatan',
            'pengajuan_pic_kontak',
            'pengajuan_pic_nama',
            'is_pengajuan',
        ] as $col) {
            if ($pendaftaran->hasColumn($col)) {
                $pendaftaran->removeColumn($col);
            }
        }
        $pendaftaran->update();

        $reservasi = $this->table('reservasi');
        if ($reservasi->hasIndex(['unit_pelaksana_periode_id', 'is_pengajuan', 'status', 'expired_at'])) {
            $reservasi->removeIndex(['unit_pelaksana_periode_id', 'is_pengajuan', 'status', 'expired_at'])->update();
        }
        if ($reservasi->hasColumn('is_pengajuan')) {
            $reservasi->removeColumn('is_pengajuan')->update();
        }
    }
}
