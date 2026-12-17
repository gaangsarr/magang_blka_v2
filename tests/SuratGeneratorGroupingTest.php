<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use App\SuratGenerator;

class SuratGeneratorGroupingTest extends TestCase
{
    private function buildSampleEntitasMap(): array
    {
        return [
            1 => [
                'id' => 1,
                'tipe' => 'holding',
                'parent_id' => null,
                'nama' => 'PT PLN (Persero)',
                'singkatan' => 'PLN Pusat',
                'alamat' => 'Jl. Trunojoyo Blok M-I No. 135, Jakarta Selatan',
            ],
            13 => [
                'id' => 13,
                'tipe' => 'holding',
                'parent_id' => null,
                'nama' => 'PLN Pusat Pendidikan & Pelatihan',
                'singkatan' => 'Pusdiklat',
                'alamat' => 'Jl. RM. Harsono No. 59, Ragunan',
            ],
            14 => [
                'id' => 14,
                'tipe' => 'holding',
                'parent_id' => null,
                'nama' => 'PLN Pusat Sertifikasi',
                'singkatan' => 'Pusertif',
                'alamat' => 'Jl. Laboratorium No. 1, Duren Tiga',
            ],
            72 => [
                'id' => 72,
                'tipe' => 'unit_pelaksana',
                'parent_id' => 13,
                'nama' => 'PLN UPDL JAKARTA',
                'singkatan' => 'UPDL JAKARTA',
                'alamat' => 'Jl. Letjen S. Parman No. 27 Slipi',
            ],
            31 => [
                'id' => 31,
                'tipe' => 'unit_induk',
                'parent_id' => 1,
                'nama' => 'PLN Unit Induk Distribusi Jawa Barat',
                'singkatan' => 'UID JABAR',
                'alamat' => 'Jl. Asia Afrika No. 63, Bandung',
            ],
            111 => [
                'id' => 111,
                'tipe' => 'unit_pelaksana',
                'parent_id' => 31,
                'nama' => 'PLN UP3 BANDUNG',
                'singkatan' => 'UP3 BANDUNG',
                'alamat' => 'Jl. Soekarno Hatta No. 436, Bandung',
            ],
            522 => [
                'id' => 522,
                'tipe' => 'unit_layanan',
                'parent_id' => 111,
                'nama' => 'PLN ULP Bandung Timur',
                'singkatan' => 'ULP Bandung Timur',
                'alamat' => 'Bandung Timur',
            ],
            18 => [
                'id' => 18,
                'tipe' => 'subholding',
                'parent_id' => 1,
                'nama' => 'PT PLN Nusantara Power',
                'singkatan' => 'PLN NP',
                'alamat' => 'Jl. Ketintang Baru No. 11, Surabaya',
            ],
            1801 => [
                'id' => 1801,
                'tipe' => 'unit_induk',
                'parent_id' => 18,
                'nama' => 'PLN Nusantara Power UP Paiton',
                'singkatan' => 'UP PAITON',
                'alamat' => 'Paiton, Probolinggo',
            ],
            1802 => [
                'id' => 1802,
                'tipe' => 'anak_perusahaan',
                'parent_id' => 18,
                'nama' => 'PT Nusantara Power Construction',
                'singkatan' => 'NPC',
                'alamat' => 'Surabaya',
            ],
            1803 => [
                'id' => 1803,
                'tipe' => 'unit_pelaksana',
                'parent_id' => 1802,
                'nama' => 'NPC Unit Proyek Jawa',
                'singkatan' => 'NPC JAWA',
                'alamat' => 'Jakarta',
            ],
            19 => [
                'id' => 19,
                'tipe' => 'subholding',
                'parent_id' => 1,
                'nama' => 'PT PLN Indonesia Power',
                'singkatan' => 'PLN IP',
                'alamat' => 'Jl. Jend. Gatot Subroto Kav. 18, Jakarta',
            ],
            1901 => [
                'id' => 1901,
                'tipe' => 'unit_induk',
                'parent_id' => 19,
                'nama' => 'PLN Indonesia Power UBP Suralaya',
                'singkatan' => 'UBP SURALAYA',
                'alamat' => 'Cilegon, Banten',
            ],
            1902 => [
                'id' => 1902,
                'tipe' => 'unit_pelaksana',
                'parent_id' => 1901,
                'nama' => 'UBP Suralaya Sub Unit Pemeliharaan',
                'singkatan' => 'UBP SLA HAR',
                'alamat' => 'Cilegon, Banten',
            ],
            21 => [
                'id' => 21,
                'tipe' => 'subholding',
                'parent_id' => 1,
                'nama' => 'PT PLN Icon Plus',
                'singkatan' => 'PLN ICON',
                'alamat' => 'Jl. KH. Abdul Rochim No. 1, Jakarta',
            ],
            2101 => [
                'id' => 2101,
                'tipe' => 'unit_induk',
                'parent_id' => 21,
                'nama' => 'SBU Regional Jawa Bagian Barat',
                'singkatan' => 'SBU JBB',
                'alamat' => 'Bandung',
            ],
            22 => [
                'id' => 22,
                'tipe' => 'anak_perusahaan',
                'parent_id' => 1,
                'nama' => 'PT PLN Batam',
                'singkatan' => 'PLN BATAM',
                'alamat' => 'Jl. Engku Putri No. 3, Batam',
            ],
            2201 => [
                'id' => 2201,
                'tipe' => 'unit_induk',
                'parent_id' => 22,
                'nama' => 'Unit Bisnis Pelayanan Batam',
                'singkatan' => 'UBP BATAM',
                'alamat' => 'Batam Center',
            ],
            1295 => [
                'id' => 1295,
                'tipe' => 'holding',
                'parent_id' => null,
                'nama' => 'PT Mitra Non PLN',
                'singkatan' => 'MITRA',
                'alamat' => 'Jakarta',
            ],
            1299 => [
                'id' => 1299,
                'tipe' => 'holding',
                'parent_id' => null,
                'nama' => 'UIK DWIPANTARA',
                'singkatan' => '',
                'alamat' => 'Gedung ex Pusenlis lt. 3, Jl. KS Tubun I No.2, Jakarta Barat',
            ],
            1300 => [
                'id' => 1300,
                'tipe' => 'unit_induk',
                'parent_id' => 1299,
                'nama' => 'UPDK Dwipantara 1',
                'singkatan' => 'UPDK 1',
                'alamat' => 'Jakarta Barat',
            ],
            1301 => [
                'id' => 1301,
                'tipe' => 'unit_pelaksana',
                'parent_id' => 1300,
                'nama' => 'ULPLTD Dwipantara A',
                'singkatan' => 'ULPLTD A',
                'alamat' => 'Jakarta Barat',
            ],
        ];
    }

