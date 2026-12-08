<?php
declare(strict_types=1);

namespace Tests;

use App\KuotaExcelHelper;
use PHPUnit\Framework\TestCase;

class KuotaExcelHelperTest extends TestCase
{
    private array $sampleJurusan;
    private array $samplePeminatan;
    private array $sampleEntities;

    protected function setUp(): void
    {
        $this->sampleJurusan = [
            ['id' => 1, 'kode' => '11', 'jenjang' => 'S1', 'nama_jurusan' => 'Teknik Elektro', 'aktif' => 1],
            ['id' => 2, 'kode' => '12', 'jenjang' => 'S1', 'nama_jurusan' => 'Teknik Mesin', 'aktif' => 1],
            ['id' => 8, 'kode' => '31', 'jenjang' => 'S1', 'nama_jurusan' => 'Teknik Informatika', 'aktif' => 1],
            ['id' => 9, 'kode' => '32', 'jenjang' => 'S1', 'nama_jurusan' => 'Sistem Informasi', 'aktif' => 1],
            ['id' => 12, 'kode' => '42', 'jenjang' => 'S1', 'nama_jurusan' => 'Teknik Industri', 'aktif' => 1],
            ['id' => 14, 'kode' => '72', 'jenjang' => 'D3', 'nama_jurusan' => 'Teknik Mesin', 'aktif' => 1],
        ];

        $this->samplePeminatan = [
            ['id' => 1, 'nama' => 'Teknik Elektro & Ketenagalistrikan', 'aktif' => 1, 'jurusan_ids' => [1]],
            ['id' => 2, 'nama' => 'Teknologi Informasi & Sistem', 'aktif' => 1, 'jurusan_ids' => [8, 9]],
            ['id' => 5, 'nama' => 'Teknik Mesin & Pemeliharaan', 'aktif' => 1, 'jurusan_ids' => [2, 14]],
        ];

        $this->sampleEntities = [
            ['id' => 10, 'nama' => 'PT PLN (Persero) UP3 Cengkareng', 'tipe' => 'unit_pelaksana', 'nama_parent' => 'UID Jakarta Raya'],
            ['id' => 11, 'nama' => 'PT PLN (Persero) UP3 Menteng', 'tipe' => 'unit_pelaksana', 'nama_parent' => 'UID Jakarta Raya'],
            ['id' => 20, 'nama' => 'ULP Kota', 'tipe' => 'unit_layanan', 'nama_parent' => 'UP3 Bandung'],
            ['id' => 21, 'nama' => 'ULP Kota', 'tipe' => 'unit_layanan', 'nama_parent' => 'UP3 Semarang'],
        ];
    }

    public function testMatchEntityExactFuzzyAmbiguousAndNew(): void
    {
        $exact = KuotaExcelHelper::matchEntity('  pt pln (persero)  up3 cengkareng ', $this->sampleEntities);
        $this->assertSame('matched', $exact['status']);
        $this->assertSame(10, $exact['entitas_id']);

        $fuzzy = KuotaExcelHelper::matchEntity('UP3 Cengkareng', $this->sampleEntities);
        $this->assertSame('fuzzy', $fuzzy['status']);
        $this->assertSame(10, $fuzzy['candidates'][0]['entitas_id']);

        $ambiguous = KuotaExcelHelper::matchEntity('ULP Kota', $this->sampleEntities);
        $this->assertSame('ambiguous', $ambiguous['status']);
        $this->assertCount(2, $ambiguous['candidates']);

        $disambiguated = KuotaExcelHelper::matchEntity('ULP Kota', $this->sampleEntities, 'UP3 Semarang');
        $this->assertSame('matched', $disambiguated['status']);
        $this->assertSame(21, $disambiguated['entitas_id']);

        $newEnt = KuotaExcelHelper::matchEntity('PT PLN Nusantara Energi Baru Nusantara', $this->sampleEntities);
        $this->assertSame('new', $newEnt['status']);
        $this->assertNull($newEnt['entitas_id']);
    }

    public function testParseProdiEmptyOpensAllProdi(): void
    {
        $res = KuotaExcelHelper::parseProdiCell('', 10, $this->sampleJurusan);
        $this->assertSame('keseluruhan', $res['tipe_kuota']);
        $this->assertTrue($res['is_all_prodi']);
        $this->assertCount(6, $res['prodi_ids']);
        $this->assertEmpty($res['errors']);
    }

