<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Migration untuk menambahkan kolom jabatan_tujuan pada tabel konfigurasi_surat
 * Menyimpan jabatan penerima surat di bawah "Kepada Yth." (mis. Executive Vice President HTD / General Manager).
 */
final class AddJabatanTujuanToKonfigurasiSurat extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('konfigurasi_surat');
        if (!$table->hasColumn('jabatan_tujuan')) {
            $table
                ->addColumn('jabatan_tujuan', 'string', [
                    'limit' => 150,
                    'null' => true,
                    'default' => 'General Manager',
                    'after' => 'perihal',
                    'comment' => 'Jabatan penerima di bawah Kepada Yth. (kosongkan jika langsung nama entitas)'
                ])
                ->update();
        }
    }
}