    public function testHoldingPlnPusatConsolidatesPusatUidUp3Ulp(): void
    {
        $map = $this->buildSampleEntitasMap();
        $pln = SuratGenerator::findCanonicalPlnHolding($map);
        $this->assertNotNull($pln);
        $this->assertSame(1, $pln['id']);

        // Langsung di PT PLN (Persero)
        $resDirect = SuratGenerator::resolvePlacementHierarchy(1, $map, $pln);
        $this->assertSame(1, $resDirect['target']['id']);
        $this->assertSame('Holding', $resDirect['target']['kategori_label']);
        $this->assertSame(1, $resDirect['lampiran_group']['id']);
        $this->assertTrue($resDirect['lampiran_group']['is_direct_target']);

        // Pusdiklat (tipe holding, parent_id NULL) -> masuk PLN Pusat, grup Pusdiklat
        $resPusdiklat = SuratGenerator::resolvePlacementHierarchy(13, $map, $pln);
        $this->assertSame(1, $resPusdiklat['target']['id']);
        $this->assertSame(13, $resPusdiklat['lampiran_group']['id']);
        $this->assertFalse($resPusdiklat['lampiran_group']['is_direct_target']);

        // UPDL Jakarta di bawah Pusdiklat -> masuk PLN Pusat, grup Pusdiklat
        $resUpdl = SuratGenerator::resolvePlacementHierarchy(72, $map, $pln);
        $this->assertSame(1, $resUpdl['target']['id']);
        $this->assertSame(13, $resUpdl['lampiran_group']['id']);
        $this->assertSame('PLN Pusat Pendidikan & Pelatihan', $resUpdl['lampiran_group']['nama']);

        // Pusertif -> masuk PLN Pusat, grup Pusertif
        $resPusertif = SuratGenerator::resolvePlacementHierarchy(14, $map, $pln);
        $this->assertSame(1, $resPusertif['target']['id']);
        $this->assertSame(14, $resPusertif['lampiran_group']['id']);

        // UID -> UP3 -> ULP semuanya masuk PLN Pusat, grup UID Jabar
        foreach ([31, 111, 522] as $id) {
            $res = SuratGenerator::resolvePlacementHierarchy($id, $map, $pln);
            $this->assertSame(1, $res['target']['id']);
            $this->assertSame(31, $res['lampiran_group']['id']);
            $this->assertSame('PLN Unit Induk Distribusi Jawa Barat', $res['lampiran_group']['nama']);
        }

        // UIK DWIPANTARA yang diinput sebagai tipe 'holding' tanpa awalan "PLN" dan tanpa singkatan,
        // beserta seluruh sub-unit di bawahnya -> masuk PLN Pusat, grup UIK DWIPANTARA
        foreach ([1299, 1300, 1301] as $id) {
            $res = SuratGenerator::resolvePlacementHierarchy($id, $map, $pln);
            $this->assertSame(1, $res['target']['id']);
            $this->assertSame('Holding', $res['target']['kategori_label']);
            $this->assertSame(1299, $res['lampiran_group']['id']);
            $this->assertSame('UIK DWIPANTARA', $res['lampiran_group']['nama']);
            $this->assertFalse($res['lampiran_group']['is_direct_target']);
        }
    }