    public function testParseProdiAndPeminatanPlaceholderValuesOpenAll(): void
    {
        foreach (['-', '/', 'N/A', 'Bebas', 'Semua Jurusan'] as $val) {
            $prodiRes = KuotaExcelHelper::parseProdiCell($val, 3, $this->sampleJurusan);
            $this->assertSame('keseluruhan', $prodiRes['tipe_kuota'], "Failed for prodi={$val}");
            $this->assertTrue($prodiRes['is_all_prodi'], "Failed for prodi={$val}");
            $this->assertCount(6, $prodiRes['prodi_ids'], "Failed for prodi={$val}");
            $this->assertEmpty($prodiRes['errors'], "Failed for prodi={$val}");
        }

        foreach (['-', '/', 'N/A', 'Bebas', 'Umum'] as $val) {
            $pemRes = KuotaExcelHelper::parsePeminatanCell($val, [1, 2, 8, 9, 12, 14], true, $this->samplePeminatan);
            $this->assertTrue($pemRes['is_auto'], "Failed for pem={$val}");
            $this->assertSame([1, 2, 5], $pemRes['peminatan_ids'], "Failed for pem={$val}");
            $this->assertEmpty($pemRes['errors'], "Failed for pem={$val}");
        }
    }

    public function testParseProdiKeseluruhanByNameAndCode(): void
    {
        $res = KuotaExcelHelper::parseProdiCell('Teknik Informatika, 32, D3 Teknik Mesin', 8, $this->sampleJurusan);
        $this->assertSame('keseluruhan', $res['tipe_kuota']);
        $this->assertFalse($res['is_all_prodi']);
        $this->assertSame([8, 9, 14], $res['prodi_ids']);
        $this->assertEmpty($res['errors']);
    }

    public function testParseProdiBreakdownValidAndMismatch(): void
    {
        $ok = KuotaExcelHelper::parseProdiCell('Teknik Informatika: 3, SI (2)', 5, $this->sampleJurusan);
        $this->assertSame('breakdown', $ok['tipe_kuota']);
        $this->assertSame([8 => 3, 9 => 2], $ok['prodi_allocations']);
        $this->assertEmpty($ok['errors']);

        $mismatch = KuotaExcelHelper::parseProdiCell('IF: 3, SI: 4', 5, $this->sampleJurusan);
        $this->assertSame('breakdown', $mismatch['tipe_kuota']);
        $this->assertNotEmpty($mismatch['errors']);
    }

    public function testParseProdiFlagsAmbiguousShortcutsAndMixedFormats(): void
    {
        $amb = KuotaExcelHelper::parseProdiCell('TI, TM', 5, $this->sampleJurusan);
        $this->assertCount(2, $amb['errors']);

        $mixed = KuotaExcelHelper::parseProdiCell('Teknik Informatika: 3, Sistem Informasi', 5, $this->sampleJurusan);
        $this->assertNotEmpty($mixed['errors']);
    }

    public function testParsePeminatanAutoAndExplicit(): void
    {
        $autoAll = KuotaExcelHelper::parsePeminatanCell('', [1, 2, 8, 9, 12, 14], true, $this->samplePeminatan);
        $this->assertSame([1, 2, 5], $autoAll['peminatan_ids']);
        $this->assertTrue($autoAll['is_auto']);

        $autoSpecific = KuotaExcelHelper::parsePeminatanCell('', [8, 9], false, $this->samplePeminatan);
        $this->assertSame([2], $autoSpecific['peminatan_ids']);
        $this->assertTrue($autoSpecific['is_auto']);

        $explicit = KuotaExcelHelper::parsePeminatanCell('Teknologi Informasi & Sistem, Bidang Fiktif', [8], false, $this->samplePeminatan);
        $this->assertSame([2], $explicit['peminatan_ids']);
        $this->assertCount(1, $explicit['errors']);
    }

    public function testResolveSuggestedParentAndTipe(): void
    {
        $entities = [
            ['id' => 1, 'tipe' => 'holding', 'nama' => 'PT PLN (Persero)', 'singkatan' => 'PLN Pusat', 'nama_parent' => ''],
            ['id' => 31, 'tipe' => 'unit_induk', 'nama' => 'PLN Unit Induk Distribusi Jawa Barat', 'singkatan' => 'UID JABAR', 'nama_parent' => 'PT PLN (Persero)'],
            ['id' => 100, 'tipe' => 'unit_pelaksana', 'nama' => 'PLN UP3 Bandung', 'singkatan' => 'UP3 Bandung', 'nama_parent' => 'PLN Unit Induk Distribusi Jawa Barat'],
        ];

        $childOfUid = KuotaExcelHelper::resolveSuggestedParent('PLN Unit Induk Distribusi Jawa Barat', 'PLN UP3 Baru', $entities);
        $this->assertSame(31, $childOfUid['parent']['id']);
        $this->assertSame('unit_pelaksana', $childOfUid['suggested_tipe']);

        $childOfUp3 = KuotaExcelHelper::resolveSuggestedParent('PLN UP3 Bandung', 'PLN ULP Baru', $entities);
        $this->assertSame(100, $childOfUp3['parent']['id']);
        $this->assertSame('unit_layanan', $childOfUp3['suggested_tipe']);

        $empty = KuotaExcelHelper::resolveSuggestedParent('-', 'Kantor Tanpa Parent', $entities);
        $this->assertNull($empty['parent']);
        $this->assertSame('', $empty['suggested_tipe']);
    }
}
