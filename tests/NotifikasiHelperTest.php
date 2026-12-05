<?php

declare(strict_types=1);

namespace Tests;

use App\NotifikasiHelper;
use App\UserException;
use PHPUnit\Framework\TestCase;

final class NotifikasiHelperTest extends TestCase
{
    public function testNormalizeAngkatanHandlesTwoAndFourDigits(): void
    {
        $this->assertSame(2023, NotifikasiHelper::normalizeAngkatan(23));
        $this->assertSame(2024, NotifikasiHelper::normalizeAngkatan('24'));
        $this->assertSame(2022, NotifikasiHelper::normalizeAngkatan('2022'));
        $this->assertSame(0, NotifikasiHelper::normalizeAngkatan(''));
    }

    public function testSanitizeActionUrlAllowsInternalAndHttpLinks(): void
    {
        $this->assertNull(NotifikasiHelper::sanitizeActionUrl(''));
        $this->assertNull(NotifikasiHelper::sanitizeActionUrl('   '));
        $this->assertSame('/status.html', NotifikasiHelper::sanitizeActionUrl('/status.html'));
        $this->assertSame('/daftar.html?step=4', NotifikasiHelper::sanitizeActionUrl(' /daftar.html?step=4 '));
        $this->assertSame('https://magang.itpln.ac.id/panduan', NotifikasiHelper::sanitizeActionUrl('https://magang.itpln.ac.id/panduan'));
    }

    public function testSanitizeActionUrlRejectsDangerousSchemes(): void
    {
        $badUrls = [
            'javascript:alert(1)',
            'JAVASCRIPT:void(0)',
            'data:text/html,<script>alert(1)</script>',
            '//evil.example.com/phish',
            'ftp://files.example.com/a.pdf',
        ];

        foreach ($badUrls as $bad) {
            try {
                NotifikasiHelper::sanitizeActionUrl($bad);
                $this->fail("Seharusnya menolak URL berbahaya: {$bad}");
            } catch (UserException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testValidateCategoryAndPeriodeFilters(): void
    {
        $this->assertSame('penting', NotifikasiHelper::validateCategory('PENTING'));
        $this->assertSame('dokumen', NotifikasiHelper::validateCategory('dokumen'));

        $this->assertSame([], NotifikasiHelper::expandPeriodeStatusFilter(''));
        $this->assertSame(['diterima', 'dipindahkan'], NotifikasiHelper::expandPeriodeStatusFilter('diterima_dipindahkan'));
        $this->assertSame(['ditolak'], NotifikasiHelper::expandPeriodeStatusFilter('ditolak'));

        $this->expectException(UserException::class);
        NotifikasiHelper::validateCategory('promo_random');
    }

    public function testBuildPenetapanRefHashAndTargetSummary(): void
    {
        $this->assertSame('diterima:42', NotifikasiHelper::buildPenetapanRefHash('diterima', 42, false));
        $this->assertSame('dipindahkan:42', NotifikasiHelper::buildPenetapanRefHash('diterima', 42, true));
        $this->assertSame('dipindahkan:99', NotifikasiHelper::buildPenetapanRefHash('dipindahkan', 99, false));

        $this->assertSame('Semua Mahasiswa', NotifikasiHelper::formatTargetSummary('semua', null));
        $this->assertSame(
            'Angkatan 2023, 2024',
            NotifikasiHelper::formatTargetSummary('angkatan', json_encode(['angkatan' => ['2023', '2024']]))
        );
        $this->assertSame(
            'Periode: Ganjil 2026 (Diterima & Dipindahkan)',
            NotifikasiHelper::formatTargetSummary('periode', json_encode([
                'periode_id'    => 1,
                'periode_nama'  => 'Ganjil 2026',
                'status_filter' => 'diterima_dipindahkan',
            ]))
        );
        $this->assertSame(
            'NIM 202431170 (Budi Santoso)',
            NotifikasiHelper::formatTargetSummary('mahasiswa', json_encode([
                'nim'  => '202431170',
                'nama' => 'Budi Santoso',
            ]))
        );
    }

    public function testBuildVisibilityWhereGatesAcceptedStatusFiltersBehindPengumumanDibuka(): void
    {
        $params = [];
        $sql = NotifikasiHelper::buildVisibilityWhere([
            'id'         => 77,
            'angkatan'   => 2024,
            'jurusan_id' => 8,
        ], $params);

        $this->assertSame(77, $params[':vis_mid1']);
        $this->assertSame('%"2024"%', $params[':vis_angk_like']);
        $this->assertSame('%"8"%', $params[':vis_jur_like']);
        $this->assertStringContainsString('NOT LIKE \'%"diterima"%\'', $sql);
        $this->assertStringContainsString('NOT LIKE \'%"dipindahkan"%\'', $sql);
        $this->assertStringContainsString('COALESCE(pr_gate.pengumuman_dibuka, 0) = 1', $sql);
    }
}
