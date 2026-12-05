<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddProfileFieldsToMahasiswa extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('mahasiswa');
        $changed = false;

        if (!$table->hasColumn('no_hp')) {
            $table->addColumn('no_hp', 'string', [
                'limit'   => 20,
                'null'    => true,
                'after'   => 'jenis_kelamin',
                'comment' => 'Nomor HP / WhatsApp tersimpan di profil mahasiswa',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('ipk')) {
            $table->addColumn('ipk', 'decimal', [
                'precision' => 3,
                'scale'     => 2,
                'null'      => true,
                'after'     => 'no_hp',
                'comment'   => 'IPK terakhir tersimpan di profil mahasiswa',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('jumlah_sks')) {
            $table->addColumn('jumlah_sks', 'smallinteger', [
                'signed'  => false,
                'null'    => true,
                'after'   => 'ipk',
                'comment' => 'Jumlah SKS tempuh tersimpan di profil mahasiswa',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('transkrip_link')) {
            $table->addColumn('transkrip_link', 'string', [
                'limit'   => 500,
                'null'    => true,
                'after'   => 'jumlah_sks',
                'comment' => 'Tautan publik transkrip nilai mahasiswa untuk auto-fill pendaftaran',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('cv_link')) {
            $table->addColumn('cv_link', 'string', [
                'limit'   => 500,
                'null'    => true,
                'after'   => 'transkrip_link',
                'comment' => 'Tautan publik CV mahasiswa untuk auto-fill pendaftaran',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('porto_link')) {
            $table->addColumn('porto_link', 'string', [
                'limit'   => 500,
                'null'    => true,
                'after'   => 'cv_link',
                'comment' => 'Tautan publik portofolio mahasiswa (opsional) untuk auto-fill pendaftaran',
            ]);
            $changed = true;
        }
        if (!$table->hasColumn('linkedin_link')) {
            $table->addColumn('linkedin_link', 'string', [
                'limit'   => 500,
                'null'    => true,
                'after'   => 'porto_link',
                'comment' => 'Tautan profil LinkedIn mahasiswa untuk auto-fill pendaftaran',
            ]);
            $changed = true;
        }

        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('mahasiswa');
        $changed = false;
        foreach (['linkedin_link', 'porto_link', 'cv_link', 'transkrip_link', 'jumlah_sks', 'ipk', 'no_hp'] as $col) {
            if ($table->hasColumn($col)) {
                $table->removeColumn($col);
                $changed = true;
            }
        }
        if ($changed) {
            $table->update();
        }
    }
}
