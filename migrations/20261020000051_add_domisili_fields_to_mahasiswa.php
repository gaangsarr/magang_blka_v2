<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Menambahkan kolom domisili (alamat, RT/RW, wilayah administratif, koordinat peta)
 * pada tabel mahasiswa untuk penyimpanan profil & auto-fill 2 arah ke Step 3 /daftar.html.
 * Bersifat nullable dan non-destruktif; snapshot pendaftaran lama tetap utuh.
 */
final class AddDomisiliFieldsToMahasiswa extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('mahasiswa');

        if (!$table->hasColumn('alamat')) {
            $table->addColumn('alamat', 'text', [
                'null'  => true,
                'after' => 'linkedin_link',
            ]);
        }

        if (!$table->hasColumn('rt')) {
            $table->addColumn('rt', 'string', [
                'limit' => 10,
                'null'  => true,
                'after' => 'alamat',
            ]);
        }

        if (!$table->hasColumn('rw')) {
            $table->addColumn('rw', 'string', [
                'limit' => 10,
                'null'  => true,
                'after' => 'rt',
            ]);
        }

        if (!$table->hasColumn('kelurahan')) {
            $table->addColumn('kelurahan', 'string', [
                'limit' => 100,
                'null'  => true,
                'after' => 'rw',
            ]);
        }

        if (!$table->hasColumn('kecamatan')) {
            $table->addColumn('kecamatan', 'string', [
                'limit' => 100,
                'null'  => true,
                'after' => 'kelurahan',
            ]);
        }

        if (!$table->hasColumn('kota_kabupaten')) {
            $table->addColumn('kota_kabupaten', 'string', [
                'limit' => 100,
                'null'  => true,
                'after' => 'kecamatan',
            ]);
        }

        if (!$table->hasColumn('provinsi')) {
            $table->addColumn('provinsi', 'string', [
                'limit' => 100,
                'null'  => true,
                'after' => 'kota_kabupaten',
            ]);
        }

        if (!$table->hasColumn('latitude')) {
            $table->addColumn('latitude', 'decimal', [
                'precision' => 10,
                'scale'     => 7,
                'null'      => true,
                'after'     => 'provinsi',
            ]);
        }

        if (!$table->hasColumn('longitude')) {
            $table->addColumn('longitude', 'decimal', [
                'precision' => 10,
                'scale'     => 7,
                'null'      => true,
                'after'     => 'latitude',
            ]);
        }

        $table->update();
    }

    public function down(): void
    {
        $table = $this->table('mahasiswa');
        $cols = [
            'longitude',
            'latitude',
            'provinsi',
            'kota_kabupaten',
            'kecamatan',
            'kelurahan',
            'rw',
            'rt',
            'alamat',
        ];
        foreach ($cols as $col) {
            if ($table->hasColumn($col)) {
                $table->removeColumn($col);
            }
        }
        $table->update();
    }
}
