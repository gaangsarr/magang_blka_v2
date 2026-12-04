<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use App\PengajuanHelper;

class PengajuanHelperTest extends TestCase
{
    public function testComputeMaxPengajuanEdgeCases(): void
    {
        // Kuota 0 atau negatif => tidak menerima magang => 0 slot pengajuan
        $this->assertSame(0, PengajuanHelper::computeMaxPengajuan(0, 50));
        $this->assertSame(0, PengajuanHelper::computeMaxPengajuan(-3, 50));

        // Persentase 0 atau negatif => fitur off => 0 slot pengajuan
        $this->assertSame(0, PengajuanHelper::computeMaxPengajuan(10, 0));
        $this->assertSame(0, PengajuanHelper::computeMaxPengajuan(10, -10));

        // Kuota asli = 1 => minimal 1 slot pengajuan jika persen > 0
        $this->assertSame(1, PengajuanHelper::computeMaxPengajuan(1, 50));
        $this->assertSame(1, PengajuanHelper::computeMaxPengajuan(1, 25));

        // Kuota normal 50% (floor)
        $this->assertSame(1, PengajuanHelper::computeMaxPengajuan(2, 50));
        $this->assertSame(1, PengajuanHelper::computeMaxPengajuan(3, 50));
        $this->assertSame(2, PengajuanHelper::computeMaxPengajuan(4, 50));
        $this->assertSame(2, PengajuanHelper::computeMaxPengajuan(5, 50));
        $this->assertSame(5, PengajuanHelper::computeMaxPengajuan(10, 50));

        // Persentase custom
        $this->assertSame(2, PengajuanHelper::computeMaxPengajuan(10, 25));
        $this->assertSame(10, PengajuanHelper::computeMaxPengajuan(10, 100));
    }

    public function testNormalizeKontak(): void
    {
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('0812-3456-7890'));
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('+62 812 3456 7890'));
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('6281234567890'));
        $this->assertSame('081234567890', PengajuanHelper::normalizeKontak('81234567890'));
    }

    public function testFormatWaUrl(): void
    {
        $this->assertSame(
            'https://wa.me/6281234567890',
            PengajuanHelper::formatWaUrl('0812-3456-7890')
        );
        $this->assertSame(
            'https://wa.me/6281234567890?text=Halo%20PIC',
            PengajuanHelper::formatWaUrl('+62 812 3456 7890', 'Halo PIC')
        );
        $this->assertSame('', PengajuanHelper::formatWaUrl('   '));
    }
}
