<?php

declare(strict_types=1);

namespace Tests;

use App\MahasiswaProfileHelper;
use App\UserException;
use PHPUnit\Framework\TestCase;

final class MahasiswaProfileHelperTest extends TestCase
{
    public function testValidateAndNormalizeHandlesValidAndPartialInputs(): void
    {
        $res = MahasiswaProfileHelper::validateAndNormalize([
            'nama'          => '  Budi Santoso  ',
            'jenis_kelamin' => 'l',
            'no_hp'         => '0812-3456-7890',
            'ipk'           => '3,75',
            'jumlah_sks'    => '110',
            'transkrip_link'=> 'https://drive.google.com/file/d/abc/view',
            'cv_link'       => '',
            'porto_link'    => '',
            'linkedin_link' => 'www.linkedin.com/in/budisantoso',
            'alamat_lengkap'=> 'Jl. Menara PLN No. 1',
            'rt'            => '004',
            'rw'            => '010',
            'provinsi'      => 'DKI Jakarta',
            'kota_kabupaten'=> 'Kota Jakarta Barat',
            'kecamatan'     => 'Cengkareng',
            'kelurahan'     => 'Duri Kosambi',
            'lat'           => '-6.1683295',
            'lng'           => '106.7263842',
        ]);

        $this->assertSame('Budi Santoso', $res['nama']);
        $this->assertSame('L', $res['jenis_kelamin']);
        $this->assertSame('081234567890', $res['no_hp']);
        $this->assertSame(3.75, $res['ipk']);
        $this->assertSame(110, $res['jumlah_sks']);
        $this->assertSame('https://drive.google.com/file/d/abc/view', $res['transkrip_link']);
        $this->assertNull($res['cv_link']);
        $this->assertNull($res['porto_link']);
        $this->assertSame('https://www.linkedin.com/in/budisantoso', $res['linkedin_link']);
        $this->assertSame('Jl. Menara PLN No. 1', $res['alamat']);
        $this->assertSame('004', $res['rt']);
        $this->assertSame('010', $res['rw']);
        $this->assertSame('DKI Jakarta', $res['provinsi']);
        $this->assertSame('Kota Jakarta Barat', $res['kota_kabupaten']);
        $this->assertSame('Cengkareng', $res['kecamatan']);
        $this->assertSame('Duri Kosambi', $res['kelurahan']);
        $this->assertSame(-6.1683295, $res['latitude']);
        $this->assertSame(106.7263842, $res['longitude']);
    }

    public function testValidateRejectsInvalidDomisiliCoordinatesAndRt(): void
    {
        try {
            MahasiswaProfileHelper::validateAndNormalize(['lat' => '-6.17']);
            $this->fail('Seharusnya menolak latitude tanpa longitude.');
        } catch (UserException $e) {
            $this->assertStringContainsString('berpasangan', $e->getMessage());
        }

        try {
            MahasiswaProfileHelper::validateAndNormalize(['lat' => '95.0', 'lng' => '106.8']);
            $this->fail('Seharusnya menolak latitude di luar rentang.');
        } catch (UserException $e) {
            $this->assertStringContainsString('rentang', $e->getMessage());
        }

        try {
            MahasiswaProfileHelper::validateAndNormalize(['rt' => '123456']);
            $this->fail('Seharusnya menolak RT lebih dari 5 digit.');
        } catch (UserException $e) {
            $this->assertStringContainsString('RT', $e->getMessage());
        }
    }

    public function testValidateRejectsInvalidLinkedInAndBadIpk(): void
    {
        try {
            MahasiswaProfileHelper::validateAndNormalize(['linkedin_link' => 'https://instagram.com/budi']);
            $this->fail('Seharusnya menolak URL bukan LinkedIn.');
        } catch (UserException $e) {
            $this->assertStringContainsString('LinkedIn', $e->getMessage());
        }

        try {
            MahasiswaProfileHelper::validateAndNormalize(['ipk' => '4.50']);
            $this->fail('Seharusnya menolak IPK > 4.00.');
        } catch (UserException $e) {
            $this->assertStringContainsString('IPK', $e->getMessage());
        }

        try {
            MahasiswaProfileHelper::validateAndNormalize(['transkrip_link' => 'javascript:alert(1)']);
            $this->fail('Seharusnya menolak skema javascript.');
        } catch (UserException $e) {
            $this->assertStringContainsString('Transkrip', $e->getMessage());
        }
    }

