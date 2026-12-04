<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateNotifikasiTables extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('notifikasi')) {
            $notifikasi = $this->table('notifikasi', [
                'id'          => false,
                'primary_key' => ['id'],
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
            ]);

            $notifikasi
                ->addColumn('id', 'biginteger', [
                    'signed'   => false,
                    'identity' => true,
                ])
                ->addColumn('sumber', 'enum', [
                    'values'  => ['admin', 'sistem'],
                    'default' => 'admin',
                    'null'    => false,
                ])
                ->addColumn('kategori', 'enum', [
                    'values'  => ['penting', 'pendaftaran', 'pengumuman', 'dokumen', 'umum'],
                    'default' => 'umum',
                    'null'    => false,
                ])
                ->addColumn('judul', 'string', [
                    'limit' => 180,
                    'null'  => false,
                ])
                ->addColumn('isi', 'text', [
                    'null' => false,
                ])
                ->addColumn('tautan_label', 'string', [
                    'limit' => 80,
                    'null'  => true,
                ])
                ->addColumn('tautan_url', 'string', [
                    'limit' => 500,
                    'null'  => true,
                ])
                ->addColumn('is_pinned', 'boolean', [
                    'default' => 0,
                    'null'    => false,
                ])
                ->addColumn('status', 'enum', [
                    'values'  => ['draft', 'tayang', 'nonaktif'],
                    'default' => 'tayang',
                    'null'    => false,
                ])
                ->addColumn('target_tipe', 'enum', [
                    'values'  => ['semua', 'angkatan', 'jurusan', 'periode', 'mahasiswa'],
                    'default' => 'semua',
                    'null'    => false,
                ])
                ->addColumn('target_nilai', 'text', [
                    'null'    => true,
                    'comment' => 'Payload JSON target (angkatan, jurusan_ids, periode+status_list, atau nim/nama)',
                ])
                ->addColumn('mahasiswa_id', 'integer', [
                    'signed' => false,
                    'null'   => true,
                ])
                ->addColumn('periode_id', 'integer', [
                    'signed' => false,
                    'null'   => true,
                ])
                ->addColumn('ref_tipe', 'string', [
                    'limit' => 50,
                    'null'  => true,
                ])
                ->addColumn('ref_id', 'integer', [
                    'signed' => false,
                    'null'   => true,
                ])
                ->addColumn('ref_hash', 'string', [
                    'limit' => 100,
                    'null'  => true,
                ])
                ->addColumn('expired_at', 'datetime', [
                    'null' => true,
                ])
                ->addColumn('created_by', 'integer', [
                    'signed' => false,
                    'null'   => true,
                ])
                ->addColumn('published_at', 'datetime', [
                    'null' => true,
                ])
                ->addColumn('created_at', 'datetime', [
                    'default' => 'CURRENT_TIMESTAMP',
                    'null'    => false,
                ])
                ->addColumn('updated_at', 'datetime', [
                    'default' => 'CURRENT_TIMESTAMP',
                    'update'  => 'CURRENT_TIMESTAMP',
                    'null'    => false,
                ])
                ->addIndex(['status', 'target_tipe', 'published_at'], ['name' => 'idx_notif_status_target_pub'])
                ->addIndex(['mahasiswa_id', 'status', 'published_at'], ['name' => 'idx_notif_mhs_status_pub'])
                ->addIndex(['ref_tipe', 'ref_id', 'mahasiswa_id'], ['name' => 'idx_notif_ref_lookup'])
                ->addIndex(['periode_id', 'ref_tipe'], ['name' => 'idx_notif_periode_ref'])
                ->addIndex(['sumber', 'status', 'created_at'], ['name' => 'idx_notif_sumber_status'])
                ->addForeignKey('mahasiswa_id', 'mahasiswa', 'id', [
                    'delete' => 'CASCADE',
                    'update' => 'CASCADE',
                    'constraint' => 'fk_notifikasi_mahasiswa',
                ])
                ->addForeignKey('periode_id', 'periode', 'id', [
                    'delete' => 'SET_NULL',
                    'update' => 'CASCADE',
                    'constraint' => 'fk_notifikasi_periode',
                ])
                ->addForeignKey('created_by', 'admin', 'id', [
                    'delete' => 'SET_NULL',
                    'update' => 'CASCADE',
                    'constraint' => 'fk_notifikasi_admin',
                ])
                ->create();
        }

        if (!$this->hasTable('notifikasi_baca')) {
            $baca = $this->table('notifikasi_baca', [
                'id'          => false,
                'primary_key' => ['notifikasi_id', 'mahasiswa_id'],
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
            ]);

            $baca
                ->addColumn('notifikasi_id', 'biginteger', [
                    'signed' => false,
                    'null'   => false,
                ])
                ->addColumn('mahasiswa_id', 'integer', [
                    'signed' => false,
                    'null'   => false,
                ])
                ->addColumn('read_at', 'datetime', [
                    'default' => 'CURRENT_TIMESTAMP',
                    'null'    => false,
                ])
                ->addIndex(['mahasiswa_id', 'read_at'], ['name' => 'idx_notif_baca_mhs'])
                ->addForeignKey('notifikasi_id', 'notifikasi', 'id', [
                    'delete' => 'CASCADE',
                    'update' => 'CASCADE',
                    'constraint' => 'fk_notif_baca_notifikasi',
                ])
                ->addForeignKey('mahasiswa_id', 'mahasiswa', 'id', [
                    'delete' => 'CASCADE',
                    'update' => 'CASCADE',
                    'constraint' => 'fk_notif_baca_mahasiswa',
                ])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('notifikasi_baca')) {
            $this->table('notifikasi_baca')->drop()->save();
        }
        if ($this->hasTable('notifikasi')) {
            $this->table('notifikasi')->drop()->save();
        }
    }
}