    public function testSubholdingConsolidatesUbpUpNpcSbuAndDescendants(): void
    {
        $map = $this->buildSampleEntitasMap();
        $pln = SuratGenerator::findCanonicalPlnHolding($map);

        // Indonesia Power langsung
        $resIp = SuratGenerator::resolvePlacementHierarchy(19, $map, $pln);
        $this->assertSame(19, $resIp['target']['id']);
        $this->assertSame('Sub Holding', $resIp['target']['kategori_label']);
        $this->assertTrue($resIp['lampiran_group']['is_direct_target']);

        // UBP Suralaya dan unit di bawahnya -> masuk Indonesia Power, grup UBP Suralaya
        foreach ([1901, 1902] as $id) {
            $res = SuratGenerator::resolvePlacementHierarchy($id, $map, $pln);
            $this->assertSame(19, $res['target']['id']);
            $this->assertSame(1901, $res['lampiran_group']['id']);
            $this->assertFalse($res['lampiran_group']['is_direct_target']);
        }

        // Nusantara Power: UP Paiton, NPC (anak_perusahaan di bawah subholding), dan unit di bawah NPC
        $resUp = SuratGenerator::resolvePlacementHierarchy(1801, $map, $pln);
        $this->assertSame(18, $resUp['target']['id']);
        $this->assertSame(1801, $resUp['lampiran_group']['id']);

        foreach ([1802, 1803] as $id) {
            $resNpc = SuratGenerator::resolvePlacementHierarchy($id, $map, $pln);
            $this->assertSame(18, $resNpc['target']['id']);
            $this->assertSame(1802, $resNpc['lampiran_group']['id']);
            $this->assertSame('PT Nusantara Power Construction', $resNpc['lampiran_group']['nama']);
        }

        // ICON+ -> SBU
        $resSbu = SuratGenerator::resolvePlacementHierarchy(2101, $map, $pln);
        $this->assertSame(21, $resSbu['target']['id']);
        $this->assertSame(2101, $resSbu['lampiran_group']['id']);
    }