    public function testComputeReadinessRespectsOptionalPortfolioAndPeriodeToggles(): void
    {
        $mhsFullWithoutPorto = [
            'nama'           => 'Siti Aminah',
            'needs_nama'     => 0,
            'jenis_kelamin'  => 'P',
            'no_hp'          => '081234567890',
            'ipk'            => 3.80,
            'jumlah_sks'     => 104,
            'transkrip_link' => 'https://drive.google.com/transkrip',
            'cv_link'        => 'https://drive.google.com/cv',
            'porto_link'     => null,
            'linkedin_link'  => 'https://linkedin.com/in/sitiaminah',
            'alamat'         => 'Jl. Lingkar Luar Barat No. 5',
            'rt'             => '002',
            'rw'             => '008',
            'provinsi'       => 'DKI Jakarta',
            'kota_kabupaten' => 'Kota Jakarta Barat',
            'kecamatan'      => 'Cengkareng',
            'kelurahan'      => 'Duri Kosambi',
            'latitude'       => -6.1683,
            'longitude'      => 106.7263,
        ];

        $rDefault = MahasiswaProfileHelper::computeReadiness($mhsFullWithoutPorto, null);
        $this->assertSame(9, $rDefault['total_required']);
        $this->assertSame(9, $rDefault['filled_count']);
        $this->assertSame(100, $rDefault['percent']);
        $this->assertTrue($rDefault['is_complete']);
        $this->assertFalse($rDefault['porto_filled']);

        // Periode aktif mematikan syarat CV -> total wajib turun jadi 8
        $mhsNoCv = $mhsFullWithoutPorto;
        $mhsNoCv['cv_link'] = null;
        $rCustom = MahasiswaProfileHelper::computeReadiness($mhsNoCv, [
            'syarat_transkrip' => 1,
            'syarat_cv'        => 0,
            'syarat_linkedin'  => 1,
        ]);
        $this->assertSame(8, $rCustom['total_required']);
        $this->assertTrue($rCustom['is_complete']);

        // Jika koordinat domisili kosong -> domisili belum selesai
        $mhsNoCoords = $mhsFullWithoutPorto;
        $mhsNoCoords['latitude'] = null;
        $rNoCoords = MahasiswaProfileHelper::computeReadiness($mhsNoCoords, null);
        $this->assertFalse($rNoCoords['is_complete']);
        $this->assertSame(8, $rNoCoords['filled_count']);
    }

    public function testDeriveJourneyStageHonorsPengumumanGate(): void
    {
        $ready = ['filled_count' => 8, 'total_required' => 8, 'percent' => 100, 'is_complete' => true];
        $notReady = ['filled_count' => 3, 'total_required' => 8, 'percent' => 38, 'is_complete' => false];

        $s1 = MahasiswaProfileHelper::deriveJourneyStage($notReady, null, false);
        $this->assertSame(1, $s1['current_step']);

        $s2 = MahasiswaProfileHelper::deriveJourneyStage($ready, null, false);
        $this->assertSame(2, $s2['current_step']);

        // Diterima tapi pengumuman belum dibuka -> masih Step 3 (Verifikasi & Seleksi)
        $s3Gated = MahasiswaProfileHelper::deriveJourneyStage($ready, ['status' => 'diterima'], false);
        $this->assertSame(3, $s3Gated['current_step']);

        // Diterima dan pengumuman dibuka -> Step 4 (Penetapan & Surat)
        $s4Open = MahasiswaProfileHelper::deriveJourneyStage($ready, ['status' => 'diterima'], true);
        $this->assertSame(4, $s4Open['current_step']);

        // Ditolak -> kembali ke Step 2 (Pendaftaran Unit)
        $sRej = MahasiswaProfileHelper::deriveJourneyStage($ready, ['status' => 'ditolak'], false);
        $this->assertSame(2, $sRej['current_step']);
    }
}