    public function testAnakPerusahaanAndNonPlnHoldingIsolation(): void
    {
        $map = $this->buildSampleEntitasMap();
        $pln = SuratGenerator::findCanonicalPlnHolding($map);

        // Anak Perusahaan langsung di bawah Holding (PLN Batam) & turunannya
        $resBatam = SuratGenerator::resolvePlacementHierarchy(22, $map, $pln);
        $this->assertSame(22, $resBatam['target']['id']);
        $this->assertSame('Anak Perusahaan', $resBatam['target']['kategori_label']);
        $this->assertTrue($resBatam['lampiran_group']['is_direct_target']);

        $resBatamChild = SuratGenerator::resolvePlacementHierarchy(2201, $map, $pln);
        $this->assertSame(22, $resBatamChild['target']['id']);
        $this->assertSame(2201, $resBatamChild['lampiran_group']['id']);
        $this->assertFalse($resBatamChild['lampiran_group']['is_direct_target']);

        // Holding non-PLN tidak ikut masuk ke PT PLN (Persero)
        $resOther = SuratGenerator::resolvePlacementHierarchy(1295, $map, $pln);
        $this->assertSame(1295, $resOther['target']['id']);
        $this->assertSame('Mitra Lainnya', $resOther['target']['kategori_label']);
        $this->assertSame(4, $resOther['target']['sort_rank']);
    }

    public function testCycleProtectionDoesNotInfiniteLoop(): void
    {
        $cyclicMap = [
            100 => ['id' => 100, 'tipe' => 'unit_induk', 'parent_id' => 101, 'nama' => 'Unit A', 'singkatan' => 'UA', 'alamat' => ''],
            101 => ['id' => 101, 'tipe' => 'unit_pelaksana', 'parent_id' => 100, 'nama' => 'Unit B', 'singkatan' => 'UB', 'alamat' => ''],
        ];
        $res = SuratGenerator::resolvePlacementHierarchy(100, $cyclicMap, null);
        $this->assertNotNull($res);
        $this->assertSame(101, $res['target']['id']);
    }

    public function testFormatLampiranTitleHandlesPtWithoutPln(): void
    {
        $this->assertSame(
            ['DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI', 'PT PLN (PERSERO)'],
            SuratGenerator::formatLampiranTitle('PT PLN (Persero)')
        );
        $this->assertSame(
            ['DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI', 'PT PLN INDONESIA POWER'],
            SuratGenerator::formatLampiranTitle('PT PLN Indonesia Power')
        );
        $this->assertSame(
            ['DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI', 'PT HALEYORA POWER'],
            SuratGenerator::formatLampiranTitle('PT Haleyora Power')
        );
        $this->assertSame(
            ['DAFTAR NAMA MAHASISWA MAGANG MBKM PLN GROUP DI', 'PT ENERGI MANAJEMEN INDONESIA'],
            SuratGenerator::formatLampiranTitle('PT Energi Manajemen Indonesia')
        );
    }

    public function testHeaderTableRespectsJabatanTujuan(): void
    {
        $xmlWithRole = SuratGenerator::buildHeaderTableXml(
            '001/Srt/1/D0/12/2026',
            'Jakarta, 16 Desember 2026',
            'Penyampaian Penempatan',
            'PT PLN (Persero)',
            'Jl. Trunojoyo Blok M-I No. 135',
            'Executive Vice President HTD'
        );
        $this->assertStringContainsString('Executive Vice President HTD', $xmlWithRole);
        $this->assertStringNotContainsString('General Manager', $xmlWithRole);
        $this->assertValidXmlFragment($xmlWithRole);

        $xmlNoRole = SuratGenerator::buildHeaderTableXml(
            '001/Srt/1/D0/12/2026',
            'Jakarta, 16 Desember 2026',
            'Penyampaian Penempatan',
            'PT PLN Indonesia Power',
            'Jl. Jend. Gatot Subroto Kav. 18',
            ''
        );
        $this->assertStringNotContainsString('General Manager', $xmlNoRole);
        $this->assertStringContainsString('PT PLN Indonesia Power', $xmlNoRole);
        $this->assertValidXmlFragment($xmlNoRole);
    }

    public function testBuildLampiranSectionsXmlSplitsSubTablesAndResetsNumbering(): void
    {
        $students = [
            [
                'nim' => '202331001',
                'nama' => 'Budi Santoso',
                'jenis_kelamin' => 'L',
                'no_hp' => '0812000001',
                'alamat_domisili' => 'Jakarta',
                'ipk' => '3.75',
                'jumlah_sks' => '110',
                'peminatan' => 'Sistem Tenaga',
                'lokasi_magang' => 'PLN UPDL JAKARTA',
                'lampiran_group_id' => 13,
                'lampiran_group_nama' => 'PLN Pusat Pendidikan & Pelatihan',
                'lampiran_group_is_direct' => false,
            ],
            [
                'nim' => '202331002',
                'nama' => 'Citra Dewi',
                'jenis_kelamin' => 'P',
                'no_hp' => '0812000002',
                'alamat_domisili' => 'Bandung',
                'ipk' => '3.80',
                'jumlah_sks' => '112',
                'peminatan' => 'Distribusi',
                'lokasi_magang' => 'PLN UP3 BANDUNG',
                'lampiran_group_id' => 31,
                'lampiran_group_nama' => 'PLN Unit Induk Distribusi Jawa Barat',
                'lampiran_group_is_direct' => false,
            ],
            [
                'nim' => '202331003',
                'nama' => 'Dian Pratama',
                'jenis_kelamin' => 'L',
                'no_hp' => '0812000003',
                'alamat_domisili' => 'Bandung',
                'ipk' => '3.65',
                'jumlah_sks' => '108',
                'peminatan' => 'Distribusi',
                'lokasi_magang' => 'PLN ULP Bandung Timur',
                'lampiran_group_id' => 31,
                'lampiran_group_nama' => 'PLN Unit Induk Distribusi Jawa Barat',
                'lampiran_group_is_direct' => false,
            ],
        ];

        $xml = SuratGenerator::buildLampiranSectionsXml($students);
        $this->assertValidXmlFragment($xml);

        // Dua sub-tabel terpisah, dengan 1 pageBreakBefore pada sub-tabel ke-2 (bukan pada sub-tabel pertama)
        $this->assertSame(2, substr_count($xml, '<w:tbl '));
        $this->assertSame(1, substr_count($xml, '<w:pageBreakBefore/>'));
        $this->assertStringContainsString('1. PLN Pusat Pendidikan &amp; Pelatihan (1 Mahasiswa)', $xml);
        $this->assertStringContainsString('2. PLN Unit Induk Distribusi Jawa Barat (2 Mahasiswa)', $xml);
        $this->assertStringContainsString('<w:keepNext/>', $xml);

        // Nomor urut reset mulai dari 1 di tiap sub-tabel (total 2 sel berisi ">1<")
        $this->assertSame(2, substr_count($xml, '<w:t>1</w:t>'));
        $this->assertSame(1, substr_count($xml, '<w:t>2</w:t>'));

        // Jika hanya 1 grup dan langsung di entitas target -> cetak 1 tabel tanpa sub-heading duplikat
        $directOnly = [[
            'nim' => '202331009',
            'nama' => 'Eka Putri',
            'jenis_kelamin' => 'P',
            'no_hp' => '0812000009',
            'alamat_domisili' => 'Batam',
            'ipk' => '3.90',
            'jumlah_sks' => '114',
            'peminatan' => 'IT',
            'lokasi_magang' => 'PT PLN Batam',
            'lampiran_group_id' => 22,
            'lampiran_group_nama' => 'PT PLN Batam',
            'lampiran_group_is_direct' => true,
        ]];
        $directXml = SuratGenerator::buildLampiranSectionsXml($directOnly);
        $this->assertValidXmlFragment($directXml);
        $this->assertSame(1, substr_count($directXml, '<w:tbl '));
        $this->assertStringNotContainsString('Kantor Pusat', $directXml);
    }

    private function assertValidXmlFragment(string $xmlFragment): void
    {
        $wrapped = '<root xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' . $xmlFragment . '</root>';
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($wrapped);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $this->assertTrue($ok, 'XML fragment invalid: ' . json_encode(array_map(static fn($e) => $e->message, $errors)));
    }
}
